<?php

use App\Actions\Estimates\ChangeEstimateDeposit;
use App\Enums\Role;
use App\Models\Discount;
use App\Models\Location;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-10-07 14:00:00');
    $location = Location::factory()->create();
    $this->manager = User::factory()->withRoleAt(Role::LocationManager, $location)->create();
    $this->rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $lead = bookableLead($location);
    bookAppointment($lead, $this->rep, $this->manager);
    $lead->refresh();
    $this->estimate = $estimate = estimateFor($lead, $this->rep, ['Bedroom' => '1009']);
    $this->params = compact('lead', 'estimate');
});

test('calculations save rate and discount together and show sales per hour', function () {
    $discount = Discount::factory()->create(['price_book_id' => $this->estimate->price_book_id, 'value' => '10']);
    $page = Livewire::actingAs($this->manager)->test('pages::leads.estimate', $this->params)
        ->call('newLineItem')->set('lineItemForm.name', 'Doors')->set('lineItemForm.hours', '2')
        ->call('saveLineItem')->assertHasNoErrors()
        ->call('openCalculations')->set('hourlyRate', '75')->set('discountIds', ['999999'])
        ->call('saveCalculations')->assertHasErrors('discountIds');

    expect($this->estimate->refresh()->hourly_rate_cents)->toBe(5000);

    $page->set('discountIds', [(string) $discount->id])->call('saveCalculations')->assertHasNoErrors()
        ->assertDispatched('estimate-calculations-saved')->assertSee('$521.50/hr');

    expect($this->estimate->refresh()->hourly_rate_cents)->toBe(7500)
        ->and($this->estimate->options()->sole()->total_cents)->toBe(104300);
});

test('reopening clears unsaved edits and a salesperson cannot submit an hourly rate', function () {
    Livewire::actingAs($this->rep)->test('pages::leads.estimate', $this->params)
        ->call('openCalculations')->set('hourlyRate', '75')
        ->call('openCalculations')->assertSet('hourlyRate', '50')
        ->set('hourlyRate', '75')->call('saveCalculations')->assertForbidden();

    expect($this->estimate->refresh()->hourly_rate_cents)->toBe(5000);
});

test('confirming terms validates and saves the deposit on the estimate', function () {
    Livewire::actingAs($this->rep)->test('pages::leads.estimate', $this->params)
        ->call('openEstimateSettings')->set('depositKind', ChangeEstimateDeposit::PERCENT)
        ->set('depositValue', '110')->call('confirmEstimateSettings')->assertHasErrors('depositValue')
        ->set('depositValue', '25')->call('confirmEstimateSettings')->assertHasNoErrors();

    expect($this->estimate->refresh()->deposit_percent)->toBe(25);
});
