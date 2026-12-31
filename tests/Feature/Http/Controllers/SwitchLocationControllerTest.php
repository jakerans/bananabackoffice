<?php

use App\Enums\Role;
use App\Models\Lead;
use App\Models\Location;
use App\Models\User;
use App\Support\Access\CurrentLocation;
use App\Support\Navigation\Shell;
use Livewire\Livewire;

test('switching from the territory editor stays with territories and drops the old location', function () {
    $old = Location::factory()->create();
    $target = Location::factory()->create();
    $manager = User::factory()->withRoleAt(Role::LocationManager, $old)->withRoleAt(Role::LocationManager, $target)->create();
    $this->actingAs($manager)->withSession([CurrentLocation::SESSION_KEY => $old->id])
        ->from(route('settings.territories', ['location' => $old->id]))
        ->post(route('location.switch'), ['location' => (string) $target->id])
        ->assertRedirect(route('settings.territories'))
        ->assertSessionHas(CurrentLocation::SESSION_KEY, $target->id);
    Livewire::test('pages::settings.territories')->assertSet('locationId', $target->id);
});

test('leaving the location a GM manages does not grant the other location territory access', function () {
    $old = Location::factory()->create();
    $target = Location::factory()->create();
    $manager = User::factory()->withRoleAt(Role::LocationManager, $old)->withRoleAt(Role::CallCenterAgent, $target)->create();
    $this->actingAs($manager)->withSession([CurrentLocation::SESSION_KEY => $old->id])
        ->from(route('settings.territories'))
        ->post(route('location.switch'), ['location' => (string) $target->id])
        ->assertRedirect(route('dashboard'));
    $this->get(route('settings.territories'))->assertForbidden();
});

test('guests are redirected to the login page', function () {
    $location = Location::factory()->create();

    $this->post(route('location.switch'), ['location' => (string) $location->id])
        ->assertRedirect(route('login'));
});

test('a staff member can switch to a location they are authorized for', function () {
    $lakeview = Location::factory()->create(['name' => 'Lakeview']);
    $riverside = Location::factory()->create(['name' => 'Riverside']);

    $user = User::factory()
        ->withRoleAt(Role::SalesConsultant, $lakeview)
        ->withRoleAt(Role::SalesConsultant, $riverside)
        ->create();

    $this->actingAs($user)
        ->post(route('location.switch'), ['location' => (string) $riverside->id])
        ->assertRedirect(route('dashboard'))
        ->assertSessionHas(CurrentLocation::SESSION_KEY, $riverside->id);
});

test('switching to a location the staff member is not authorized for is forbidden', function () {
    $lakeview = Location::factory()->create(['name' => 'Lakeview']);
    $riverside = Location::factory()->create(['name' => 'Riverside']);

    $user = User::factory()->withRoleAt(Role::SalesConsultant, $lakeview)->create();

    $this->actingAs($user)
        ->withSession([CurrentLocation::SESSION_KEY => $lakeview->id])
        ->post(route('location.switch'), ['location' => (string) $riverside->id])
        ->assertForbidden()
        ->assertSessionHas(CurrentLocation::SESSION_KEY, $lakeview->id);
});

test('switching to a deactivated location is forbidden', function () {
    Location::factory()->create();
    $closed = Location::factory()->inactive()->create();

    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create();

    $this->actingAs($owner)
        ->post(route('location.switch'), ['location' => (string) $closed->id])
        ->assertForbidden();
});

test('switching to a location that does not exist is forbidden', function () {
    Location::factory()->create();

    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create();

    $this->actingAs($owner)
        ->post(route('location.switch'), ['location' => '999999'])
        ->assertForbidden();
});

test('switching to all locations without a company-wide grant is forbidden', function () {
    $lakeview = Location::factory()->create();

    $user = User::factory()->withRoleAt(Role::LocationManager, $lakeview)->create();

    $this->actingAs($user)
        ->withSession([CurrentLocation::SESSION_KEY => $lakeview->id])
        ->post(route('location.switch'), ['location' => CurrentLocation::ALL_LOCATIONS])
        ->assertForbidden()
        ->assertSessionHas(CurrentLocation::SESSION_KEY, $lakeview->id);
});

test('a staff member with a company-wide grant can switch to all locations', function () {
    Location::factory()->create();

    $user = User::factory()->withRoleEverywhere(Role::CallCenterAgent)->create();

    $this->actingAs($user)
        ->post(route('location.switch'), ['location' => CurrentLocation::ALL_LOCATIONS])
        ->assertRedirect(route('dashboard'))
        ->assertSessionHas(CurrentLocation::SESSION_KEY, CurrentLocation::ALL_LOCATIONS);
});

test('switching location keeps the staff member in a center they can still open', function () {
    $lakeview = Location::factory()->create(['name' => 'Lakeview']);
    $riverside = Location::factory()->create(['name' => 'Riverside']);

    $user = User::factory()
        ->withRoleAt(Role::SalesConsultant, $lakeview)
        ->withRoleAt(Role::SalesConsultant, $riverside)
        ->create();

    $this->actingAs($user)
        ->from(route('sales.home'))
        ->post(route('location.switch'), ['location' => (string) $riverside->id])
        ->assertRedirect(route('sales.home'));
});

test('switching location preserves an authorized destination around a shared route', function (
    string $previousRoute,
    string $rememberedDestination,
    string $expectedRoute,
) {
    $lakeview = Location::factory()->create(['name' => 'Lakeview']);
    $riverside = Location::factory()->create(['name' => 'Riverside']);

    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create();

    $this->actingAs($owner)
        ->withSession([
            CurrentLocation::SESSION_KEY => $lakeview->id,
            Shell::LAST_CENTER_KEY => $rememberedDestination,
        ])
        ->from(route($previousRoute))
        ->post(route('location.switch'), ['location' => (string) $riverside->id])
        ->assertRedirect(route($expectedRoute))
        ->assertSessionHas(CurrentLocation::SESSION_KEY, $riverside->id)
        ->assertSessionHas(Shell::LAST_CENTER_KEY, $rememberedDestination);
})->with([
    'Marketing Leads' => ['leads', 'marketing', 'leads'],
    'Sales Leads' => ['leads', 'sales', 'leads'],
    'Marketing Customers' => ['customers', 'marketing', 'customers'],
    'Sales Customers' => ['customers', 'sales', 'customers'],
    'Production Customers' => ['customers', 'production', 'customers'],
    'Finance Customers' => ['customers', 'finance', 'customers'],
    'Company Users and Access' => ['settings.users', 'company', 'settings.users'],
    'Finance People and Access' => ['settings.users', 'finance', 'settings.users'],
]);

test('switching between one location and all locations preserves the shared route and destination', function (bool $startsAtAll) {
    $fourCorners = Location::factory()->create(['name' => 'Four Corners']);
    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create();

    $startingLocation = $startsAtAll ? CurrentLocation::ALL_LOCATIONS : $fourCorners->id;
    $targetLocation = $startsAtAll ? (string) $fourCorners->id : CurrentLocation::ALL_LOCATIONS;

    $this->actingAs($owner)
        ->withSession([
            CurrentLocation::SESSION_KEY => $startingLocation,
            Shell::LAST_CENTER_KEY => 'marketing',
        ])
        ->from(route('leads'))
        ->post(route('location.switch'), ['location' => $targetLocation])
        ->assertRedirect(route('leads'))
        ->assertSessionHas(CurrentLocation::SESSION_KEY, $targetLocation === CurrentLocation::ALL_LOCATIONS
            ? CurrentLocation::ALL_LOCATIONS
            : $fourCorners->id)
        ->assertSessionHas(Shell::LAST_CENTER_KEY, 'marketing');
})->with([
    'location to all locations' => [false],
    'all locations to location' => [true],
]);

test('switching location preserves internal route parameters and query without allowing query overrides', function () {
    $lakeview = Location::factory()->create(['name' => 'Lakeview']);
    $riverside = Location::factory()->create(['name' => 'Riverside']);
    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create();
    $lead = Lead::factory()->at($lakeview)->create();

    $previousUrl = route('leads.show', $lead).'?view=timeline&lead=999999';
    $expectedUrl = route('leads.show', ['lead' => $lead, 'view' => 'timeline']);

    $this->actingAs($owner)
        ->withSession([
            CurrentLocation::SESSION_KEY => $lakeview->id,
            Shell::LAST_CENTER_KEY => 'marketing',
        ])
        ->from($previousUrl)
        ->post(route('location.switch'), ['location' => (string) $riverside->id])
        ->assertRedirect($expectedUrl)
        ->assertSessionHas(Shell::LAST_CENTER_KEY, 'marketing');
});

test('switching location maps the legacy settings context to company', function () {
    $lakeview = Location::factory()->create(['name' => 'Lakeview']);
    $riverside = Location::factory()->create(['name' => 'Riverside']);

    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create();

    $this->actingAs($owner)
        ->withSession([
            CurrentLocation::SESSION_KEY => $lakeview->id,
            Shell::LAST_CENTER_KEY => 'settings',
        ])
        ->from(route('settings.users'))
        ->post(route('location.switch'), ['location' => (string) $riverside->id])
        ->assertRedirect(route('settings.users'))
        ->assertSessionHas(Shell::LAST_CENTER_KEY, 'company');
});

test('switching location never preserves an unauthorized remembered destination', function () {
    $lakeview = Location::factory()->create(['name' => 'Lakeview']);
    $riverside = Location::factory()->create(['name' => 'Riverside']);

    $user = User::factory()
        ->withRoleAt(Role::SalesConsultant, $lakeview)
        ->withRoleAt(Role::CallCenterAgent, $riverside)
        ->create();

    $this->actingAs($user)
        ->withSession([
            CurrentLocation::SESSION_KEY => $lakeview->id,
            Shell::LAST_CENTER_KEY => 'sales',
        ])
        ->from(route('leads'))
        ->post(route('location.switch'), ['location' => (string) $riverside->id])
        ->assertRedirect(route('leads'))
        ->assertSessionHas(Shell::LAST_CENTER_KEY, 'marketing');
});

test('switching location returns home when the center is not available in the new location', function () {
    $lakeview = Location::factory()->create(['name' => 'Lakeview']);
    $riverside = Location::factory()->create(['name' => 'Riverside']);

    $user = User::factory()
        ->withRoleAt(Role::SalesConsultant, $lakeview)
        ->withRoleAt(Role::ProductionManager, $riverside)
        ->create();

    $this->actingAs($user)
        ->from(route('sales.home'))
        ->post(route('location.switch'), ['location' => (string) $riverside->id])
        ->assertRedirect(route('dashboard'));
});

test('switching location never redirects to an address outside the application', function () {
    $location = Location::factory()->create();

    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create();

    $this->actingAs($owner)
        ->from('https://example.com/phishing')
        ->post(route('location.switch'), ['location' => (string) $location->id])
        ->assertRedirect(route('dashboard'));
});

test('a location value that is not a location or all is rejected', function (mixed $value) {
    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create();

    $this->actingAs($owner)
        ->post(route('location.switch'), ['location' => $value])
        ->assertSessionHasErrors('location')
        ->assertSessionMissing(CurrentLocation::SESSION_KEY);
})->with([
    'missing' => [null],
    'wildcard' => ['*'],
    'zero' => ['0'],
    'negative' => ['-1'],
    'sql fragment' => ['1 OR 1=1'],
    'array' => [['all']],
]);
