<?php

use App\Enums\Role;
use App\Models\Location;
use App\Models\User;
use App\Support\Access\CurrentLocation;
use Dom\HTMLDocument;

dataset('primary section routes', [
    'company performance' => ['company.performance'],
    'marketing performance board' => ['marketing.performance'],
    'sales performance board' => ['sales.performance'],
    'production performance board' => ['production.performance'],
    'finance performance board' => ['finance.performance'],
    'color projects' => ['color_studio.projects'],
]);

test('guests are redirected to the login page from every primary section', function (string $route) {
    $this->get(route($route))->assertRedirect(route('login'));
})->with('primary section routes');

test('an owner can open every primary section', function (string $route) {
    Location::factory()->create();

    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create();

    $this->actingAs($owner)->get(route($route))->assertOk();
})->with('primary section routes');

test('a staff member with no grants is forbidden from every primary section', function (string $route) {
    Location::factory()->create();

    $user = User::factory()->create();

    $this->actingAs($user)->get(route($route))->assertForbidden();
})->with('primary section routes');

test('a call center agent is forbidden from primary sections outside marketing', function (string $route) {
    Location::factory()->create();

    $agent = User::factory()->withRoleEverywhere(Role::CallCenterAgent)->create();

    $this->actingAs($agent)->get(route($route))->assertForbidden();
})->with([
    'company performance' => ['company.performance'],
    'sales performance board' => ['sales.performance'],
    'production performance board' => ['production.performance'],
    'finance performance board' => ['finance.performance'],
    'color projects' => ['color_studio.projects'],
]);

test('leadership is forbidden from the finance performance board', function () {
    Location::factory()->create();

    $leader = User::factory()->withRoleEverywhere(Role::Leadership)->create();

    $this->actingAs($leader)->get(route('finance.performance'))->assertForbidden();
});

test('a section is forbidden in a location where the staff member lacks its permission', function () {
    $lakeview = Location::factory()->create(['name' => 'Lakeview']);
    $riverside = Location::factory()->create(['name' => 'Riverside']);

    $user = User::factory()
        ->withRoleAt(Role::SalesConsultant, $lakeview)
        ->withRoleAt(Role::ProductionManager, $riverside)
        ->create();

    $this->actingAs($user)
        ->withSession([CurrentLocation::SESSION_KEY => $lakeview->id])
        ->get(route('sales.performance'))
        ->assertOk();

    $this->withSession([CurrentLocation::SESSION_KEY => $riverside->id])
        ->get(route('sales.performance'))
        ->assertForbidden();
});

test('an unbuilt primary section says it is coming soon and shows its center and location', function () {
    Location::factory()->create(['name' => 'Lakeview']);

    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create();

    // Marketing's and Company's boards are built (slice 25); Color Studio's projects are not yet.
    $this->actingAs($owner)
        ->get(route('color_studio.projects'))
        ->assertOk()
        ->assertSee('Color Projects')
        ->assertSee('Coming soon')
        ->assertSee('Color Studio')
        ->assertSee('Lakeview');
});

test('the sidebar lists the sections of the current center in order', function () {
    Location::factory()->create();

    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create();

    $this->actingAs($owner)
        ->get(route('sales.performance'))
        ->assertOk()
        ->assertSeeInOrder([
            'aria-label="Sales Center"',
            'Performance',
            'Sales visits',
            'Leads',
            'Calendar',
            'Commissions',
            'Leaderboard',
            'Customers',
            'Reports',
        ], escape: false);
});

test('the sidebar has no overview item', function () {
    $location = Location::factory()->create();

    // A sales consultant cannot open Company Overview, so the word appears nowhere else on their page.
    $consultant = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();

    $this->actingAs($consultant)
        ->get(route('sales.performance'))
        ->assertOk()
        ->assertDontSee('Overview');
});

test('header controls keep their full accessible names with multiple locations and roles', function () {
    $selected = Location::factory()->create(['name' => 'Harbor Heights and North Riverside Residential Services']);
    $other = Location::factory()->create();
    $staff = User::factory()->withRoleAt(Role::SalesConsultant, $selected)
        ->withRoleAt(Role::CallCenterAgent, $other)->create(['name' => 'Jordan Sample']);

    $response = $this->actingAs($staff)
        ->withSession([CurrentLocation::SESSION_KEY => $selected->id])
        ->get(route('dashboard'));

    $document = HTMLDocument::createFromString($response->getContent(), LIBXML_NOERROR);
    $header = $document->querySelector('header');
    expect($header->querySelector('[data-test="location-switcher"]')->getAttribute('aria-label'))->toBe('Switch location, currently '.$selected->name);
    expect($header->querySelector('[data-test="user-menu-button"]')->getAttribute('aria-label'))->toBe('Account menu for Jordan Sample');
    expect($header->querySelector('[data-test="notification-bell-button"]')->getAttribute('aria-label'))->toBe('Notices');
    expect(trim($header->querySelector('[aria-controls="mobile-navigation"]')->textContent))->toBe('Menu');
    expect($document->querySelector('a[href="#main-content"]'))->not->toBeNull();
    expect($document->querySelector('main#main-content[tabindex="-1"]'))->not->toBeNull();
});

test('the desktop sidebar and the mobile menu link directly to centers and identify the current page', function () {
    Location::factory()->create();

    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create();

    $response = $this->actingAs($owner)
        ->get(route('sales.performance'))
        ->assertOk();

    $document = HTMLDocument::createFromString($response->getContent(), LIBXML_NOERROR);
    expect($document->querySelector('button[aria-controls="mobile-navigation"]'))->not->toBeNull();
    foreach (['aside nav', 'dialog#mobile-navigation nav'] as $selector) {
        $menu = $document->querySelector($selector);
        expect($menu)->not->toBeNull()
            ->and($menu->querySelector('a[href="'.route('dashboard').'"]'))->not->toBeNull()
            ->and($menu->querySelectorAll('a[href="'.route('sales.workspace').'"]')->count())->toBe(1)
            ->and(trim($menu->querySelector('a[href="'.route('sales.workspace').'"]')->textContent))->toBe('Sales visits')
            ->and($menu->querySelector('a[href="'.route('leads').'"]'))->not->toBeNull()
            ->and($menu->querySelector('a[aria-current="location"]')->getAttribute('href'))->toBe(route('sales.home'))
            ->and($menu->querySelector('a[aria-current="page"]')->getAttribute('href'))->toBe(route('sales.performance'));
    }
});

test('the sidebar offers reachable sections and omits unbuilt destinations', function () {
    Location::factory()->create();

    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create();

    $this->actingAs($owner)
        ->get(route('production.performance'))
        ->assertOk()
        ->assertDontSee('Reports')
        ->assertDontSee('/production/reports');

    // Built in slice 34 (step 34a): the Workspace's Today, and Commissions at "My pay"; Sales Reports in step 32a.
    $this->actingAs($owner)
        ->get(route('sales.performance'))
        ->assertOk()
        ->assertSee('/sales/workspace')
        ->assertSee(route('pay'), escape: false)
        ->assertSee(route('sales.reports'), escape: false);
});

test('the sidebar does not offer centers the staff member cannot open', function () {
    Location::factory()->create();

    $agent = User::factory()->withRoleEverywhere(Role::CallCenterAgent)->create();

    $this->actingAs($agent)
        ->get(route('marketing.performance'))
        ->assertOk()
        ->assertDontSee('Finance Center')
        ->assertDontSee('Sales Center')
        ->assertDontSee('Settings')
        ->assertDontSee('Color Studio')
        ->assertDontSee('External');
});

test('the sidebar separates color studio as an external surface', function () {
    Location::factory()->create();

    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create();

    $this->actingAs($owner)
        ->get(route('company.performance'))
        ->assertOk()
        ->assertSeeInOrder([
            'Company',
            'Marketing Center',
            'Sales Center',
            'Production Center',
            'Finance Center',
            'External',
            'Color Studio',
        ]);
});

test('color studio keeps its existing navigation as an external destination', function () {
    $consultant = User::factory()->withRoleAt(Role::SalesConsultant, Location::factory()->create())->create();

    $this->actingAs($consultant)
        ->get(route('color_studio.projects'))
        ->assertOk()
        ->assertSee('aria-label="Main navigation"', escape: false)
        ->assertSee('Color Studio')
        ->assertSee('aria-label="Color Studio"', escape: false)
        ->assertSee('Color Projects')
        ->assertSee('External');
});
