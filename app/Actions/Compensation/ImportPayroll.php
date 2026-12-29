<?php

namespace App\Actions\Compensation;

use App\Actions\Audit\RecordAuditEvent;
use App\Enums\AuditAction;
use App\Enums\Permission;
use App\Models\CompensationEntry;
use App\Models\Location;
use App\Models\MonthlyClose;
use App\Models\PayrollImport;
use App\Models\PayrollPeriod;
use App\Models\Project;
use App\Models\ProjectCost;
use App\Models\ProjectJobCostingStep;
use App\Models\Purchase;
use App\Models\User;
use App\Support\Compensation\PayrollFiles;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * @phpstan-type Run array{provider:string,reference:string,starts_on:string,ends_on:string,paid_on:string,total:string}
 * @phpstan-type Target array{earned_month:string,location_id:?int,project_id:?int,label:string,wages:int,amount_cents:int,manual:int,cost_ids:list<int>}
 * @phpstan-type Review array{run:Run,employees:list<array<string,mixed>>,targets:list<Target>,gross:int,taxes:int,benefits:int,linked:int,manual:int,total:int,digest:string}
 */
final class ImportPayroll
{
    public function __construct(private RecordAuditEvent $audit) {}

    /**
     * @param  Run  $run
     * @return Review
     */
    public function preview(User $actor, array $run, UploadedFile $earnings, UploadedFile $allocation): array
    {
        Gate::forUser($actor)->authorize(Permission::ManageCompensation);

        return $this->prepare($run, $earnings, $allocation, false);
    }

    /** @param Run $run */
    public function approve(User $actor, array $run, UploadedFile $earnings, UploadedFile $allocation, string $digest): PayrollImport
    {
        Gate::forUser($actor)->authorize(Permission::ManageCompensation);

        return DB::transaction(function () use ($actor, $run, $earnings, $allocation, $digest): PayrollImport {
            $review = $this->prepare($run, $earnings, $allocation, true);
            if (! hash_equals($review['digest'], $digest)) {
                PayrollFiles::fail('The files, allocations or matching records changed. Review the run again.');
            }
            $fields = $review['run'];
            unset($fields['total']);
            $import = PayrollImport::query()->forceCreate($fields + [
                'approved_by' => $actor->id, 'active' => true, 'total_cents' => $review['total'], 'breakdown' => $review,
            ]);
            $people = [];
            foreach ($review['employees'] as $person) {
                $people[] = ['payroll_import_id' => $import->id, 'user_id' => $person['user_id'], 'earned_month' => $person['month'], 'variable_period' => $person['period']];
            }
            foreach (array_chunk($people, 150) as $batch) {
                DB::table('payroll_import_people')->insert($batch);
            }
            $rows = [];
            foreach ($review['targets'] as $target) {
                $rows[] = ['payroll_import_id' => $import->id, 'earned_month' => $target['earned_month'], 'location_id' => $target['location_id'], 'project_id' => $target['project_id'], 'amount_cents' => $target['amount_cents']];
            }
            foreach (array_chunk($rows, 150) as $batch) {
                DB::table('payroll_allocations')->insert($batch);
            }
            self::carry($import, 1);
            $this->audit->handle(AuditAction::PayrollImported, $import, $actor, after: [
                'provider' => $import->provider, 'ends_on' => $import->ends_on, 'digest' => $digest, 'rows' => count($people),
            ]);

            return $import;
        }, 3);
    }

    public function reverse(User $actor, int $id, string $reason): void
    {
        Gate::forUser($actor)->authorize(Permission::ManageCompensation);
        $reason = trim($reason);
        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
            PayrollFiles::fail('Explain the reversal in 5 to 500 characters.');
        }
        DB::transaction(function () use ($actor, $id, $reason): void {
            $import = PayrollImport::query()->lockForUpdate()->findOrFail($id);
            if (! $import->active) {
                PayrollFiles::fail('This run was already reversed.');
            }
            $jobs = PayrollImport::allocations()->where('payroll_import_id', $id)->whereNotNull('project_id')->where('amount_cents', '>', 0)->lockForUpdate()->pluck('project_id');
            foreach (Project::query()->whereKey($jobs->all())->orderBy('id')->lockForUpdate()->with('latestCostingStep')->get() as $project) {
                self::checkUnlocked($project);
            }
            self::carry($import, -1);
            $import->forceFill(['active' => null, 'voided_at' => now(), 'voided_by' => $actor->id, 'void_reason' => $reason])->save();
            $this->audit->handle(AuditAction::PayrollImportVoided, $import, $actor, before: ['active' => true], after: ['active' => false]);
        }, 3);
    }

    private static function carry(PayrollImport $import, int $sign): void
    {
        $rows = DB::table('payroll_allocations')->where('payroll_import_id', $import->id)->whereNull('project_id')->get();
        foreach ($rows as $row) {
            MonthlyClose::carry($row->earned_month, $row->location_id, $sign * $row->amount_cents, allocation: $row->id);
        }
    }

    private static function checkUnlocked(Project $project): void
    {
        if (in_array($project->latestCostingStep?->kind, [ProjectJobCostingStep::KIND_APPROVED, ProjectJobCostingStep::KIND_CLOSED], true)) {
            PayrollFiles::fail("Job #{$project->id} is locked. Finance must reopen the costing before changing labor.");
        }
    }

    /**
     * @param  Run  $run
     * @return Review
     */
    private function prepare(array $run, UploadedFile $earnings, UploadedFile $allocation, bool $lock): array
    {
        $run['reference'] = trim($run['reference']);
        validator($run, [
            'provider' => ['required', Rule::in(array_keys(PayrollImport::PROVIDERS))],
            'reference' => ['required', 'string', 'max:80'],
            'starts_on' => 'required|date_format:Y-m-d|after_or_equal:2000-01-01',
            'ends_on' => 'required|date_format:Y-m-d|after_or_equal:starts_on|before_or_equal:'.now()->setTimezone((string) config('app.display_timezone'))->toDateString(),
            'paid_on' => 'required|date_format:Y-m-d|after_or_equal:starts_on|before_or_equal:'.now()->setTimezone((string) config('app.display_timezone'))->toDateString(),
        ])->validate();
        $rows = PayrollFiles::read($earnings, $allocation, $run['starts_on'], $run['ends_on']);
        $gross = array_sum(array_column($rows, 'gross'));
        $taxes = array_sum(array_column($rows, 'taxes'));
        $benefits = array_sum(array_column($rows, 'benefits'));
        $total = $gross + $taxes + $benefits;
        if (Money::toCents($run['total']) !== $total) {
            PayrollFiles::fail('Control total must equal gross wages plus employer taxes and employer benefits ('.Money::format($total, true).').');
        }

        $ids = array_unique(array_column($rows, 'employee'));
        $staff = User::query()->whereIn('payroll_id', $ids)->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get(['id', 'name', 'payroll_id'])->keyBy('payroll_id');
        $jobIds = [];
        foreach ($rows as $row) {
            if ($row['basis'] === 'job') {
                $jobIds = [...$jobIds, ...array_keys($row['weights'])];
            }
        }
        $jobs = Project::query()->standing()->whereKey(array_unique($jobIds))->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->with('latestCostingStep')->get()->keyBy('id');
        if (PayrollImport::query()->where('active', true)->where('provider', $run['provider'])->where('reference', $run['reference'])->when($lock, fn ($q) => $q->lockForUpdate())->first()) {
            PayrollFiles::fail('This provider run is already approved.');
        }
        $previous = DB::table('payroll_import_people')->join('payroll_imports', 'payroll_imports.id', '=', 'payroll_import_id')
            ->where('active', true)->whereIn('user_id', $staff->pluck('id'))->get(['user_id', 'starts_on', 'ends_on', 'variable_period'])->groupBy('user_id');
        $offices = Location::query()->active()->pluck('name', 'id');
        $employees = $targets = $claimed = [];
        $linked = 0;
        foreach ($rows as $row) {
            $employee = $staff->get($row['employee']);
            if (! $employee || $employee->payroll_id !== $row['employee']) {
                PayrollFiles::fail("No exact payroll ID for {$row['employee']}. Check the employee mapping.");
            }
            $period = $row['period'];
            foreach ($previous->get($employee->id, collect()) as $prior) {
                if ($prior->starts_on <= $run['ends_on'] && $prior->ends_on >= $run['starts_on']) {
                    PayrollFiles::fail("{$employee->name} already has payroll for overlapping service dates. Check the earlier run.");
                }
                if ($period && $prior->variable_period === $period) {
                    PayrollFiles::fail("Variable pay for {$employee->name} in {$period} was already matched.");
                }
            }
            $projectPay = 0;
            $entryIds = [];
            if ($period) {
                $claim = $employee->id.'|'.$period;
                $entries = CompensationEntry::query()->where('user_id', $employee->id)->where('period', $period)
                    ->where('kind', '!=', CompensationEntry::KIND_PROJECTED)->orderBy('id')->get();
                if (isset($claimed[$claim]) || $entries->isEmpty() || ! PayrollPeriod::query()->where('period', $period)->exists() || (int) $entries->sum('amount_cents') !== $row['variable']) {
                    PayrollFiles::fail("Check {$employee->name} against the finalized variable pay for {$period}. Match the net amount once.");
                }
                $claimed[$claim] = true;
                $entryIds = $entries->modelKeys();
                $projectPay = (int) $entries->whereNotNull('project_id')->sum('amount_cents');
                $linked += $projectPay;
            }
            $base = $row['gross'] - $projectPay;
            if ($base < 0) {
                PayrollFiles::fail("Check the project pay included in gross for {$employee->name}.");
            }
            $wages = Money::allocate($base, $row['weights']);
            $burden = Money::allocate($row['taxes'] + $row['benefits'], $row['weights']);
            $splits = [];
            foreach ($row['weights'] as $id => $units) {
                $job = $row['basis'] === 'job' ? $jobs->get($id) : null;
                $office = $job->location_id ?? ($id ?: null);
                if (($row['basis'] === 'job' && ! $job) || ($office && ! $offices->has($office))) {
                    PayrollFiles::fail("Check the active {$row['basis']} target #{$id} for {$employee->name}.");
                }
                $label = $office ? $offices[$office] : 'Corporate';
                $label .= $job ? ' · Job #'.$job->id : '';
                $key = $row['month'].'|'.$row['basis'].'|'.$id;
                $amount = ($wages[$id] ?? 0) + ($burden[$id] ?? 0);
                $targets[$key] ??= ['earned_month' => $row['month'], 'location_id' => $office, 'project_id' => $job?->id, 'label' => $label,
                    'wages' => 0, 'manual' => 0, 'cost_ids' => [], 'amount_cents' => 0];
                $targets[$key]['wages'] += $wages[$id] ?? 0;
                $targets[$key]['amount_cents'] += $amount;
                $splits[] = ['label' => $label, 'weight' => $units, 'amount' => $amount];
            }
            $employees[] = $row + ['user_id' => $employee->id, 'name' => $employee->name, 'linked' => $projectPay, 'entry_ids' => $entryIds, 'splits' => $splits];
        }

        $manual = 0;
        foreach ($targets as $key => $target) {
            if (! $target['project_id']) {
                continue;
            }
            $project = $jobs->findOrFail($target['project_id']);
            $month = $target['earned_month'];
            $from = max($run['starts_on'], $month.'-01');
            $to = min($run['ends_on'], CarbonImmutable::parse($month.'-01')->endOfMonth()->toDateString());
            if (PayrollImport::allocations()->where('project_id', $project->id)->where('earned_month', $month)
                ->where('starts_on', '<=', $to)->where('ends_on', '>=', $from)->exists()) {
                PayrollFiles::fail("Job #{$project->id} already has labor for overlapping dates. Review the prior run.");
            }
            $costs = ProjectCost::query()->where('project_id', $project->id)->where('kind', 'labour')->whereNull('voided_at')
                ->where('spent_on', '>=', $from)->where('spent_on', '<', CarbonImmutable::parse($to)->addDay()->toDateString())
                ->orderBy('id')->get();
            $existing = (int) $costs->sum('amount_cents');
            if ($existing && ! in_array($existing, [$target['wages'], $target['amount_cents']], true)) {
                PayrollFiles::fail("Manual W-2 labor on job #{$project->id} in {$month} does not match wages or total employer cost. Reconcile it first.");
            }
            $purchases = Purchase::query()->whereIn('project_cost_id', $costs->modelKeys())->when($lock, fn ($q) => $q->lockForUpdate())->get();
            if ($purchases->whereIn('state', ['posting', 'posted'])->isNotEmpty()) {
                PayrollFiles::fail("Manual labor on job #{$project->id} already has an accounting posting. Review it with Finance.");
            }
            $manual += $existing;
            $targets[$key]['cost_ids'] = array_values($costs->map(fn (ProjectCost $cost): int => $cost->id)->all());
            $targets[$key]['manual'] = $existing;
            $targets[$key]['amount_cents'] -= $existing;
            if ($targets[$key]['amount_cents'] > 0) {
                self::checkUnlocked($project);
            }
        }
        $targets = array_values($targets);
        $result = compact('run', 'employees', 'targets', 'gross', 'taxes', 'benefits', 'linked', 'manual', 'total');

        return $result + ['digest' => hash('sha256', json_encode($result, JSON_THROW_ON_ERROR))];
    }
}
