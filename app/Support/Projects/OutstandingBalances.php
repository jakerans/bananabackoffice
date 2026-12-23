<?php

namespace App\Support\Projects;

use App\Models\Location;
use App\Models\Project;
use App\Models\ProjectBalanceAdjustment;
use App\Models\ProjectInvoice;
use App\Models\ProjectPayment;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * Evaluate indexed sums in one read, scoped to the caller's projects.
 * Selecting each ledger separately avoids multiplying payments by invoices.
 *
 * @phpstan-type Balance array{cents: int, location: int, final: ?string}
 */
final class OutstandingBalances
{
    public const int PER_PAGE = 25;

    public const array AGES = [
        'not_due' => 'Not yet due',
        'late' => 'Late, days 7 to 13',
        'escalated' => 'Late, days 14 to 29',
        'collections' => 'Collections, 30 days or more',
    ];

    /** @return list<string> */
    public static function sections(): array
    {
        return [...array_keys(self::AGES), 'deposits', 'approvals', 'adjustments', 'exceptions'];
    }

    /**
     * Group all outstanding cents using each location's own calendar. Fetch
     * detailed ledgers for the visible rows together, across all sections.
     *
     * @param  Collection<int, Location>  $locations
     * @param  array<string, int>  $pages
     * @return array<string, array{total: int, rows: LengthAwarePaginator<int, Payments>}>
     */
    public static function pages(Collection $locations, array $pages): array
    {
        $dates = $locations->mapWithKeys(fn ($location): array => [$location->id => RoughTimeframe::today($location)]);
        $jobs = Project::query()->whereIn('location_id', $dates->keys())->orderBy('projects.id');
        $sections = array_fill_keys([...array_keys(self::AGES), 'deposits'], []);
        foreach (self::amounts($jobs) as $id => $amount) {
            $days = $amount['final'] === null ? null : (int) CarbonImmutable::parse($amount['final'], 'UTC')->diffInDays($dates[$amount['location']]);
            $section = match (true) {
                $days === null => 'deposits',
                $days >= Payments::COLLECTIONS_DAYS => 'collections',
                $days >= 14 => 'escalated',
                $days >= Payments::DUE_DAYS => 'late',
                default => 'not_due',
            };
            $sections[$section][$id] = ['days' => $days, 'cents' => $amount['cents']];
        }

        $visible = [];
        $selected = [];
        foreach ($sections as $key => $items) {
            $pages[$key] = max(1, min($pages[$key] ?? 1, (int) ceil(count($items) / self::PER_PAGE)));
            $selected[$key] = collect($items)->sortByDesc('days')->forPage($pages[$key], self::PER_PAGE)->keys();
            array_push($visible, ...$selected[$key]->all());
        }

        $visibleJobs = $jobs->whereKey($visible)->get();
        $details = Payments::forJobs($visibleJobs)->keyBy(fn (Payments $item): int => $item->project->id);
        if ($details->contains(fn (Payments $item): bool => $item->final()?->awaitsEmail() === true)) {
            $visibleJobs->loadMissing('invoices.recorder.accessGrants');
        }
        $result = [];
        foreach ($sections as $key => $items) {
            $rows = $selected[$key]->map(fn (int $id) => $details->get($id))->filter(fn (?Payments $item): bool => $item !== null
                && $item->balanceCents() > 0 && ($item->final() === null) === ($key === 'deposits'))->values();
            $result[$key] = [
                'total' => array_sum(array_column($items, 'cents')),
                'rows' => new LengthAwarePaginator($rows, count($items), self::PER_PAGE, $pages[$key], ['pageName' => $key.'Page']),
            ];
        }

        return $result;
    }

    /**
     * @param  Builder<Project>  $projects
     * @return Collection<int, Balance> Outstanding balances keyed by project ID.
     */
    public static function amounts(Builder $projects): Collection
    {
        $active = fn (Builder $invoices) => $invoices->whereNull('voided_at');
        $approved = fn (Builder $adjustments) => $adjustments->where('status', ProjectBalanceAdjustment::STATUS_APPROVED);
        $totals = (clone $projects)->select(['projects.id', 'projects.location_id'])
            ->withSum(['invoices as invoiced' => $active], 'amount_cents')
            ->withMax(['invoices as final_day' => fn (Builder $invoices) => $active($invoices)->where('kind', ProjectInvoice::KIND_FINAL)], 'sent_on')
            ->withSum(['payments as paid' => self::countedPayments(...)], 'amount_cents')
            ->withSum(['balanceAdjustments as reductions' => fn (Builder $adjustments) => $approved($adjustments)
                ->whereIn('kind', [ProjectBalanceAdjustment::CREDIT, ProjectBalanceAdjustment::WRITE_OFF])], 'amount_cents')
            ->withSum(['balanceAdjustments as refunded' => fn (Builder $adjustments) => $approved($adjustments)
                ->where('kind', ProjectBalanceAdjustment::REFUND)->whereNotNull('paid_on')], 'amount_cents');

        $balances = [];
        foreach ($totals->toBase()->cursor() as $row) {
            $cents = Payments::netCents((int) $row->invoiced, (int) $row->paid, (int) $row->reductions, (int) $row->refunded);
            if ($row->invoiced !== null && $cents > 0) {
                $balances[(int) $row->id] = ['cents' => $cents, 'location' => (int) $row->location_id, 'final' => $row->final_day === null ? null : (string) $row->final_day];
            }
        }

        return collect($balances);
    }

    /** @param  Builder<ProjectPayment>  $payments */
    private static function countedPayments(Builder $payments): void
    {
        $payments->counted();
    }

    /**
     * @param  Builder<Project>  $projects
     * @return Collection<int, Payments>
     */
    public static function finals(Builder $projects): Collection
    {
        $ids = self::amounts($projects)->whereNotNull('final')->keys()->all();

        return Payments::forJobs($projects->whereKey($ids)->orderBy('projects.id')->get())
            ->filter(fn (Payments $payments): bool => $payments->hasOpenBalance())->values();
    }
}
