<?php

namespace App\Support\Reports;

use App\Models\Accrual;
use App\Models\CompensationEntry;
use App\Models\Location;
use App\Models\MonthlyClose;
use App\Models\PayrollImport;
use App\Models\Project;
use App\Models\ProjectBalanceAdjustment;
use App\Models\ProjectChangeOrder;
use App\Models\ProjectJobCostingStep;
use App\Models\Purchase;
use App\Models\User;
use App\Models\WarrantyCost;
use App\Support\Compensation\PayPeriods;
use App\Support\Money;
use App\Support\Queue\CallingHours;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Monthly operating results. Compute shares across offices before projecting the authorized columns. */
final class ManagementProfit
{
    public const array LINES = [
        'revenue' => 'Closed revenue',
        'payouts' => 'Subcontractor payouts',
        'costs' => 'Other direct job costs',
        'warranty' => 'Warranty costs',
        'direct_accrual' => 'Direct accruals less reversals',
        'gross' => 'Gross profit',
        'debt' => 'Bad debt',
        'pay' => 'Project variable compensation',
        'payroll' => 'Location payroll and employer costs',
        'local' => 'Location overhead',
        'office_accrual' => 'Location accruals less reversals',
        'before' => 'Profit before corporate overhead',
        'allocated' => 'Corporate overhead allocated',
        'unallocated' => 'Corporate overhead unallocated',
        'after' => 'Profit after corporate overhead',
        'review' => 'Overhead awaiting review · excluded',
        'unposted' => 'Approved overhead awaiting posting · included',
    ];

    /** @var array<int,array<string,int>> */
    public array $columns = [];

    /** @var array<string,int> */
    public array $previous = [];

    /** @var array<string,array<string,int>> */
    public array $monthly = [];

    /** @var list<array{id:int,location:string,month:string,correction:bool,revenue:int,cost:int}> */
    public array $jobs = [];

    /** @var list<Purchase> */
    public array $expenses = [];

    /** @var array{jobs:int,contract:int,costs:int,reserved:int,margin:int} */
    public readonly array $forecast;

    public int $postedCorporate = 0;

    public int $openAccruals = 0;

    public int $corporateAccrualCents = 0;

    /** @var list<string> */
    public array $finalMonths = [];

    public function status(): string
    {
        return ! $this->finalMonths ? 'Preliminary' : (count($this->finalMonths) === count($this->months) ? 'Final' : 'Partially final');
    }

    /** @var array<string,array<int,array<string,int>>> */
    private array $entries = [];

    /** @var array<string,int> */
    private array $corporate = [];

    /** @var list<string> */
    public readonly array $priorMonths;

    /**
     * @param  Collection<int,Location>  $shown
     * @param  list<string>  $months
     */
    public function __construct(public readonly Collection $shown, public readonly array $months, public readonly bool $company, User $user)
    {
        $first = CarbonImmutable::parse($months[0].'-01');
        $from = $first->subMonths(count($months));
        $this->priorMonths = FinanceReport::for($shown, $from, $first->subDay())->months();
        $period = [...$this->priorMonths, ...$months];
        $offices = Location::query()->active()->orderBy('id')->get()->keyBy('id');
        $visible = $shown->keyBy('id');
        $empty = array_fill_keys(array_keys(self::LINES), 0);
        $this->previous = $empty;
        foreach ($period as $month) {
            $this->entries[$month] = array_fill_keys($offices->modelKeys(), $empty);
        }
        $this->closes($offices, $visible, $from, CarbonImmutable::parse(last($months).'-01')->addMonth());
        $this->otherCosts($visible, $period);
        $this->accruals($visible, $period);
        $this->overhead($visible, $from->toDateString(), CarbonImmutable::parse(last($months).'-01')->endOfMonth()->toDateString(), $user);
        $this->forecast = $this->forecast($visible);
        $closed = MonthlyClose::query()->whereNotNull('locked_at')->whereIn('month', $period)->get()->keyBy('month');
        $this->adjustments($visible, $period);

        foreach ($this->entries as $month => $rows) {
            $sealed = $closed->get($month)?->snapshot;
            $pool = $this->corporate[$month] ?? 0;
            $shares = self::allocate($pool, $rows);
            $current = in_array($month, $months, true);
            $combined = $empty;
            foreach ($visible as $id => $office) {
                $row = $rows[$id] ?? $empty;
                $row['gross'] = $row['revenue'] - $row['payouts'] - $row['costs'] - $row['warranty'] - $row['direct_accrual'];
                $row['before'] = $row['gross'] - $row['debt'] - $row['pay'] - $row['payroll'] - $row['local'] - $row['office_accrual'];
                $row['allocated'] = $shares[$id] ?? 0;
                $row['after'] = $row['before'] - $row['allocated'];
                if ($sealed) {
                    $row = $sealed['columns'][$id] ?? $empty;
                }
                if ($current) {
                    $this->columns[$id] = self::plus($this->columns[$id] ?? $empty, $row);
                }
                $combined = self::plus($combined, $row);
            }
            if ($sealed && $current) {
                $this->finalMonths[] = $month;
            }
            if ($company && $sealed) {
                $combined = $sealed['columns'][0];
            } elseif ($company) {
                $combined['unallocated'] = $pool - array_sum($shares);
                $combined['after'] -= $combined['unallocated'];
                foreach (['review', 'unposted'] as $field) {
                    $combined[$field] += $rows[0][$field] ?? 0;
                }
            }
            if ($current) {
                $this->monthly[$month] = $combined;
                if ($company) {
                    $this->columns[0] = self::plus($this->columns[0] ?? $empty, $combined);
                }
            } else {
                $this->previous = self::plus($this->previous, $combined);
            }
        }
        $this->entries = $this->corporate = [];
    }

    /**
     * @param  Collection<int,Location>  $visible
     * @param  list<string>  $period
     */
    private function adjustments(Collection $visible, array $period): void
    {
        $late = DB::table('monthly_close_adjustments')->whereIn('month', $period)
            ->where(fn ($q) => $q->whereNull('location_id')->orWhereIn('location_id', $visible->keys()))->get();
        foreach ($late as $row) {
            if ($row->location_id === null) {
                $this->corporate[$row->month] = ($this->corporate[$row->month] ?? 0) + $row->amount_cents;
            } else {
                $line = $row->purchase_id ? 'local' : 'payroll';
                $this->entries[$row->month][$row->location_id][$line] += $row->amount_cents;
            }
        }
    }

    /** @param array<string,int> $a
     * @param  array<string,int>  $b
     * @return array<string,int>
     */
    private static function plus(array $a, array $b): array
    {
        foreach ($b as $key => $value) {
            $a[$key] += $value;
        }

        return $a;
    }

    /** Largest remainders win spare cents, ties in Location ID order.
     * @param  array<int,array<string,int>>  $rows
     * @return array<int,int>
     */
    private static function allocate(int $pool, array $rows): array
    {
        $weights = array_filter(array_map(fn (array $r): int => max(0, $r['revenue'] ?? 0), $rows));

        $shares = Money::allocate(abs($pool), $weights);

        return $pool < 0 ? array_map(fn (int $share): int => -$share, $shares) : $shares;
    }

    /**
     * The two legs can fall in different report windows. Keep the corporate
     * adjustment in its month's pool, including a net credit in a later month.
     *
     * @param  Collection<int,Location>  $visible
     * @param  list<string>  $period
     */
    private function accruals(Collection $visible, array $period): void
    {
        $end = last($period);
        $entries = Accrual::query()->where('month', '<=', $end)
            ->where(fn ($q) => $q->whereNull('reversal_month')->orWhere('reversal_month', '>=', $period[0]))
            ->where(fn ($q) => $q->whereNull('location_id')->orWhereIn('location_id', $visible->keys()))
            ->select(['month', 'reversal_month', 'amount_cents', 'location_id', 'project_id'])->toBase()->cursor();
        foreach ($entries as $entry) {
            if (($entry->location_id || $this->company) && (! $entry->reversal_month || $entry->reversal_month > $end)) {
                $this->openAccruals++;
            }
            foreach (['month' => 1, 'reversal_month' => -1] as $leg => $sign) {
                $month = $entry->$leg;
                if (! isset($this->entries[$month])) {
                    continue;
                }
                $amount = $sign * $entry->amount_cents;
                if ($entry->location_id === null) {
                    $this->corporate[$month] = ($this->corporate[$month] ?? 0) + $amount;
                    if ($this->company && in_array($month, $this->months, true)) {
                        $this->corporateAccrualCents += $amount;
                    }
                } else {
                    $line = $entry->project_id ? 'direct_accrual' : 'office_accrual';
                    $this->entries[$month][$entry->location_id][$line] += $amount;
                }
            }
        }
    }

    /** The last close before each close is its baseline, even outside the selected months.
     * @param  Collection<int,Location>  $offices
     * @param  Collection<int,Location>  $visible
     */
    private function closes(Collection $offices, Collection $visible, CarbonImmutable $from, CarbonImmutable $until): void
    {
        $steps = ProjectJobCostingStep::query()->from('project_job_costing_steps as s')
            ->join('projects as p', 'p.id', '=', 's.project_id')
            ->whereIn('p.location_id', $offices->keys())->where('s.kind', ProjectJobCostingStep::KIND_CLOSED)
            ->whereBetween('s.created_at', [$from->subDay(), $until->addDay()])
            ->select(['s.*', 'p.location_id'])
            ->selectSub(ProjectJobCostingStep::query()->select('id')->whereColumn('project_id', 's.project_id')
                ->where('kind', ProjectJobCostingStep::KIND_CLOSED)->whereColumn('id', '<', 's.id')->orderByDesc('id')->limit(1), 'prior_id')
            ->orderByDesc('s.id')->get();
        $prior = ProjectJobCostingStep::query()->whereKey($steps->pluck('prior_id')->filter()->all())->get()->keyBy('id');
        foreach ($steps as $step) {
            $id = (int) $step->getAttribute('location_id');
            $month = PayPeriods::of($step->created_at ?? throw new \LogicException('Undated close'), $offices[$id]);
            if (! isset($this->entries[$month])) {
                continue;
            }
            $old = $prior->get($step->getAttribute('prior_id'));
            $revenue = $step->revenue_cents - ($old->revenue_cents ?? 0);
            $payouts = $step->payouts_cents - ($old->payouts_cents ?? 0);
            $costs = $step->costs_cents - ($old->costs_cents ?? 0);
            $this->entries[$month][$id]['revenue'] += $revenue;
            $this->entries[$month][$id]['payouts'] += $payouts;
            $this->entries[$month][$id]['costs'] += $costs;
            if ($visible->has($id) && in_array($month, $this->months, true)) {
                $this->jobs[] = ['id' => $step->project_id, 'location' => $visible[$id]->name, 'month' => $month, 'correction' => $old !== null, 'revenue' => $revenue, 'cost' => $payouts + $costs];
            }
        }
    }

    /**
     * @param  Collection<int,Location>  $visible
     * @param  list<string>  $period
     */
    private function otherCosts(Collection $visible, array $period): void
    {
        $imports = PayrollImport::allocations()->whereNull('project_id')->whereIn('earned_month', $period)
            ->where(fn ($q) => $q->whereNull('location_id')->orWhereIn('location_id', $visible->keys()))
            ->groupBy('earned_month', 'location_id')->selectRaw('earned_month, location_id, SUM(amount_cents) AS cost')->get();
        foreach ($imports as $line) {
            if ($line->location_id === null) {
                $this->corporate[$line->earned_month] = (int) $line->cost;
            } else {
                $this->entries[$line->earned_month][$line->location_id]['payroll'] += (int) $line->cost;
            }
        }

        $pay = CompensationEntry::query()->join('projects', 'projects.id', '=', 'compensation_entries.project_id')
            ->whereIn('location_id', $visible->keys())->whereIn('period', $period)
            ->where('kind', '!=', CompensationEntry::KIND_PROJECTED)
            ->groupBy('location_id', 'period')->selectRaw('location_id, period, SUM(amount_cents) AS amount')->toBase()->get();
        foreach ($pay as $row) {
            $this->entries[$row->period][$row->location_id]['pay'] += (int) $row->amount;
        }

        foreach ($visible as $id => $office) {
            $zone = CallingHours::timezoneFor($office);
            $range = [CarbonImmutable::parse($period[0].'-01', $zone)->utc(), CarbonImmutable::parse(last($period).'-01', $zone)->endOfMonth()->utc()];
            $inOffice = fn ($q) => $q->where('location_id', $id);
            $debts = ProjectBalanceAdjustment::query()->whereHas('project', $inOffice)
                ->where('kind', ProjectBalanceAdjustment::WRITE_OFF)->where('status', ProjectBalanceAdjustment::STATUS_APPROVED)
                ->whereBetween('decided_at', $range)->get();
            foreach ($debts as $debt) {
                if ($debt->decided_at) {
                    $this->entries[PayPeriods::of($debt->decided_at, $office)][$id]['debt'] += $debt->amount_cents;
                }
            }
            $costs = WarrantyCost::query()->whereHas('project', $inOffice)
                ->where(fn ($q) => $q->whereBetween('created_at', $range)->orWhereBetween('voided_at', $range))->get();
            foreach ($costs as $cost) {
                foreach (['created_at' => 1, 'voided_at' => -1] as $date => $sign) {
                    $at = $cost->getAttribute($date);
                    if ($at && isset($this->entries[$month = PayPeriods::of($at, $office)])) {
                        $this->entries[$month][$id]['warranty'] += $sign * $cost->amount_cents;
                    }
                }
            }
        }
    }

    /** @param Collection<int,Location> $visible */
    private function overhead(Collection $visible, string $from, string $to, User $user): void
    {
        $expenses = Purchase::query()->whereNull('project_id')->whereBetween('spent_on', [$from, $to])
            ->where(fn ($q) => $q->whereIn('location_id', $visible->keys())->orWhere('corporate', true))
            ->whereIn('state', ['review', 'ready', 'posting', 'posted'])->with('location')->latest('spent_on')->get();
        foreach ($expenses as $expense) {
            $month = $expense->spent_on?->format('Y-m');
            if (! $month) {
                continue;
            }
            $current = in_array($month, $this->months, true);
            $id = $expense->corporate ? 0 : $expense->location_id;
            if ($current && ($id || $this->company) && $user->can('view', $expense)) {
                $this->expenses[] = $expense;
            }
            $this->entries[$month][$id] ??= ['review' => 0, 'unposted' => 0];
            if ($expense->state === 'review') {
                $this->entries[$month][$id]['review'] += $expense->amount_cents;

                continue;
            }
            if ($expense->state !== 'posted') {
                $this->entries[$month][$id]['unposted'] += $expense->amount_cents;
            }
            if ($expense->corporate) {
                $this->corporate[$month] = ($this->corporate[$month] ?? 0) + $expense->amount_cents;
                if ($current && $this->company && $expense->state === 'posted') {
                    $this->postedCorporate += $expense->amount_cents;
                }
            } else {
                $this->entries[$month][$id]['local'] += $expense->amount_cents;
            }
        }
        (new \Illuminate\Database\Eloquent\Collection($this->expenses))->load('receipts');
    }

    /**
     * Jobs awaiting their first close. A reopened job already has its original figures in results.
     *
     * @param  Collection<int,Location>  $visible
     * @return array{jobs:int,contract:int,costs:int,reserved:int,margin:int}
     */
    private function forecast(Collection $visible): array
    {
        $open = Project::query()->standing()->whereIn('location_id', $visible->keys())
            ->whereDoesntHave('jobCostingSteps', fn ($q) => $q->where('kind', ProjectJobCostingStep::KIND_CLOSED));
        $reserved = (int) Purchase::query()->whereIn('project_id', (clone $open)->select('id'))->where('state', 'reserved')->sum('cap_cents');
        $jobs = $open->select(['id', 'sold_cents'])
            ->withSum('workPackages as payouts', 'payout_cents')
            ->withSum(['costs as actual' => fn ($q) => $q->whereNull('voided_at')], 'amount_cents')
            ->withSum(['changeOrders as changes' => fn ($q) => $q->where('status', ProjectChangeOrder::STATUS_SIGNED)], 'price_change_cents')
            ->withSum(['balanceAdjustments as credits' => fn ($q) => $q->where('status', ProjectBalanceAdjustment::STATUS_APPROVED)->where('kind', ProjectBalanceAdjustment::CREDIT)], 'amount_cents')
            ->toBase()->get();
        $contract = (int) $jobs->sum('sold_cents') + (int) $jobs->sum('changes') - (int) $jobs->sum('credits');
        $labor = (int) PayrollImport::allocations()->whereIn('project_id', $jobs->pluck('id'))->sum('amount_cents');
        $costs = (int) $jobs->sum('payouts') + (int) $jobs->sum('actual') + $labor;

        return ['jobs' => $jobs->count(), 'contract' => $contract, 'costs' => $costs, 'reserved' => $reserved, 'margin' => $contract - $costs - $reserved];
    }

    /** @return array<string,int> */
    public function total(): array
    {
        return array_reduce($this->monthly, self::plus(...), array_fill_keys(array_keys(self::LINES), 0));
    }
}
