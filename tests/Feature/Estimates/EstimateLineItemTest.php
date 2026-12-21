<?php

use App\Enums\Role;
use App\Models\EstimateTemplate;
use App\Models\Location;
use App\Models\User;
use App\Support\Agreements\AgreementDetails;
use App\Support\Projects\HandoffDraft;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-10-07 14:00:00');
    $location = Location::factory()->create();
    $manager = User::factory()->withRoleAt(Role::LocationManager, $location)->create();
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $lead = bookableLead($location);
    bookAppointment($lead, $rep, $manager);
    $lead->refresh();
    $estimate = estimateFor($lead, $rep, ['Bedroom' => '1009']);
    $this->estimate = $estimate;
    $this->page = Livewire::actingAs($rep)->test('pages::leads.estimate', compact('lead', 'estimate'));
});

test('a hidden line stays priced and signed but its work and hours stay off the work order', function () {
    $this->page->call('newLineItem')
        ->set('lineItemForm.name', 'Consultation')
        ->set('lineItemForm.hours', '1.25')
        ->set('lineItemForm.hidden_on_work_order', true)
        ->call('saveLineItem')->assertHasNoErrors()
        ->assertSee('Consultation')->assertSee('$1,072')
        ->set('tab', 'work-order')->assertDontSee('Consultation');

    $option = $this->estimate->options()->sole();
    $item = $option->lineItems()->where('name', 'Consultation')->sole();
    $signed = app(AgreementDetails::class)->for($this->estimate->lead, $this->estimate, $option, null);
    expect($this->page->get('draftWorkOrder')->hours)->toBe(0.0)
        ->and($signed['total_cents'])->toBe(107200)
        ->and(HandoffDraft::signedScope($signed))->toContain('Consultation')
        ->and(HandoffDraft::signedScope($signed, workOrder: true))->not->toContain('Consultation');

    $this->page->set('tab', 'estimate')->call('editLineItem', $item->id)
        ->assertSet('lineItemForm.hidden_on_work_order', true)
        ->set('lineItemForm.hidden_on_work_order', false)
        ->call('saveLineItem')->assertHasNoErrors()
        ->set('tab', 'work-order')->assertSee('Consultation');
    expect($this->page->get('draftWorkOrder')->hours)->toBe(1.25)
        ->and($option->refresh()->total_cents)->toBe(107200);
});

test('switching calculation method ignores inactive inputs and keeps manager-only hourly rates protected', function () {
    $this->page->call('newLineItem')
        ->set('lineItemForm.name', 'Doors')
        ->set('lineItemForm.hours', '2')
        ->set('lineItemForm.hourly_rate', '5')
        ->call('saveLineItem')->assertHasErrors('lineItemForm.hourly_rate')
        ->assertSee('Only a manager changes the hourly rate.');
    expect($this->estimate->options()->sole()->total_cents)->toBe(100900);

    $this->page->set('lineItemForm.hours', 'invalid')
        ->set('lineItemForm.pricing', 'quantity')
        ->set('lineItemForm.quantity', '2')
        ->set('lineItemForm.price_each', '31.01')
        ->set('lineItemForm.hours_each', '.75')
        ->call('saveLineItem')->assertHasNoErrors();
    expect($this->estimate->options()->sole()->total_cents)->toBe(107200)
        ->and($this->page->get('draftWorkOrder')->hours)->toBe(2.0);
});

test('a template keeps a hidden fixed charge off the work order when reapplied', function () {
    $this->page->call('newLineItem')
        ->set('lineItemForm.name', 'Trip charge')
        ->set('lineItemForm.pricing', 'price')
        ->set('lineItemForm.price', '15')
        ->set('lineItemForm.hidden_on_work_order', true)
        ->call('saveLineItem')->assertHasNoErrors()
        ->call('openSaveEstimateTemplate')->set('templateName', 'Bedroom package')
        ->call('saveEstimateTemplate')->assertHasNoErrors();

    $this->page->call('reviewEstimateTemplate', EstimateTemplate::sole()->selection())
        ->call('applyEstimateTemplate')->assertHasNoErrors()
        ->assertSee('Trip charge')->assertSee('$1,024')
        ->set('tab', 'work-order')->assertSee('The work')->assertDontSee('Trip charge');
});
