<?php

namespace App\Support\Reports;

use App\Actions\Audit\RecordAuditEvent;
use App\Enums\AuditAction;
use App\Models\Accrual;
use App\Models\Location;
use App\Models\MonthlyClose;
use App\Models\PayrollImport;
use App\Models\Project;
use App\Models\ProjectAccuracyStrike;
use App\Models\ProjectCost;
use App\Models\ProjectJobCostingStep;
use App\Models\Purchase;
use App\Models\User;
use App\Support\Compensation\PayPeriods;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * @phpstan-type Input array{month:string,scope:string,kind:string,target:string,amount:string,reference:string,evidence:string}
 * @phpstan-type Preview array{month:string,kind:string,reference:string,evidence:string,amount_cents:int,project_id:?int,location_id:?int,source_key:string,destination:string,material:bool,match:?array{id:int,month:string,cents:int}}
 */
final class ManageAccruals
{
    public function __construct(private RecordAuditEvent $audit) {}

    /**
     * @param  Input  $input
     * @return Preview
     */
    public function preview(User $actor, array $input): array
    {
        Reconciliation::authorize($actor);

        return $this->prepare($input, false);
    }

    /** @param Input $input */
    public function approve(User $actor, array $input, ?string $digest = null): Accrual
    {
        Reconciliation::authorize($actor);
        try {
            return DB::transaction(function () use ($actor, $input, $digest): Accrual {
                $record = $this->prepare($input, true);
                if ($digest !== null && ! hash_equals($digest, self::digest($record))) {
                    self::fail('The allocation changed. Review it again.');
                }
                $match = $record['match'];
                if ($match && ! $digest) {
                    self::fail('Review both months before recording the accrual and reversal.');
                }
                unset($record['destination'],$record['material'],$record['match']);
                $accrual = Accrual::query()->forceCreate($record + ['approved_by' => $actor->id]);
                $this->audit->handle(AuditAction::AccrualApproved, $accrual, $actor, after: $accrual->only(['month', 'kind', 'location_id', 'project_id']));
                if ($match) {
                    $this->reverse($actor, $accrual->id, $match['month'], 'Matched purchase #'.$match['id'].' · '.$accrual->reference);
                    $accrual->refresh();
                }

                return $accrual;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            self::duplicate();
        }
    }

    /** @param Preview $record */
    public static function digest(array $record): string
    {
        return hash('sha256', json_encode($record, JSON_THROW_ON_ERROR));
    }

    public function reverse(User $actor, int $id, string $month, string $evidence): void
    {
        Reconciliation::authorize($actor);
        DB::transaction(function () use ($actor, $id, $month, $evidence): void {
            $entry = Accrual::query()->lockForUpdate()->findOrFail($id);
            MonthlyClose::ensureOpen($month, 'accrual');
            if ($entry->reversal_month !== null) {
                self::fail('This accrual has already been reversed.');
            }
            if (! PayPeriods::isPeriod($month) || $month < $entry->month || $month > PayPeriods::now($entry->location)) {
                self::fail('Choose the original month or a later month through the current month.');
            }
            $reason = trim($evidence);
            if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
                self::fail('Give the actual record reference or explain the correction in 5 to 500 characters.');
            }
            $entry->forceFill(['reversal_month' => $month, 'reversal_evidence' => $reason, 'reversed_by' => $actor->id, 'reversed_at' => now()])->save();
            $this->audit->handle(AuditAction::AccrualReversed, $entry, $actor, before: ['month' => $entry->month], after: ['reversal_month' => $month]);
        }, 3);
    }

    /**
     * @param  Input  $input
     * @return Preview
     */
    private function prepare(array $input, bool $lock): array
    {
        $input = array_map(trim(...), $input);
        $job = $input['scope'] === 'job';
        $corporate = $input['scope'] === 'corporate';
        validator($input, [
            'scope' => 'required|in:job,office,corporate',
            'kind' => ['required', Rule::in(array_keys($job ? Accrual::DIRECT : Accrual::OVERHEAD))],
            'target' => $corporate ? 'prohibited' : 'required|regex:/^[1-9][0-9]{0,14}$/D',
            'reference' => 'required|string|max:100',
            'evidence' => 'required|string|min:5|max:500',
        ])->validate();
        $amount = Money::toCents($input['amount']) ?? self::fail('Enter a positive cost in dollars with up to two decimal places.');
        $project = $job ? Project::query()->standing()->whereKey((int) $input['target'])->when($lock, fn ($q) => $q->lockForUpdate())->first() ?? self::fail('Check the project ID. Cancelled projects cannot receive an estimate.') : null;
        $office = $corporate ? null : Location::query()->active()->whereKey($project->location_id ?? (int) $input['target'])->when($lock, fn ($q) => $q->lockForUpdate())->first() ?? self::fail('Choose an active location.');
        $month = $input['month'];
        if (! PayPeriods::isPeriod($month) || $month < '2000-01' || $month > PayPeriods::now($office)) {
            self::fail('Choose a valid month through the current month.');
        }
        $reference = $input['reference'];
        MonthlyClose::ensureOpen($month, 'accrual');
        $key = hash('sha256', implode('|', [$input['scope'], $input['target'], mb_strtolower($reference)]));
        if (Accrual::query()->where('source_key', $key)->exists()) {
            self::duplicate();
        }
        $material = false;
        $match = null;
        $destination = $office->name ?? 'Corporate';
        if ($project) {
            $destination .= ' · Job #'.$project->id;
            $close = ProjectJobCostingStep::query()->where('project_id', $project->id)->where('kind', ProjectJobCostingStep::KIND_CLOSED)->latest('id')->first();
            if ($close) {
                if ($input['kind'] === 'payout' || ProjectCost::query()->where('project_id', $project->id)->whereNull('voided_at')
                    ->whereRaw('LOWER(purchase_order) = ?', [mb_strtolower($reference)])->where('created_at', '<=', $close->created_at)->exists()) {
                    self::fail('Check the existing financial close. Do not accrue a payout or cost already included.');
                }
                if ($month !== PayPeriods::now($office)) {
                    self::fail('Late job costs belong in the current month.');
                }
                $material = $amount > ProjectAccuracyStrike::thresholdCents($close->revenue_cents);
            }
        } elseif ($input['kind'] === 'payroll') {
            if (self::recognizedMonth('payroll', $office?->id, $reference)) {
                self::fail('This payroll run is already included. Check the earned month on the approved import.');
            }
        } else {
            $purchases = self::purchases($office?->id, $reference)->limit(2)->when($lock, fn ($q) => $q->lockForUpdate())->get();
            $purchase = $purchases->first();
            if ($purchase) {
                $actual = $purchase->spent_on?->format('Y-m');
                if ($purchases->count() > 1 || ! $actual || $actual <= $month || $actual > PayPeriods::now($office)) {
                    self::fail('Check the approved purchases for this reference. Only one later expense can offset this estimate.');
                }
                $match = ['id' => $purchase->id, 'month' => $actual, 'cents' => $purchase->amount_cents];
            }
        }

        return ['month' => $month, 'kind' => $input['kind'], 'reference' => $reference, 'evidence' => $input['evidence'], 'amount_cents' => $amount,
            'project_id' => $project?->id, 'location_id' => $office?->id, 'source_key' => $key, 'destination' => $destination, 'material' => $material, 'match' => $match];
    }

    /** A reference is a review lead, never authorization to reverse automatically. */
    public static function recognizedMonth(string $kind, ?int $office, string $reference): ?string
    {
        if ($kind === 'payroll') {
            return PayrollImport::allocations()->whereNull('project_id')->where('location_id', $office)
                ->whereRaw('LOWER(reference) = ?', [mb_strtolower($reference)])->min('earned_month');
        }

        return self::purchases($office, $reference)->first()?->spent_on?->format('Y-m');
    }

    /** @return Builder<Purchase> */
    private static function purchases(?int $office, string $reference): Builder
    {
        return Purchase::query()->whereNull('project_id')->where('corporate', $office === null)
            ->when($office, fn ($q) => $q->where('location_id', $office))->whereIn('state', ['ready', 'posting', 'posted'])
            ->whereRaw('LOWER(reference) = ?', [mb_strtolower($reference)])->oldest('spent_on');
    }

    private static function duplicate(): never
    {
        self::fail('This source reference was already used for this destination. Check the original accrual and its history.');
    }

    private static function fail(string $message): never
    {
        throw ValidationException::withMessages(['accrual' => __($message)]);
    }
}
