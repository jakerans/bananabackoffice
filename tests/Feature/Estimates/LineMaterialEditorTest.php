<?php

use App\Enums\Role;
use App\Models\AgreementWording;
use App\Models\EstimateLineItem;
use App\Models\Location;
use App\Models\PaintProduct;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $location = Location::factory()->create();
    $this->manager = User::factory()->withRoleAt(Role::LocationManager, $location)->create();
    $this->rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $lead = bookableLead($location);
    bookAppointment($lead, $this->rep, $this->manager);
    $estimate = estimateFor($lead->refresh(), $this->rep, []);
    $estimate->forceFill(['hourly_rate_cents' => 19600])->save();
    $this->params = compact('lead', 'estimate');
    $this->option = $estimate->options->sole();
    $book = ['price_book_id' => $estimate->price_book_id];
    $this->paint = PaintProduct::factory()->create($book + ['name' => 'Premium enamel', 'price_cents' => 18700]);
    $this->primer = PaintProduct::factory()->create($book + ['name' => 'Shellac primer', 'price_cents' => 21900]);
    $this->page = fn (User $actor) => Livewire::actingAs($actor)->test('pages::leads.estimate', $this->params);
});

test('a rep stages two materials, saves the reviewed price and can replace and remove without changing the original on cancel', function () {
    $editor = ($this->page)($this->rep)->call('newLineItem')
        ->set('lineItemForm.name', 'Door work')->set('lineItemForm.hours', '1')
        ->call('chooseLineMaterial', $this->paint->id, null)->assertSet('lineItemForm.materials.0.quantity', '1')
        ->set('lineItemForm.materials.0.quantity', '0.5')
        ->call('chooseLineMaterial', $this->primer->id, null)->assertSet('lineItemForm.materials.1.unit_price', '219.00')
        ->set('lineItemForm.materials.1.quantity', '0.5')->assertHasNoErrors();
    expect(EstimateLineItem::count())->toBe(0);
    $editor->call('saveLineItem')->assertHasNoErrors()->assertSee('$399.00');
    $item = EstimateLineItem::sole();
    expect($this->option->refresh()->total_cents)->toBe(39900);

    $editor->call('editLineItem', $item->id)->assertSet('lineItemForm.materials.0.quantity', '0.5')
        ->call('removeLineMaterial', 0)->assertSet('lineItemForm.materials.0.unit_price', '219.00')
        ->call('chooseLineMaterial', $this->paint->id, 0)
        ->assertSet('lineItemForm.materials.0.quantity', '0.5')->assertSet('lineItemForm.materials.0.unit_price', '187.00')
        ->call('cancelLineItem')->assertSet('lineItemForm.materials', []);
    expect($item->fresh()->materials)->toHaveCount(2);
    AgreementWording::factory()->create();
    $this->get(route('leads.estimate.present', $this->params))->assertOk()->assertSee('Door work')->assertSee('$399.00')
        ->assertDontSee('Shellac primer')->assertDontSee('Premium enamel');
    $editor->call('editLineItem', $item->id)->call('removeLineMaterial', 1)->call('saveLineItem')->assertHasNoErrors();
    expect($this->option->refresh()->total_cents)->toBe(29000);
});

test('custom work order hours do not add labor charges and invalid materials cannot be confirmed', function () {
    $editor = ($this->page)($this->manager)->call('newLineItem')
        ->set('lineItemForm.name', 'Fixed prep')->set('lineItemForm.hours', '1')
        ->call('chooseLineMaterial', $this->paint->id)->set('lineItemForm.materials.0.quantity', '.5')
        ->call('chooseLineMaterial', $this->primer->id)->set('lineItemForm.materials.1.quantity', '.5')
        ->set('lineItemForm.pricing', 'price')->set('lineItemForm.price', '100')
        ->set('lineItemForm.materials.1.unit_price', '')->call('saveLineItem')->assertHasErrors('lineItemForm.materials.1.unit_price')
        ->set('lineItemForm.materials.1.unit_price', '219.00')->set('lineItemForm.work_order_hours', '-1')
        ->call('saveLineItem')->assertHasErrors('lineItemForm.work_order_hours');
    expect(EstimateLineItem::count())->toBe(0);
    $editor->set('lineItemForm.work_order_hours', '2.25')->call('saveLineItem')->assertHasNoErrors();
    $item = EstimateLineItem::sole();
    expect($item->hours)->toBe('2.25')->and($this->option->refresh()->total_cents)->toBe(30300);
    $editor->call('editLineItem', $item->id)->assertSet('lineItemForm.work_order_hours', '2.25');
});

test('line product selection requires a live draft and a paint offered in the matching book', function () {
    $foreign = PaintProduct::factory()->create();
    ($this->page)($this->rep)->call('chooseLineMaterial', $this->paint->id)->assertForbidden();
    ($this->page)($this->manager)->call('newLineItem')->call('chooseLineMaterial', $foreign->id)->assertNotFound();
    ($this->page)($this->manager)->call('newLineItem')->call('removeLineMaterial', 2)->assertNotFound();
});

test('a new catalog material can be saved and selected only by pricing staff', function () {
    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create();
    $draft = fn (User $actor) => ($this->page)($actor)->call('newLineItem')
        ->set('customPaint', ['name' => 'Deep base', 'price' => '51.25']);
    $draft($this->rep)->call('createLineProduct')->assertForbidden();
    $draft($owner)->call('createLineProduct')->assertHasNoErrors()
        ->assertDispatched('line-product-created')->assertSet('lineItemForm.materials.0.unit_price', '51.25');
    expect(PaintProduct::where('name', 'Deep base')->count())->toBe(1)->and(EstimateLineItem::count())->toBe(0);
});
