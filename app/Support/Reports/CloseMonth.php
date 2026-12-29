<?php

namespace App\Support\Reports;

use App\Actions\Audit\RecordAuditEvent;
use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\Location;
use App\Models\MonthlyClose;
use App\Models\User;
use App\Support\Compensation\PayPeriods;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CloseMonth
{
    public const array STEPS = [
        'cutoff' => 'Operations cutoff',
        'jobs' => 'PM job costs and signed work',
        'accruals' => 'Payables, payroll coverage and accruals',
        'cash' => 'Bank, payments, transit and receivables',
        'coding' => 'Unassigned costs and location coding',
        'finance' => 'Finance review',
        'exceptions' => 'GM exceptions accounted for',
        'compensation' => 'Compensation finalized',
        'profit' => 'P&L compared with the books',
    ];

    public function __construct(private RecordAuditEvent $audit) {}

    public static function deadline(string $month): string
    {
        return PayPeriods::next($month).'-07';
    }

    /** @return array<string,array<string,mixed>> */
    public static function latest(?MonthlyClose $row): array
    {
        $steps = [];
        foreach ($row->reviews ?? [] as $entry) {
            $steps[$entry['step']] = $entry;
        }

        return $steps;
    }

    /** @return array<int,array<string,mixed>> */
    public static function pending(?MonthlyClose $row): array
    {
        $pending = [];
        foreach ($row->reviews ?? [] as $index => $entry) {
            if ($entry['step'] === 'request') {
                $pending[$index] = $entry;
            }
            if ($entry['step'] === 'approved') {
                unset($pending[$entry['request']]);
            }
        }

        return $pending;
    }

    /** @param array<string,mixed> $trial
     * @return list<string>
     */
    public static function remaining(?MonthlyClose $row, array $trial): array
    {
        $steps = self::latest($row);
        $issues = $trial['issues'];
        foreach (self::STEPS as $key => $label) {
            if (! isset($steps[$key])) {
                $issues[] = 'Complete '.$label.'.';
            } elseif (in_array($key, ['finance', 'profit'], true) && $steps[$key]['digest'] !== $trial['digest']) {
                $issues[] = 'Data changed. Repeat '.$label.'.';
            }
        }
        if (self::pending($row)) {
            $issues[] = 'GM approval is still outstanding.';
        }
        if (($steps['profit']['revision'] ?? -1) !== ($row->revision ?? 0)) {
            $issues[] = 'Save the P&L comparison last.';
        }

        return $issues;
    }

    /**
     * @param  array{step:string,note:string,due:string,office:int,books:string,explained:string,explanation:string,noPayroll:bool,coverage?:array<string,string>}  $input
     */
    public function review(User $actor, string $month, int $revision, array $input, string $digest): void
    {
        Reconciliation::authorize($actor);
        Reconciliation::month($month);
        DB::transaction(function () use ($actor, $month, $revision, $input, $digest): void {
            MonthlyClose::query()->firstOrCreate(['month' => $month]);
            $row = $this->held($month, $revision);
            $step = $input['step'];
            $entry = $this->entry($actor, $step, $input['note'], $input['due'], $row);
            if (! isset(self::STEPS[$step]) && $step !== 'request') {
                self::fail('Select a checklist item.');
            }
            $trial = CloseReview::read($actor, $month);
            if (! hash_equals($trial['digest'], $digest)) {
                self::fail('Records changed. Check the refreshed review before saving.');
            }
            $entry['digest'] = $digest;
            if ($step === 'cash') {
                $coverage = [];
                foreach ($trial['unlinked'] as $key => $label) {
                    $reason = $input['coverage'][$key] ?? '';
                    if (validator(compact('reason'), ['reason' => 'required|string|max:500'])->fails() || mb_strlen(trim($reason)) < 5) {
                        self::fail('Document each item without a direct bank match. Include its settlement or source reference.');
                    }
                    $coverage[$key] = trim($reason);
                }
                $entry['coverage'] = $coverage;
                $entry['bankItems'] = $trial['unlinked'];
            }
            if ($step === 'request') {
                if (! $input['office']) {
                    self::fail('Choose a location for the exception.');
                }
                $entry['office'] = Location::query()->active()->findOrFail($input['office'])->id;
            }
            if ($step === 'exceptions' && self::pending($row)) {
                self::fail('Wait for the location manager to approve each exception.');
            }
            if ($step === 'compensation' && ! $trial['compensation']) {
                self::fail('Finalize compensation first.');
            }
            if ($step === 'profit') {
                if ($trial['issues'] || self::pending($row)) {
                    self::fail('Resolve the outstanding checks before the P&L comparison.');
                }
                $prior = self::latest($row);
                foreach (array_diff(array_keys(self::STEPS), ['profit']) as $required) {
                    if (! isset($prior[$required])) {
                        self::fail('Complete the preceding checklist before the P&L comparison.');
                    }
                }
                if ($prior['cash']['bankItems'] !== $trial['unlinked']) {
                    self::fail('Bank items changed. Review the cash reconciliation again.');
                }
                if (($prior['approved']['revision'] ?? 0) > $prior['exceptions']['revision']) {
                    self::fail('Record the exception review after the final GM decision.');
                }
                if ($prior['finance']['digest'] !== $digest) {
                    self::fail('Repeat Finance review for the latest data.');
                }
                if ($trial['needsPayroll'] && ! $input['noPayroll']) {
                    self::fail('Verify payroll coverage. Import payroll, record an accrual or confirm there was no employee payroll.');
                }
                $books = $trial['books'] ?? self::signed($input['books']);
                $difference = $trial['columns'][0]['after'] - $books;
                if ($difference !== self::signed($input['explained']) || mb_strlen($input['explanation']) > 500 || ($difference && mb_strlen(trim($input['explanation'])) < 5)) {
                    self::fail('Explain the entire signed difference. Unexplained amounts block close.');
                }
                $entry += ['books' => $books, 'difference' => $difference, 'explanation' => trim($input['explanation']), 'noPayroll' => $trial['needsPayroll']];
            }
            $this->append($row, $entry, $actor);
        }, 3);
    }

    public function approveException(User $actor, string $month, int $index, int $revision, string $evidence): void
    {
        DB::transaction(function () use ($actor, $month, $index, $revision, $evidence): void {
            $row = $this->held($month, $revision);
            $request = self::pending($row)[$index] ?? abort(404);
            $office = Location::query()->active()->whereKey($request['office'])->firstOrFail();
            abort_unless($actor->holdsRoleAt(Role::LocationManager, $office) && $actor->id !== $request['actor'], 403);
            $entry = $this->entry($actor, 'approved', $evidence, $request['due'], $row);
            $this->append($row, $entry + ['request' => $index, 'office' => $office->id], $actor);
        }, 3);
    }

    public function lock(User $actor, string $month, int $revision, string $digest): void
    {
        Reconciliation::authorize($actor);
        Reconciliation::month($month);
        DB::transaction(function () use ($actor, $month, $revision, $digest): void {
            $row = $this->held($month, $revision);
            $trial = CloseReview::read($actor, $month);
            if (! hash_equals($trial['digest'], $digest) || self::remaining($row, $trial)) {
                self::fail('The month is not ready. Refresh and resolve all open checks.');
            }
            $row->forceFill(['snapshot' => $trial, 'locked_by' => $actor->id, 'locked_at' => now(), 'revision' => $revision + 1])->save();
            $this->audit->handle(AuditAction::MonthLocked, $row, $actor, after: ['month' => $month, 'digest' => $digest]);
        }, 3);
    }

    private function held(string $month, int $revision): MonthlyClose
    {
        $row = MonthlyClose::query()->where('month', $month)->lockForUpdate()->firstOrFail();
        if ($row->locked_at || $row->revision !== $revision) {
            self::fail('This month was changed or finalized. Refresh before continuing.');
        }

        return $row;
    }

    /** @return array<string,mixed> */
    private function entry(User $actor, string $step, string $note, string $due, MonthlyClose $row): array
    {
        $note = trim($note);
        validator(compact('note', 'due'), ['note' => 'required|string|min:5|max:500', 'due' => 'required|date_format:Y-m-d'])->validate();

        return ['step' => $step, 'actor' => $actor->id, 'name' => $actor->name, 'note' => $note, 'due' => $due, 'at' => now()->toDateTimeString(), 'revision' => $row->revision + 1];
    }

    /** @param array<string,mixed> $entry */
    private function append(MonthlyClose $row, array $entry, User $actor): void
    {
        $row->forceFill(['revision' => $row->revision + 1, 'reviews' => [...($row->reviews ?? []), $entry]])->save();
        $this->audit->handle(AuditAction::MonthReviewed, $row, $actor, after: ['month' => $row->month, 'step' => $entry['step'], 'revision' => $row->revision]);
    }

    private static function signed(string $raw): int
    {
        $raw = trim($raw);
        $negative = str_starts_with($raw, '-');
        $amount = Money::toCents($negative ? substr($raw, 1) : $raw, true) ?? self::fail('Enter dollar amounts, including a minus sign for negatives.');

        return $negative ? -$amount : $amount;
    }

    private static function fail(string $message): never
    {
        throw ValidationException::withMessages(['close' => __($message)]);
    }
}
