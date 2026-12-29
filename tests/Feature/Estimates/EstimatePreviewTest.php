<?php

use App\Actions\Estimates\SaveEstimateArea;
use App\Actions\Estimates\SaveEstimateLineItem;
use App\Actions\Estimates\SaveEstimateSurface;
use App\Enums\RateCalculation;
use App\Enums\RateMeasure;
use App\Enums\Role;
use App\Models\Agreement;
use App\Models\AgreementWording;
use App\Models\AuditEvent;
use App\Models\Location;
use App\Models\ProductionRate;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-10-07 14:00:00');
    $location = Location::factory()->create();
    $manager = User::factory()->withRoleAt(Role::LocationManager, $location)->create();
    $this->rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $lead = bookableLead($location);
    $this->visit = bookAppointment($lead, $this->rep, $manager)->appointment;
    $this->lead = $lead->fresh();
    $this->estimate = estimateFor($this->lead, $this->rep, ['Bedroom' => '1009']);
    $this->option = $this->estimate->options->sole();
    $this->doors = app(SaveEstimateLineItem::class)->handle($this->estimate, $this->option, null, [
        'name' => 'Paint doors', 'pricing' => 'price', 'price' => '290', 'scope_status' => 'optional',
    ], $this->rep);
    AgreementWording::factory()->create();
    $this->travelTo('2026-10-08 19:30:00');
    $this->params = ['lead' => $this->lead, 'estimate' => $this->estimate];
});

test('a preview adds and removes doors without changing the estimate until saved', function () {
    $events = AuditEvent::count();
    $preview = Livewire::actingAs($this->rep)->test('pages::leads.estimate-present', $this->params)
        ->assertSeeInOrder(['$1,009', 'Accept Estimate', 'Terms', 'Bedroom', 'The work', 'Subtotal', '$1,009', 'Options', 'Paint doors', '$290', 'Add option'])
        ->assertDontSee('Options Added')
        ->call('chooseExtra', $this->doors->scopeKey(), true)
        ->assertHasNoErrors()
        ->assertSeeInOrder(['$1,299', 'Options Added', 'Paint doors', '$290', 'Remove', 'Subtotal', '$1,009', 'Options Added', '$290', '$1,299'])
        ->assertSee('Save selection')
        ->call('chooseExtra', $this->doors->scopeKey(), false)
        ->assertDontSee('$1,299')->assertDontSee('Save selection')
        ->call('chooseExtra', $this->doors->scopeKey(), true);

    expect($this->option->fresh()->total_cents)->toBe(100900)
        ->and($this->doors->fresh()->scope_status)->toBe('optional')
        ->and(AuditEvent::count())->toBe($events);

    $preview->call('saveSelection')->assertHasNoErrors()->assertDontSee('Save selection');
    expect($this->option->fresh()->total_cents)->toBe(129900)
        ->and($this->doors->fresh()->scope_status)->toBe('added');
    Livewire::actingAs($this->rep)->test('pages::leads.estimate-present', $this->params)
        ->assertSee('Options Added')->assertSee('$1,299');
});

test('the deposit and remaining balance track trial options before acceptance', function () {
    $this->estimate->forceFill(['deposit_percent' => 25])->save();

    Livewire::actingAs($this->rep)->test('pages::leads.estimate-present', $this->params)
        ->assertSeeInOrder(['Deposit due on acceptance', '$252.25', 'Balance after the deposit', '$756.75'])
        ->call('chooseExtra', $this->doors->scopeKey(), true)
        ->assertSeeInOrder(['Deposit due on acceptance', '$324.75', 'Balance after the deposit', '$974.25'])
        ->assertDontSee('$252.25');
});

test('optional surfaces and whole areas are priced once and only accepted customer-facing work reaches signing', function () {
    $area = fn (string $name, string $status) => app(SaveEstimateArea::class)->handle($this->estimate, $this->option, null, [
        'name' => $name, 'shape' => 'room', 'width' => '10', 'length' => '10', 'height' => '8', 'scope_status' => $status,
    ], $this->rep);
    $room = $area('Hall', 'included');
    $porch = $area('Porch', 'optional');
    $porch->forceFill(['description' => 'Protect the railing & steps.'])->save();
    $room->forceFill(['description' => 'Hall instructions'])->save();
    $rate = ProductionRate::factory()->create([
        'price_book_id' => $this->estimate->price_book_id, 'name' => 'Internal production rate', 'customer_label' => 'Paint trim',
        'measure' => RateMeasure::Count, 'calculation' => RateCalculation::HoursPerUnit,
        'value_1' => '1', 'uses_coats' => false, 'default_coats' => 1,
    ]);
    $extra = app(SaveEstimateSurface::class)->handle($this->estimate, $room, null, [
        'production_rate_id' => $rate->id, 'quantity' => '2', 'scope_status' => 'optional',
    ], $this->rep);
    app(SaveEstimateSurface::class)->handle($this->estimate, $porch, null, [
        'production_rate_id' => $rate->id, 'quantity' => '3',
    ], $this->rep);
    $this->doors->forceFill(['scope_status' => 'archived'])->save();

    Livewire::actingAs($this->rep)->test('pages::leads.estimate-present', $this->params)
        ->assertSeeInOrder(['$1,009', 'Options', 'Hall', 'Paint trim', '$100', 'Porch', '$150'])
        ->assertSee('Protect the railing & steps.')->assertSee('Hall instructions')
        ->assertDontSee('Paint doors')->assertDontSee('Internal production rate')
        ->call('chooseExtra', $extra->scopeKey(), true)
        ->call('chooseExtra', $porch->scopeKey(), true)
        ->assertSeeInOrder(['$1,259', 'Options Added', 'Hall', 'Porch', 'Subtotal', '$1,009', 'Options Added', '$250'])
        ->call('chooseExtra', $porch->scopeKey(), false)
        ->call('saveSelection', true)->assertHasNoErrors();

    Livewire::actingAs($this->rep)->test('pages::leads.estimate-sign', $this->params + ['option' => $this->option->fresh()])
        ->assertSee('Hall: Paint trim — Hall instructions')->assertSee('$1,109')
        ->assertDontSee('Porch')->assertDontSee('Paint doors')->assertDontSee('Internal production rate')
        ->set('signerName', 'Pat Customer')->set('agreed', true)
        ->call('sign', [array_fill(0, 12, [0.5, 0.5])])->assertHasNoErrors();
    $agreement = Agreement::sole();
    expect($agreement->total_cents)->toBe(110900)
        ->and($agreement->details['area_work'])->toBe(['Hall: Paint trim — Hall instructions']);
});

test('accepting from a filtered estimate list keeps the visit and list on the way back from signing', function () {
    $context = ['appointment' => $this->visit->id, 'from' => 'estimates', 'status' => 'draft', 'page' => 2];
    $query = [...$context, 'search' => 'Private search'];
    $sign = route('leads.estimate.sign', [$this->lead, $this->estimate, $this->option, ...$context]);
    $preview = route('leads.estimate.present', [$this->lead, $this->estimate, ...$context]);

    Livewire::actingAs($this->rep)->withQueryParams($query)->test('pages::leads.estimate-present', $this->params)
        ->call('saveSelection', true)->assertRedirect($sign);
    $this->get(route('leads.estimate.sign', [$this->lead, $this->estimate, $this->option, ...$query]))
        ->assertOk()->assertSeeHtml('href="'.e($preview).'"');
    $this->get($preview)->assertOk()->assertSee(route('leads.estimate', [$this->lead, $this->estimate, ...$context]));
});

test('starting acceptance saves the reviewed scope and signing refuses a subsequent edit', function () {
    Livewire::actingAs($this->rep)->test('pages::leads.estimate-present', $this->params)
        ->call('chooseExtra', $this->doors->scopeKey(), true)
        ->call('saveSelection', true)->assertHasNoErrors()
        ->assertRedirect(route('leads.estimate.sign', [$this->lead, $this->estimate, $this->option, 'appointment' => $this->visit->id]));

    $signing = Livewire::actingAs($this->rep)->test('pages::leads.estimate-sign', $this->params + ['option' => $this->option->fresh()])
        ->assertSee('Paint doors')->assertSee('$1,299');

    $this->doors->forceFill(['name' => 'Paint trim'])->save();
    $signing->set('signerName', 'Pat Customer')->set('agreed', true)
        ->call('sign', [array_fill(0, 12, [0.5, 0.5])])->assertHasErrors(['signature'])
        ->assertSee('The work or price changed.');
    expect(Agreement::count())->toBe(0);
});

test('an invalid or stale choice cannot be saved or taken to signing', function () {
    $preview = Livewire::actingAs($this->rep)->test('pages::leads.estimate-present', $this->params)
        ->call('chooseExtra', 'item:999999', true)->assertHasErrors(['selection'])
        ->call('chooseExtra', $this->doors->scopeKey(), true)->assertHasNoErrors();

    $this->doors->forceFill(['name' => 'Changed work'])->save();
    $preview->call('saveSelection', true)->assertHasErrors(['selection'])->assertNoRedirect();
    expect($this->doors->fresh()->scope_status)->toBe('optional');
});

test('another rep cannot change a selection in preview', function () {
    $other = User::factory()->withRoleAt(Role::SalesConsultant, $this->lead->location)->create();
    Livewire::actingAs($other)->test('pages::leads.estimate-present', $this->params)
        ->assertDontSee('Add option')->assertDontSee('Accept Estimate')
        ->call('chooseExtra', $this->doors->scopeKey(), true)->assertForbidden();
});
