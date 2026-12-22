<?php

use App\Enums\Role;
use App\Models\AgreementWording;
use App\Models\EstimateArea;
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

test('arrows keep edits, skip archived work and stop at invalid or stale rows', function () {
    $room = EstimateArea::factory()->for($this->option, 'option')->create(['name' => 'Hall']);
    EstimateArea::factory()->for($this->option, 'option')->create(['scope_status' => 'archived']);
    $editor = ($this->page)($this->rep)->call('newLineItem')
        ->set('lineItemForm.name', 'Trim')->set('lineItemForm.pricing', 'price')->set('lineItemForm.price', '100')
        ->call('saveLineItem')->assertHasNoErrors();
    $item = EstimateLineItem::sole();
    $editor->call('editLineItem', $item->id)
        ->set('lineItemForm.price', 'oops')->call('navigateWork', true, -1)
        ->assertHasErrors('lineItemForm.price')->assertSet('lineItemForm.id', $item->id)
        ->set('lineItemForm.price', '105')->call('navigateWork', true, -1)
        ->assertHasNoErrors()->assertSet('roomId', $room->id);
    expect($item->refresh()->price_cents)->toBe(10500);
    $editor->call('editRoomDetails')->set('areaForm.name', 'Upstairs hall')
        ->call('stageRoomDetails')->call('navigateWork', false, 1)
        ->assertHasNoErrors()->assertSet('lineItemForm.id', $item->id);
    expect($room->refresh()->name)->toBe('Upstairs hall');
    $room->forceFill(['width' => '9'])->save();
    $editor->set('lineItemForm.price', '110')->call('navigateWork', true, -1)
        ->assertHasErrors('lineItemForm.name')->assertSet('lineItemForm.id', $item->id);
    expect($item->fresh()->price_cents)->toBe(10500);
    ($this->page)($this->rep)->call('editLineItem', $item->id)->call('navigateWork', true, 1)->assertForbidden();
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
        ->set('customPaint', ['name' => 'Deep base', 'price' => '51.25', 'color' => 'Navy']);
    $draft($this->rep)->call('createLineProduct')->assertForbidden();
    $editor = $draft($owner)->call('createLineProduct')->assertHasNoErrors()
        ->assertDispatched('line-product-created')->assertSet('lineItemForm.materials.0.unit_price', '51.25')
        ->assertSet('lineItemForm.materials.0.color', 'Navy');
    expect(PaintProduct::where('name', 'Deep base')->count())->toBe(1)->and(EstimateLineItem::count())->toBe(0);
    $editor->set('lineItemForm.name', 'Rails')->set('lineItemForm.hours', '1')
        ->set('lineItemForm.materials.0.color', str_repeat('a', 151))->call('saveLineItem')
        ->assertHasErrors('lineItemForm.materials.0.color')
        ->set('lineItemForm.materials.0.color', 'Navy')->call('saveLineItem')->assertHasNoErrors()
        ->call('editLineItem', EstimateLineItem::sole()->id)->assertSet('lineItemForm.materials.0.color', 'Navy');
    $this->get(route('leads.estimate', $this->params + ['view' => 'work-order']))->assertOk()->assertSee('Deep base (Navy)');
});
