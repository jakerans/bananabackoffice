<?php

use App\Enums\EstimateType;
use App\Enums\Role;
use App\Models\AreaTemplate;
use App\Models\Estimate;
use App\Models\LineItemTemplate;
use App\Models\Location;
use App\Models\PriceBook;
use App\Models\ProductionRate;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $location = Location::factory()->create();
    $manager = User::factory()->withRoleAt(Role::LocationManager, $location)->create();
    $this->rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $lead = bookableLead($location);
    bookAppointment($lead, $this->rep, $manager);
    $this->lead = $lead->fresh();
    $this->book = PriceBook::factory()->forLocation($location)->create();
    ProductionRate::factory()->create(['price_book_id' => $this->book->id]);
});

test('new estimate filters by type and price book and rejects retired or unrelated template submissions', function () {
    $area = AreaTemplate::factory()->create(['price_book_id' => $this->book->id, 'name' => 'Bedroom']);
    $other = AreaTemplate::factory()->create(['name' => 'Other book room']);
    $entry = proposalsCard($this->rep, $this->lead)
        ->call('openNewEstimate')->assertDispatched('modal-show', name: 'new-estimate')
        ->assertSee('Estimate Type')->assertDontSee('Empty Quote')
        ->set('estimateType', EstimateType::ResidentialExterior->value)
        ->assertSee('Estimate Template')->assertSee('Empty Quote')->assertDontSee('Bedroom')
        ->call('start', 'area:'.$area->id)->assertHasErrors('estimateType')
        ->call('openNewEstimate')->assertSet('estimateType', '')
        ->set('estimateType', EstimateType::ResidentialInterior->value)
        ->assertSee('Bedroom')->assertDontSee('Other book room')
        ->call('start', 'area:'.$other->id)->assertHasErrors('estimateType');

    $area->forceFill(['is_active' => false])->save();
    $entry->call('start', 'area:'.$area->id)->assertHasErrors('estimateType')->assertDontSee('Bedroom');
    expect(Estimate::query()->count())->toBe(0);
    $entry->call('start')->assertRedirect();
    expect(Estimate::query()->sole()->options->sole()->areas)->toBeEmpty();
});

test('a room starter opens once for measurements without adding unconfirmed work', function () {
    $area = AreaTemplate::factory()->create(['price_book_id' => $this->book->id, 'name' => 'Bedroom']);
    proposalsCard($this->rep, $this->lead)
        ->set('estimateType', EstimateType::ResidentialInterior->value)
        ->call('start', 'area:'.$area->id)->assertRedirect();

    $estimate = Estimate::query()->sole();
    $params = ['lead' => $this->lead, 'estimate' => $estimate];
    Livewire::test('pages::leads.estimate', $params)
        ->assertSet('areaForm.area_template_id', (string) $area->id)
        ->assertSet('areaForm.name', 'Bedroom')
        ->assertDispatched('modal-show', name: 'estimate-area');
    Livewire::test('pages::leads.estimate', $params)->assertNotDispatched('modal-show');
    expect($estimate->options->sole()->areas)->toBeEmpty();
});

test('line item starters show the current book price and description for review', function () {
    $item = LineItemTemplate::factory()->create(['price_book_id' => $this->book->id, 'name' => 'Power wash', 'description' => 'Wash siding', 'price_cents' => 27500]);
    proposalsCard($this->rep, $this->lead)
        ->set('estimateType', EstimateType::ResidentialExterior->value)
        ->assertSee('Power wash')
        ->call('start', 'item:'.$item->id)->assertRedirect();

    $estimate = Estimate::query()->sole();
    Livewire::test('pages::leads.estimate', ['lead' => $this->lead, 'estimate' => $estimate])
        ->assertSet('lineItemForm.line_item_template_id', (string) $item->id)
        ->assertSet('lineItemForm.name', 'Power wash')
        ->assertSet('lineItemForm.description', 'Wash siding')
        ->assertSet('lineItemForm.price', '275.00')
        ->assertDispatched('modal-show', name: 'estimate-line-item');
    expect($estimate->options->sole()->lineItems)->toBeEmpty();
});
