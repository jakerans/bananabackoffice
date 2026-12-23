<?php

use App\Enums\Role;
use App\Models\Location;
use App\Models\User;
use Dom\HTMLDocument;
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
    $this->params = ['lead' => $this->lead, 'estimate' => $this->estimate];
});

test('a rep can build a separate optional line and carry only selected work into the crew draft', function () {
    $page = Livewire::actingAs($this->rep)->test('pages::leads.estimate', $this->params)
        ->assertSeeInOrder(['Work Order', 'Archived', 'Notes', 'Area View', 'Substrate View', 'Add Area or Line Item', 'Add Option'])
        ->call('chooseItem', true)
        ->call('newLineItem', true)
        ->set('lineItemForm.name', 'Paint doors')
        ->set('lineItemForm.pricing', 'price')
        ->set('lineItemForm.price', '290')
        ->call('saveLineItem')->assertHasNoErrors()
        ->assertSee('Paint doors')
        ->set('tab', 'work-order')
        ->assertSee('Total hours');
    $document = HTMLDocument::createFromString($page->html(), LIBXML_NOERROR);
    expect($document->querySelector('[data-test="estimate-work-order"]')->textContent)->not->toContain('Paint doors');
    expect($document->querySelector('[data-test="work-order-options"]')->textContent)->toContain('Paint doors', '$290.00');
    $doors = $this->option->lineItems()->where('name', 'Paint doors')->sole();
    expect($doors->scope_status)->toBe('optional')
        ->and($this->option->refresh()->total_cents)->toBe(100900);

    $page->set('tab', 'estimate')->call('moveWork', 'added', $doors->scopeKey())
        ->assertHasNoErrors()->assertSee('Options Added')->assertSee('$1,299')
        ->set('tab', 'work-order')->assertSee('Paint doors');
    $document = HTMLDocument::createFromString($page->html(), LIBXML_NOERROR);
    expect($document->querySelector('[data-test="estimate-work-order"]')->textContent)->toContain('Paint doors');
    expect($document->querySelector('[data-test="work-order-options"]')->textContent)->not->toContain('Paint doors');

    $page->set('tab', 'notes')->assertSee('Add Note')
        ->set('tab', 'estimate')->call('moveWork', 'archived', $doors->scopeKey())
        ->assertSee('Archived (1)')->assertDontSee('Paint doors')->set('tab', 'archived')->assertSee('Paint doors')
        ->set('bySubstrate', true)->assertSee('Archived (1)')
        ->call('moveWork', 'included', $doors->scopeKey())->assertDontSee('Paint doors')->assertDontSee('Archived (1)');
    expect($this->estimate->options()->sole()->total_cents)->toBe(129900);
});

test('the item chooser can start optional areas and continue to their included substrates', function () {
    Livewire::actingAs($this->rep)->test('pages::leads.estimate', $this->params)
        ->call('newArea', true)->set('areaForm.name', 'Porch')
        ->set('areaForm.shape', 'room')->set('areaForm.length', '12')->set('areaForm.width', '9')
        ->set('areaForm.height', '8')->call('saveAreaAndContinue')->assertHasNoErrors()
        ->assertSet('addingOption', false)
        ->assertSet('surfaceForm.area_id', $this->option->areas()->sole()->id)
        ->set('bySubstrate', true)->assertSee('Porch');
    expect($this->option->areas()->sole()->scope_status)->toBe('optional');
});

test('bulk moves reject a foreign item atomically and detect an intervening edit', function () {
    $page = Livewire::actingAs($this->rep)->test('pages::leads.estimate', $this->params);
    $item = $this->option->lineItems()->sole();
    $page->set('selectedWork', [$item->scopeKey(), 'item:9999999'])
        ->call('moveWork', 'optional')->assertForbidden();
    expect($item->refresh()->scope_status)->toBe('included');

    $page = Livewire::actingAs($this->rep)->test('pages::leads.estimate', $this->params);
    $item->forceFill(['name' => 'Revised scope'])->save();
    $page->call('moveWork', 'optional', $item->scopeKey())->assertHasErrors('selection');
    expect($item->refresh()->scope_status)->toBe('included');
});
