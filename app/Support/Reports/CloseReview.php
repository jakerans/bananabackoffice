<?php

namespace App\Support\Reports;

use App\Enums\Permission;
use App\Models\Accrual;
use App\Models\Location;
use App\Models\PayrollImport;
use App\Models\PayrollPeriod;
use App\Models\Project;
use App\Models\ProjectCompletionStep;
use App\Models\ProjectJobCostingStep;
use App\Models\ProjectPayment;
use App\Models\Purchase;
use App\Models\QuickBooksHistory;
use App\Models\ReconciliationSource;
use App\Models\User;
use App\Support\Compensation\PayPeriods;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/** Read-only trial and the final, independently repeated checks use the same inputs. */
final class CloseReview
{
    /** @return array<string,mixed> */
    public static function read(User $actor, string $month): array
    {
        Reconciliation::authorize($actor);
        Reconciliation::month($month);
        $offices = Location::query()->active()->orderBy('id')->get();
        $start = PayPeriods::start($month);
        $end = $start->endOfMonth()->toDateString();
        $profit = new ManagementProfit($offices, [$month], true, $actor);
        $books = FinanceReport::for($offices, $start, $start->endOfMonth())->sharedBooks();
        $issues = [];
        $stats = [];
        $history = QuickBooksHistory::query()->whereBetween('posted_on', [$month.'-01', $end])->orderBy('id')->get(['id', 'revision', 'classification']);
        if ($history->isNotEmpty()) {
            $unclassified = $history->whereNull('classification')->count();
            $stats['QuickBooks records awaiting classification'] = $unclassified;
            if ($unclassified) {
                $issues[] = "Review {$unclassified} unclassified records in QuickBooks history.";
            }
        }
        $sources = ReconciliationSource::query()->where('first_month', '<=', $month)->orderBy('id')->get()->keyBy('id');
        $statements = DB::table('reconciliation_statements')->where('current_version', true)->where('month', $month)
            ->whereIn('source_id', $sources->keys())->orderBy('source_id')->get()->keyBy('source_id');
        $prior = DB::table('reconciliation_statements')->where('current_version', true)
            ->where('month', PayPeriods::previous($month))->pluck('closing', 'source_id');
        if (! $sources->contains('kind', 'bank')) {
            $issues[] = 'Register the company bank sources in Reconciliation.';
        }
        foreach ($sources as $source) {
            $statement = $statements->get($source->id);
            if (! $statement) {
                $issues[] = "Missing statement for {$source->name}.";
            } elseif (in_array($source->kind, ['bank', 'card'], true) && $source->first_month < $month &&
                $prior->get($source->id) !== $statement->opening) {
                $issues[] = "Check the previous closing balance for {$source->name}.";
            }
        }
        $stats['Statements received'] = $statements->count().' / '.$sources->count();
        $rows = DB::table('reconciliation_entries as e')->join('reconciliation_statements as s', 's.id', '=', 'e.statement_id')
            ->where('s.current_version', true)->where(fn ($q) => $q->whereIn('s.id', $statements->pluck('id'))
            ->orWhere(fn ($q) => $q->where('s.month', '<', $month)->where('e.status', 'transit')))
            ->orderBy('e.id')->get(['e.id', 'e.amount_cents', 'e.posted_on', 'e.match_key', 'e.status', 'e.owner_id', 'e.due_on', 'e.corporate', 'e.location_id', 'e.revision', 's.source_id', 's.month', 'e.evidence', 'e.details']);
        $today = now()->setTimezone((string) config('app.display_timezone'))->toDateString();
        $sets = [];
        $bad = $transit = 0;
        $verified = [];
        $owners = User::query()->whereKey($rows->where('status', 'transit')->pluck('owner_id')->all())->with('accessGrants')->get()
            ->filter(fn (User $user): bool => $user->hasPermissionAcrossAllLocations(Permission::FinanceAccess) && ! $user->invitationIsPending())->keyBy('id');
        $activity = [];
        foreach ($rows as $row) {
            $kind = $sources[$row->source_id]->kind;
            if ($row->month === $month) {
                $activity[$row->source_id] = ($activity[$row->source_id] ?? 0) + $row->amount_cents;
            }
            if (! $row->corporate && ! $offices->contains('id', $row->location_id)) {
                $bad++;

                continue;
            }
            if ($row->status === 'matched') {
                $sets[$kind] ??= new StatementMatches($month, $kind);
                $record = $sets[$kind]->records[$row->match_key] ?? null;
                if (! $record || $record['pending'] || $record['amount'] !== $row->amount_cents || $record['office'] !== $row->location_id || abs(strtotime($record['day']) - strtotime($row->posted_on)) > 604800) {
                    $bad++;
                }
            } elseif ($row->status === 'transit' && $row->evidence && $row->due_on >= $today && $owners->has($row->owner_id)) {
                $transit++;
                if ($row->month === $month && in_array($kind, ['bank', 'processor'], true)) {
                    $reference = Crypt::decrypt($row->details)['reference'];
                    $verified[$row->location_id][$row->amount_cents][$reference] = true;
                }
            } elseif ($row->status !== 'documented' || ! $row->evidence) {
                $bad++;
            }
        }
        foreach ($statements as $s) {
            if ($s->opening + ($activity[$s->source_id] ?? 0) !== $s->closing) {
                $issues[] = 'Statement activity does not balance for '.$sources[$s->source_id]->name.'.';
            }
        }
        if ($bad) {
            $issues[] = "Resolve {$bad} open, changed, unassigned or overdue statement items.";
        }
        $stats['Verified items in transit'] = $transit;
        $payments = ProjectPayment::query()->whereBetween('received_on', [$month.'-01', $end])->whereNull('reversed_at')
            ->with('project:id,location_id')->orderBy('id')->get(['id', 'project_id', 'reference', 'outcome', 'posting_missing_at', 'settled_at', 'needs_approval', 'approved_at', 'amount_cents', 'received_on', 'method']);
        $pending = $payments->filter(fn (ProjectPayment $p): bool => $p->isAwaitingApproval() || $p->hasMismatch() || in_array($p->outcome, [ProjectPayment::PENDING, ProjectPayment::REVIEW], true))->count();
        if ($pending) {
            $issues[] = "Review {$pending} unconfirmed or disputed payments.";
        }
        $ach = $payments->where('method', 'ach')->whereNull('settled_at')->whereNotIn('outcome', [ProjectPayment::FAILED, ProjectPayment::RETURNED]);
        $stats['Unsettled ACH to verify'] = $ach->count();
        foreach ($ach as $payment) {
            $office = $payment->project->location_id;
            if (! $payment->reference || empty($verified[$office][$payment->amount_cents][$payment->reference])) {
                $issues[] = "Verify ACH #{$payment->id} in transit with the same reference, location and amount.";
            }
            unset($verified[$office][$payment->amount_cents][$payment->reference]);
        }
        $bank = $sets['bank'] ?? new StatementMatches($month, 'bank');
        $unlinked = [];
        foreach ($bank->outstanding($month) as $key => $record) {
            if (! $record['pending']) {
                $unlinked[str_replace(':', '-', $key)] = $record['label'];
            }
        }
        ksort($unlinked);
        $stats['Bank items needing separate evidence'] = count($unlinked);
        $purchases = Purchase::query()->where('spent_on', '<=', $end)
            ->where(fn ($q) => $q->where('spent_on', '>=', $month.'-01')->orWhereIn('state', ['review', 'disputed', 'overrun', 'posting']))->orderBy('id')->get(['id', 'state', 'amount_cents', 'location_id', 'project_id', 'corporate']);
        $pending = $purchases->whereIn('state', ['review', 'disputed', 'overrun', 'posting'])->count();
        if ($pending) {
            $issues[] = "Resolve {$pending} purchases awaiting review or posting verification.";
        }
        $signed = ProjectCompletionStep::query()->where('kind', ProjectCompletionStep::KIND_SIGNOFF)->where('day', '<', $start->addMonth()->toDateString())->select('project_id');
        $jobs = Project::query()->standing()->whereIn('id', $signed)->whereDoesntHave('latestCostingStep', fn ($q) => $q->whereIn('kind', [ProjectJobCostingStep::KIND_APPROVED, ProjectJobCostingStep::KIND_CLOSED]))->orderBy('id')->pluck('id');
        if ($jobs->isNotEmpty()) {
            $issues[] = 'Finish job costing for signed jobs '.$jobs->take(10)->join(', ').'.';
        }
        $payroll = PayrollImport::allocations()->where('earned_month', $month)->orderBy('payroll_allocations.id')
            ->get(['payroll_allocations.id', 'payroll_import_id', 'location_id', 'project_id', 'amount_cents']);
        $stats['Payroll runs covering the month'] = $payroll->pluck('payroll_import_id')->unique()->count();
        $period = PayrollPeriod::query()->where('period', $month)->first();
        if (! $period) {
            $issues[] = 'Finalize the variable compensation period in Payroll.';
        }
        $accruals = Accrual::query()->where('month', '<=', $month)->where(fn ($q) => $q->whereNull('reversal_month')->orWhere('reversal_month', '>=', $month))->orderBy('id')->get();
        $stats['Open accruals at month end'] = $profit->openAccruals;
        $estimates = $accruals->filter(fn (Accrual $a): bool => $a->month === $month && $a->reversal_month !== $month && in_array($a->kind, ['payroll', 'labour'], true))->count();
        $stats['Payroll estimates'] = $estimates;
        foreach ($accruals as $entry) {
            if (! $entry->project_id && (! $entry->reversal_month || $entry->reversal_month > $month)) {
                $actual = ManageAccruals::recognizedMonth($entry->kind, $entry->location_id, $entry->reference);
                if ($actual && $actual <= $month) {
                    $issues[] = "Check the unreversed accrual #{$entry->id} against actual costs.";
                }
            }
        }
        $late = DB::table('monthly_close_adjustments as a')->join('monthly_closes as c', 'c.id', '=', 'a.monthly_close_id')
            ->where('a.month', $month)->orderBy('a.id')->get(['a.id', 'c.month as original', 'a.purchase_id', 'a.payroll_allocation_id', 'a.amount_cents', 'a.location_id'])->map(fn ($item): array => (array) $item)->all();
        if (! $offices->count()) {
            $issues[] = 'No active locations are available.';
        }
        $proof = hash('sha256', json_encode([$statements, $rows, $payments, $purchases, $payroll, $period?->id, $accruals->modelKeys(), $profit->jobs], JSON_THROW_ON_ERROR));
        if ($history->isNotEmpty()) {
            $proof = hash('sha256', $proof.json_encode($history->pluck('revision', 'id'), JSON_THROW_ON_ERROR));
        }
        $data = ['month' => $month, 'compensation' => $period !== null, 'issues' => $issues, 'stats' => $stats, 'columns' => $profit->columns, 'offices' => $offices->pluck('name', 'id')->all(),
            'books' => ($books && ! $books['stale']) ? $books['net'] : null, 'bookDate' => ($books && ! $books['stale']) ? $books['oldest'] : null, 'proof' => $proof, 'unlinked' => $unlinked, 'late' => $late, 'needsPayroll' => ! $payroll->count() && ! $estimates];

        return $data + ['digest' => hash('sha256', json_encode($data, JSON_THROW_ON_ERROR))];
    }
}
