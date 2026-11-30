<?php

use App\Actions\Locations\ChangeSalesTarget;
use App\Actions\Locations\SetYearSalesGoals;
use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\AuditEvent;
use App\Models\Location;
use App\Models\LocationSalesTarget;
use App\Models\SaleEntry;
use App\Models\User;
use App\Support\Performance\ExecutiveBoard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * Slice 42 (docs/slice-42-goals-plan.md; decision 241): a Location's sold
 * revenue goals for a year, each month by itself; the quarter and the year
 * add up from the months. Made-up figures.
 */

beforeEach(function () {
    $this->travelTo('2026-05-20 15:00:00');

    $this->lakeview = Location::factory()->create(['name' => 'Lakeview']);
    $this->owner = User::factory()->withRoleEverywhere(Role::Owner)->create(['name' => 'Olive Owner']);
    $this->manager = User::factory()->withRoleAt(Role::LocationManager, $this->lakeview)->create(['name' => 'Morgan Manager']);
    $this->sam = User::factory()->withRoleAt(Role::SalesConsultant, $this->lakeview)->create(['name' => 'Sam Sales']);
});

/**
 * @return array<int, int|null> Each month's goal of a year, in dollars.
 */
function goalsOf(Location $location, int $year): array
{
    $goals = [];

    foreach (range(1, 12) as $month) {
        $cents = LocationSalesTarget::for($location->id, sprintf('%04d-%02d', $year, $month));
        $goals[$month] = $cents === null ? null : intdiv($cents, 100);
    }

    return $goals;
}

test('each month of a year has its own goal, and the quarter and the year add up from them', function () {
    $months = [1 => '50,000', 2 => '50,000', 3 => '80,000', 4 => '120,000', 5 => '150,000', 6 => '150,000', 7 => '150,000', 8 => '140,000', 9 => '120,000', 10 => '100,000', 11 => '60,000', 12 => '40,000'];

    expect(app(SetYearSalesGoals::class)->handle($this->lakeview, 2026, $months, $this->owner))->toBe(9);

    expect(goalsOf($this->lakeview, 2026))->toBe([1 => 50000, 2 => 50000, 3 => 80000, 4 => 120000, 5 => 150000, 6 => 150000, 7 => 150000, 8 => 140000, 9 => 120000, 10 => 100000, 11 => 60000, 12 => 40000])
        // The second quarter, and the year.
        ->and(LocationSalesTarget::forMonths($this->lakeview->id, '2026-04', 3))->toBe(42000000)
        ->and(LocationSalesTarget::forMonths($this->lakeview->id, '2026-01', 12))->toBe(121000000)
        ->and(AuditEvent::query()->where('action', AuditAction::LocationSalesTargetChanged)->count())->toBe(9);

    // Saved again as it is, nothing is written.
    expect(app(SetYearSalesGoals::class)->handle($this->lakeview, 2026, $months, $this->owner))->toBe(0);
});

test('changing one month leaves the months around it, and the year after, as they were', function () {
    app(ChangeSalesTarget::class)->handle($this->lakeview, '100,000', '2026-01', $this->owner);
    app(ChangeSalesTarget::class)->handle($this->lakeview, '110,000', '2027-01', $this->owner);

    // Only June is typed; the rest are left empty.
    app(SetYearSalesGoals::class)->handle($this->lakeview, 2026, [6 => '150,000'], $this->owner);

    expect(goalsOf($this->lakeview, 2026))->toBe([1 => 100000, 2 => 100000, 3 => 100000, 4 => 100000, 5 => 100000, 6 => 150000, 7 => 100000, 8 => 100000, 9 => 100000, 10 => 100000, 11 => 100000, 12 => 100000]);

    // December changed: next year keeps its own.
    app(SetYearSalesGoals::class)->handle($this->lakeview, 2026, [12 => '40,000'], $this->owner);

    expect(LocationSalesTarget::for($this->lakeview->id, '2026-12'))->toBe(4000000)
        ->and(LocationSalesTarget::for($this->lakeview->id, '2027-01'))->toBe(11000000);

    // A year with no goal after it is not given one it did not have... it carries December's, as targets always have.
    $harbor = Location::factory()->create();
    app(SetYearSalesGoals::class)->handle($harbor, 2026, [12 => '40,000'], $this->owner);

    expect(LocationSalesTarget::for($harbor->id, '2026-11'))->toBeNull()
        ->and(LocationSalesTarget::for($harbor->id, '2027-01'))->toBe(4000000);
});

test('goals are set by whoever manages Locations, in dollars', function () {
    expect(fn () => app(SetYearSalesGoals::class)->handle($this->lakeview, 2026, [1 => '50,000'], $this->manager))->toThrow(AuthorizationException::class)
        ->and(fn () => app(SetYearSalesGoals::class)->handle($this->lakeview, 2026, [1 => 'lots'], $this->owner))->toThrow(ValidationException::class)
        ->and(LocationSalesTarget::query()->count())->toBe(0);
});

test('Settings > Locations sets a year\'s goals month by month, with one figure to start every month from', function () {
    Livewire::actingAs($this->owner)->test('pages::settings.locations')
        ->call('editSalesTarget', $this->lakeview->id)
        ->assertSet('goalYear', 2026)
        ->set('goalEach', '100,000')
        ->call('fillGoals')
        ->set('goalMonths.6', '150,000')
        ->assertSeeInOrder(['Quarter 1', '$300,000', 'Quarter 2', '$350,000'])
        ->assertSee('$1,250,000')
        ->call('saveSalesTarget')
        ->assertHasNoErrors()
        // May's goal, and the year's, on the Location's card.
        ->assertSee('$100,000')
        ->assertSee('$1,250,000 this year')
        // Next year opens on what carries into it, to be changed.
        ->call('editSalesTarget', $this->lakeview->id)
        ->call('shiftGoalYear', 1)
        ->assertSet('goalYear', 2027)
        ->assertSet('goalMonths.1', '100,000');

    expect(LocationSalesTarget::for($this->lakeview->id, '2026-06'))->toBe(15000000)
        ->and(LocationSalesTarget::for($this->lakeview->id, '2026-07'))->toBe(10000000);
});

test('the Executive Board shows the quarter and the year so far against their goals', function () {
    app(SetYearSalesGoals::class)->handle($this->lakeview, 2026, array_fill(1, 12, '10,000'), $this->owner);

    foreach (['2026-02-10 16:00:00' => 4000, '2026-04-10 16:00:00' => 6000, '2026-05-10 16:00:00' => 8450] as $day => $dollars) {
        $project = soldProject($this->lakeview, $this->sam);
        (new SaleEntry)->forceFill([
            'proposal_id' => $project->proposal_id, 'lead_id' => $project->lead_id, 'project_id' => $project->id, 'location_id' => $this->lakeview->id,
            'salesperson_id' => $this->sam->id, 'salesperson_name' => $this->sam->name, 'kind' => SaleEntry::SALE, 'cents' => $dollars * 100, 'is_lead_win' => true,
            'occurred_at' => $day,
        ])->save();
    }

    $column = collect(ExecutiveBoard::for(collect([$this->lakeview]), '2026-05')->columns())->sole();

    expect($column)->toMatchArray(['sold' => 845000, 'target' => 1000000, 'quarterSold' => 1445000, 'quarterGoal' => 3000000, 'yearSold' => 1845000, 'yearGoal' => 12000000]);

    $this->actingAs($this->owner)->get(route('company.performance'))->assertOk()
        ->assertSeeInOrder(['Sold this quarter', '$14,450', 'of $30,000', 'Sold this year', '$18,450', 'of $120,000']);
});
