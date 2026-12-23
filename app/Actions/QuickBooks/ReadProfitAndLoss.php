<?php

namespace App\Actions\QuickBooks;

use App\Models\Location;
use App\Models\LocationProfitAndLoss;
use App\Models\QuickBooksConnection;
use App\Support\Queue\CallingHours;
use App\Support\QuickBooks\ProfitAndLossReport;
use App\Support\QuickBooks\QuickBooksClient;
use App\Support\QuickBooks\QuickBooksUnavailable;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Read a Location's profit and loss for a month from its QuickBooks company
 * (docs/slice-28-quickbooks-plan.md, step 28b; decision 189, questions 5 and
 * 6): the month so far, in the Location's calendar, on the accrual basis,
 * kept with when it was read. Read again, it replaces what was read before.
 */
class ReadProfitAndLoss
{
    public function __construct(private QuickBooksClient $client) {}

    /**
     * @throws QuickBooksUnavailable
     */
    public function handle(Location $location, string $month): LocationProfitAndLoss
    {
        $connection = QuickBooksConnection::forOffice($location->id)
            ?? throw new QuickBooksUnavailable(__(':location is not connected to QuickBooks.', ['location' => $location->name]));

        $timezone = CallingHours::timezoneFor($location);
        $start = CarbonImmutable::createFromFormat('!Y-m', $month, $timezone) ?? throw new QuickBooksUnavailable(__('That month cannot be read.'));
        $today = CarbonImmutable::now($timezone)->startOfDay();
        $end = $start->endOfMonth()->startOfDay()->min($today);

        $department = $connection->tags($location->id)['DepartmentRef']['value'] ?? null;
        $dates = [
            'start_date' => $start->toDateString(),
            'end_date' => $end->toDateString(),
            'accounting_method' => 'Accrual',
        ];
        $read = function (array $filter) use ($connection, $dates): array {
            $totals = ProfitAndLossReport::totals($this->client->get($connection, 'reports/ProfitAndLoss', $dates + $filter));

            return [
                'income_cents' => $totals['income'],
                'cost_of_goods_cents' => $totals['costOfGoods'],
                'expenses_cents' => $totals['expenses'],
                'net_operating_income_cents' => $totals['netOperatingIncome'],
                'net_income_cents' => $totals['netIncome'],
                'read_at' => now(),
            ];
        };
        $figures = $read($department !== null ? ['department' => $department] : []);

        $statement = LocationProfitAndLoss::withoutGlobalScope('currentBooks')->where('location_id', $location->id)->where('month', $month)->first() ?? new LocationProfitAndLoss;
        $statement->forceFill([
            'location_id' => $location->id,
            'month' => $month,
            'stale_books' => false,
            ...$figures,
        ])->save();

        if ($department !== null && $connection->location_id === $location->id) {
            DB::table('company_profit_and_losses')->upsert([[
                'realm_hash' => hash('sha256', $connection->realm_id),
                'month' => $month,
                ...$read([]),
            ]], ['realm_hash', 'month']);
        }

        return $statement;
    }

    /**
     * Read this month and last month for every connected Location, or the
     * ones given. A Location QuickBooks cannot answer for is skipped and
     * named; the others are still read.
     *
     * @param  list<int>|null  $locationIds
     * @return array{read: int, failed: list<string>}
     */
    public function recent(?array $locationIds = null): array
    {
        $read = 0;
        $failed = [];

        $ids = QuickBooksConnection::connectedOfficeIds();
        foreach (Location::query()->whereIn('id', $locationIds === null ? $ids : array_intersect($ids, $locationIds))->get() as $office) {
            $thisMonth = CarbonImmutable::now(CallingHours::timezoneFor($office))->startOfMonth();

            try {
                foreach ([$thisMonth->subMonth(), $thisMonth] as $month) {
                    $this->handle($office, $month->format('Y-m'));
                    $read++;
                }
            } catch (QuickBooksUnavailable) {
                $failed[] = $office->name;
            }
        }

        return ['read' => $read, 'failed' => $failed];
    }
}
