<?php

namespace App\Actions\Locations;

use App\Actions\Audit\RecordAuditEvent;
use App\Enums\AuditAction;
use App\Models\Location;
use App\Models\LocationSalesTarget;
use App\Models\User;
use App\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Set a Location's sold-revenue goals for a year, each month by itself
 * (docs/slice-42-goals-plan.md; decision 241): a painting company's months
 * are not alike, so the goal for January is not the goal for June. The
 * quarter's goal and the year's are the sum of their months.
 *
 * Whoever manages Locations. Goals are kept as the monthly targets always
 * were (decision 183): a month's goal stands until a later month's is set,
 * so only the months that change are written, and the year after is left as
 * it was. Nothing is changed in place.
 */
class SetYearSalesGoals
{
    public function __construct(private RecordAuditEvent $recordAuditEvent) {}

    /**
     * @param  array<int|string, string|null>  $months  Dollars as typed, by month number 1 to 12. A month left empty keeps the goal it has.
     * @return int How many months changed.
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function handle(Location $location, int $year, array $months, User $actor): int
    {
        Gate::forUser($actor)->authorize('update', $location);

        if ($year < 2020 || $year > 2100) {
            throw ValidationException::withMessages(['goalYear' => __('Choose the year.')]);
        }

        $typed = [];

        foreach (range(1, 12) as $month) {
            $value = trim((string) ($months[$month] ?? ''));

            if ($value === '') {
                continue;
            }

            $typed[$month] = Money::toCents($value)
                ?? throw ValidationException::withMessages(['goalMonths.'.$month => __('Give the goal in dollars, like 250,000.')]);
        }

        return DB::transaction(function () use ($location, $year, $typed, $actor): int {
            $location = Location::query()->lockForUpdate()->findOrFail($location->id);
            $nextJanuary = sprintf('%04d-01', $year + 1);
            $after = LocationSalesTarget::for($location->id, $nextJanuary);
            $changed = 0;

            foreach ($typed as $month => $cents) {
                $key = sprintf('%04d-%02d', $year, $month);
                $before = LocationSalesTarget::for($location->id, $key);

                if ($before === $cents) {
                    continue;
                }

                $this->write($location, $key, $cents, $actor);

                $this->recordAuditEvent->handle(
                    AuditAction::LocationSalesTargetChanged,
                    $location,
                    actor: $actor,
                    before: ['amount_cents' => $before],
                    after: ['amount_cents' => $cents, 'month' => $key],
                    location: $location,
                );

                // The month after keeps the goal it showed, where it has none of its own.
                $following = sprintf('%04d-%02d', $year, $month + 1);

                if ($month < 12 && ! isset($typed[$month + 1]) && $before !== null && ! $this->hasOwn($location, $following)) {
                    $this->write($location, $following, $before, $actor);
                }

                $changed++;
            }

            // The year after is not this year's to change.
            if ($after !== null && LocationSalesTarget::for($location->id, $nextJanuary) !== $after) {
                $this->write($location, $nextJanuary, $after, $actor);
            }

            return $changed;
        });
    }

    private function hasOwn(Location $location, string $month): bool
    {
        return LocationSalesTarget::query()->where('location_id', $location->id)->where('month_from', $month)->exists();
    }

    private function write(Location $location, string $month, int $cents, User $actor): void
    {
        (new LocationSalesTarget)->forceFill([
            'location_id' => $location->id,
            'month_from' => $month,
            'amount_cents' => $cents,
            'recorded_by' => $actor->id,
            'recorded_by_name' => $actor->name,
        ])->save();
    }
}
