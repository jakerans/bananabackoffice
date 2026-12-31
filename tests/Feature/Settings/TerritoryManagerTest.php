<?php

use App\Actions\Locations\UpdateServiceAreaPostalCodes;
use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\AuditEvent;
use App\Models\Location;
use App\Models\ProjectSize;
use App\Models\ServiceAreaPostalCode;
use App\Models\Territory;
use App\Models\User;
use App\Support\ServiceAreas\TerritoryCoverage;
use Database\Seeders\TerritorySeeder;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->nm = Location::factory()->create(['name' => 'Four Corners, NM']);
    $this->gm = User::factory()->withRoleAt(Role::LocationManager, $this->nm)->create();
    $this->seed(TerritorySeeder::class);
});

test('new mexico setup preserves the location and loads exactly four full service territories once', function () {
    $this->seed(TerritorySeeder::class);
    expect($this->nm->refresh()->name)->toBe('New Mexico')
        ->and($this->nm->servicePostalCodes()->count())->toBe(68)
        ->and($this->nm->territories()->where('is_active', true)->where('large_only', false)->count())->toBe(4);
    foreach (TerritorySeeder::ZIP_CODES as $name => $codes) {
        expect($this->nm->territories()->where('name', $name)->sole()->postalCodes()->pluck('postal_code')->all())->toBe($codes);
    }
    expect(fn () => app(UpdateServiceAreaPostalCodes::class)->handle($this->nm, []))->toThrow(ValidationException::class);
});

test('a GM can manage territory rosters, zip coverage and status with an audit trail', function () {
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $this->nm)->create();
    $pm = User::factory()->withRoleAt(Role::ProductionManager, $this->nm)->create();
    $this->actingAs($this->gm)->get(route('settings.territories'))->assertOk()->assertSee('Santa Fe');
    $page = Livewire::actingAs($this->gm)->test('pages::settings.territories')->assertSee('68 ZIP codes');
    foreach (['Santa Fe', 'Albuquerque'] as $name) {
        $area = Territory::where('name', $name)->sole();
        $page->call('edit', $area->id)->set('salespeople', [(string) $rep->id])->set('managers', [$pm->id])
            ->set('coverage', 'large')->call('save')->assertHasNoErrors();
        expect($area->refresh()->large_only)->toBeTrue()
            ->and($area->salespeople->modelKeys())->toBe([$rep->id])
            ->and($area->managers->modelKeys())->toBe([$pm->id]);
    }
    $page->call('edit')->set('name', 'Test area')->set('postalCodes', '01234-1234 01234, 01235')
        ->set('active', false)->call('save')->assertHasNoErrors()->assertSee('Inactive');
    expect(Territory::where('name', 'Test area')->sole()->postalCodes->count())->toBe(2)
        ->and(AuditEvent::where('action', AuditAction::TerritoryChanged)->where('actor_id', $this->gm->id)->count())->toBe(3);
});

test('a revoked grant cannot strand a territory with an uneditable roster', function () {
    $area = Territory::where('name', 'Santa Fe')->sole();
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $this->nm)->create();
    $area->salespeople()->attach($rep);
    $rep->forceFill(['is_active' => false])->save();
    Livewire::actingAs($this->gm)->test('pages::settings.territories')
        ->assertDontSee($rep->name)->call('edit', $area->id)->assertSee('Saving removes them')
        ->call('save')->assertHasNoErrors();
    expect($area->salespeople()->count())->toBe(0);
});

test('territories reject out of scope access, duplicate zip claims, ineligible staff and stale edits', function () {
    $other = Location::factory()->create();
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $other)->create();
    $agent = User::factory()->withRoleAt(Role::CallCenterAgent, $this->nm)->create();
    $this->actingAs($agent)->get(route('settings.territories'))->assertForbidden();
    Livewire::actingAs($this->gm)->test('pages::settings.territories')->set('locationId', $other->id)->assertForbidden();
    $area = Territory::where('name', 'Santa Fe')->sole();
    $page = Livewire::actingAs($this->gm)->test('pages::settings.territories')->call('edit', $area->id);
    $page->set('postalCodes', '87101')->call('save')->assertHasErrors('postalCodes')
        ->set('postalCodes', 'xyz')->call('save')->assertHasErrors('postalCodes')
        ->set('postalCodes', '87501')->set('salespeople', [$rep->id])->call('save')->assertHasErrors('salespeople');
    $area->increment('revision');
    $page->set('salespeople', [])->call('save')->assertHasErrors('name');
    expect($area->postalCodes()->count())->toBe(7);
});

test('the workspace checks every active location, including ZIP plus four and overlapping coverage', function () {
    $other = Location::factory()->create();
    $agent = User::factory()->withRoleAt(Role::CallCenterAgent, $other)->create();
    $lead = bookableLead($other, $agent);
    $page = Livewire::actingAs($agent)->test('pages::marketing.coverage-check', ['lead' => $lead])
        ->set('zip', '81301-1234')->assertSee('New Mexico · Durango · Full service')->assertSee('Review the lead')
        ->set('zip', '87401')->assertSee('Farmington')
        ->set('zip', '99999')->assertSee('No matching area');
    ServiceAreaPostalCode::factory()->for($other)->create(['postal_code' => '81301']);
    $page->set('zip', '81301')->assertSee('Multiple locations');
    Territory::where('name', 'Durango')->update(['is_active' => false]);
    expect(TerritoryCoverage::lookup('81303', null)->territory)->toBeNull()
        ->and($lead->refresh()->location_id)->toBe($other->id);
});

test('a Facebook practice lead collects an address and rechecks a restriction before booking', function () {
    $this->travelTo('2026-10-07 14:00:00');
    $page = Livewire::actingAs($this->gm)->test('pages::marketing.practice-workspace')
        ->call('act', 'start')->assertSee('Facebook')->assertSet('zip', '')->assertSet('street', '')
        ->call('act', 'call')->set('slot', '2026-10-08T09:00')->call('act', 'book')->assertHasErrors('workspace')
        ->set('street', '123 Example Street')->set('zip', '87501')->set('size', 'medium')
        ->assertSee('Santa Fe · Full service')->assertViewHas('canBook', true)->set('slot', '2026-10-08T09:00');
    Territory::where('name', 'Santa Fe')->update(['large_only' => true]);
    $page->call('act', 'book')->assertHasErrors('workspace')->assertSee('Large jobs only')
        ->set('size', 'large')->set('slot', '2026-10-08T09:00')->call('act', 'book')->assertHasNoErrors()
        ->assertSee('Practice estimate booked');
});

test('the first Facebook call shows both booking paths and requires eligible scope before a painter hold', function () {
    $this->travelTo('2026-10-07 14:00:00');
    $page = Livewire::actingAs($this->gm)->test('pages::marketing.practice-workspace')
        ->call('act', 'start')->assertSee('Book an estimate')->assertSee('Painter for a Day')
        ->set('service', 'painter')->assertSee('Choose Small')->assertSee('8 AM – 5 PM')
        ->set('street', '123 Example Street')->set('zip', '87501')->set('size', 'small')
        ->assertSet('service', 'painter')->call('act', 'call')->assertSee('Confirm the scope')
        ->set('slot', '2026-10-08')->call('act', 'holdDay')->assertHasErrors('workspace')
        ->set('scopeConfirmed', true)->assertViewHas('canBook', true)
        ->set('service', 'estimate')->assertSet('slot', '')->assertSee('Book practice estimate')
        ->set('service', 'painter')->set('slot', '2026-10-08')->call('act', 'holdDay')
        ->assertHasNoErrors()->assertSee('Simulate deposit');

    $page->call('act', 'deposit')->assertHasNoErrors()->assertSee('Painter for a Day booked');
    $this->assertDatabaseCount('appointments', 0);
});

test('painter day preview explains restrictions and cannot hold an ineligible job', function () {
    Territory::where('name', 'Santa Fe')->update(['large_only' => true]);
    Livewire::actingAs($this->gm)->test('pages::marketing.practice-workspace')
        ->call('act', 'start')->call('act', 'call')->set('street', '123 Example Street')->set('zip', '87501')
        ->set('size', 'small')->set('service', 'painter')->assertSee('This territory does not offer painter days')
        ->set('scopeConfirmed', true)->set('slot', now()->addWeekday()->toDateString())->call('act', 'holdDay')->assertHasErrors('workspace')
        ->call('act', 'endCall')->call('act', 'answered')->call('act', 'call')
        ->set('size', 'small')->set('service', 'painter')->assertSee('Cabinets need an estimate')
        ->set('scopeConfirmed', true)->set('slot', now()->addWeekday()->toDateString())->call('act', 'holdDay')->assertHasErrors('workspace');
});

test('restricting a territory during a painter hold prevents a simulated deposit but allows release', function () {
    $this->travelTo('2026-10-07 14:00:00');
    $page = Livewire::actingAs($this->gm)->test('pages::marketing.practice-workspace')->call('act', 'start');
    foreach ([1, 2] as $call) {
        $page->call('act', 'call')->call('act', 'endCall')->call('act', 'answered');
    }
    $page->set('zip', '87501')->set('service', 'painter')->set('slot', '2026-10-08')->call('act', 'holdDay')->assertHasNoErrors();
    Territory::where('name', 'Santa Fe')->update(['large_only' => true]);
    $page->set('zip', '87110')->call('act', 'deposit')->assertHasErrors('workspace')
        ->call('act', 'releaseDay')->assertHasNoErrors()->assertViewHas('painterEligible', false);
});

test('real booking uses the saved property, project size and assigned rep even if the preview is changed', function () {
    $this->travelTo('2026-10-07 14:00:00');
    $lead = bookableLead($this->nm, $this->gm, ['project_size_id' => projectSizeId(ProjectSize::MEDIUM), 'address_postal_code' => '87110']);
    $lead->property->forceFill(['address_postal_code' => '87501'])->save();
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $this->nm)->create();
    $other = User::factory()->withRoleAt(Role::SalesConsultant, $this->nm)->create();
    $area = Territory::where('name', 'Santa Fe')->sole();
    $area->salespeople()->attach($rep);
    $area->large_only = true;
    $area->save();
    expect(fn () => bookAppointment($lead, $rep, $this->gm))->toThrow(ValidationException::class);
    $lead->forceFill(['project_size_id' => projectSizeId(ProjectSize::LARGE)])->save();
    expect(fn () => bookAppointment($lead, $other, $this->gm))->toThrow(ValidationException::class);
    appointmentCard($this->gm, $lead->refresh())->call('openBook')->assertSet('salespersonId', $rep->id);
    bookAppointment($lead, $rep, $this->gm);
    expect($lead->appointments()->sole()->salesperson_id)->toBe($rep->id);
});
