<?php

use App\Enums\AuditAction;
use App\Enums\RateMeasure;
use App\Enums\Role;
use App\Models\AuditEvent;
use App\Models\EstimateArea;
use App\Models\EstimateSurface;
use App\Models\Location;
use App\Models\ProductionRate;
use App\Models\RateCategory;
use App\Models\User;
use Dom\HTMLDocument;
use Livewire\Livewire;

beforeEach(function () {
    $location = Location::factory()->create();
    $manager = User::factory()->withRoleAt(Role::LocationManager, $location)->create();
    $this->rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $lead = bookableLead($location);
    bookAppointment($lead, $this->rep, $manager);
    $this->lead = $lead->fresh();
    $this->estimate = estimateFor($this->lead, $this->rep, ['Bedroom' => '200']);
    $this->option = $this->estimate->options->sole();
    $this->category = RateCategory::factory()->create(['price_book_id' => $this->estimate->price_book_id]);
    $this->wall = ProductionRate::query()->sole();
    $this->wall->forceFill(['rate_category_id' => $this->category->id])->save();
    $this->doors = ProductionRate::factory()->create([
        'price_book_id' => $this->estimate->price_book_id, 'rate_category_id' => $this->category->id,
        'name' => 'Doors', 'measure' => RateMeasure::Count, 'value_1' => '1', 'uses_coats' => false,
    ]);
    $this->page = Livewire::actingAs($this->rep)->test('pages::leads.estimate', ['lead' => $this->lead, 'estimate' => $this->estimate]);
    $this->startRoom = fn () => $this->page->call('newArea')
        ->set('areaForm.name', 'Bedroom')
        ->set('areaForm.shape', 'room')
        ->set('areaForm.description', 'Protect the floor')
        ->set('areaForm.width', '10')->set('areaForm.length', '10')->set('areaForm.height', '8')
        ->call('stageRoomDetails')->assertHasNoErrors()->assertDispatched('modal-show', name: 'estimate-surface')
        ->set('surfaceForm.category_id', (string) $this->category->id)
        ->call('selectSurfaceRate', $this->wall->id)->assertHasNoErrors();
});

test('new areas stay local through rate selection and Cancel leaves no partial work', function () {
    ($this->startRoom)()->assertSee('Area Price')->assertSee('Area Hours')->assertSee('Protect the floor')
        ->assertSee('Add Area')->assertSee('Make Option')->assertSee('Add Substrate')->assertSee('Options')
        ->assertSet('stagingSurface', false)->assertSee('$200.00')
        ->call('cancelRoom')->assertSet('roomRows', []);
    expect(EstimateArea::query()->count())->toBe(0)
        ->and(EstimateSurface::query()->count())->toBe(0)
        ->and($this->option->fresh()->total_cents)->toBe(20000);
});

test('a rep can create an area and optional counted substrate in one audited save', function () {
    $this->option->forceFill(['quickbooks_synced_at' => now()])->save();
    ($this->startRoom)()->call('addRoomSurface', true)
        ->call('selectSurfaceRate', $this->doors->id)->assertSet('stagingSurface', true)
        ->call('stageRoomSurface')->assertHasErrors('surfaceForm.quantity')
        ->set('surfaceForm.quantity', '3')->call('stageRoomSurface')->assertHasNoErrors()
        ->assertSee('Move to Estimate')->assertSee('$150.00');
    expect(EstimateArea::query()->count())->toBe(0);
    $this->page->call('commitRoom')->assertHasNoErrors();

    $document = HTMLDocument::createFromString($this->page->html(), LIBXML_NOERROR);
    $included = $document->querySelector('[data-test="estimate-rooms"]')->textContent;
    expect($included)->toContain('Bedroom', '320 sq ft walls', '100 sq ft ceiling', '$200.00')
        ->not->toContain('Doors', '$150.00')
        ->and($document->querySelector('[data-test="estimate-summary"]')->textContent)->toContain('$400.00');

    $room = $this->option->areas()->sole();
    $doors = $room->surfaces->sole('scope_status', 'optional');
    $this->page->call('editArea', $room->id, $doors->id)->assertSeeHtml('data-test="room-summary">Doors</div>')
        ->assertSet('roomDetails.description', 'Protect the floor')
        ->call('cancelRoom')->assertSet('roomFocus', null)
        ->call('editArea', $room->id, $doors->id + 10000)->assertForbidden();
    expect($room->description)->toBe('Protect the floor')
        ->and($room->surfaces->pluck('scope_status')->all())->toBe(['included', 'optional'])
        ->and($this->option->fresh()->total_cents)->toBe(40000)
        ->and($this->option->fresh()->quickbooks_synced_at)->toBeNull()
        ->and(AuditEvent::query()->where('action', AuditAction::LeadEstimateScopeChanged)->sole()->after()['work'])->toHaveCount(3);
});

test('room details suggest included customer descriptions without saving a duplicate or exposing crew notes', function () {
    ($this->startRoom)()->call('editRoomDetails')->set('areaForm.description', '')->call('stageRoomDetails')
        ->call('editRoomSurface', 0)
        ->set('surfaceForm.details.area_description', 'Protect floors.')
        ->set('surfaceForm.details.crew_note', 'Staff only')
        ->call('stageRoomSurface')->assertHasNoErrors()
        ->call('duplicateRoomSurface', 0)->call('moveRoomSurface', 1, 'optional')
        ->call('editRoomSurface', 1)->set('surfaceForm.details.area_description', 'If requested.')
        ->call('stageRoomSurface')->assertHasNoErrors()
        ->call('duplicateRoomSurface', 0)->call('editRoomSurface', 2)
        ->set('surfaceForm.visibility.hide_from_customer', true)->set('surfaceForm.details.area_description', 'Hidden work.')
        ->call('stageRoomSurface')->assertHasNoErrors()
        ->call('editRoomDetails')->assertSet('areaForm.description', "Sample Walls Roll\nProtect floors.")
        ->call('stageRoomDetails')->assertHasNoErrors()->assertSet('roomDetails.description', '');
});

test('a changed rate on the last staged substrate rolls back the room and all earlier substrates', function () {
    ($this->startRoom)()->call('addRoomSurface', true)
        ->call('selectSurfaceRate', $this->doors->id)
        ->set('surfaceForm.quantity', '2')->call('stageRoomSurface')->assertHasNoErrors();
    $this->doors->forceFill(['value_1' => '3'])->save();
    $this->page->call('commitRoom')->assertHasErrors('room');

    expect(EstimateArea::query()->count())->toBe(0)
        ->and(EstimateSurface::query()->count())->toBe(0)
        ->and($this->option->fresh()->total_cents)->toBe(20000);
});

test('editing room details, duplicating, moving, archiving and deleting substrates are staged until save', function () {
    ($this->startRoom)()->call('commitRoom')->assertHasNoErrors();
    $room = $this->option->areas()->sole();
    $this->page->call('editArea', $room->id)->assertDispatched('modal-show', name: 'estimate-room')
        ->call('editRoomDetails')->set('areaForm.name', 'Guest room')->call('stageRoomDetails')
        ->call('editRoomSurface', 0)->set('surfaceForm.prep_hours', '1.25')->call('stageRoomSurface')
        ->call('duplicateRoomSurface', 0)->call('moveRoomSurface', 1, 'optional')
        ->call('duplicateRoomSurface', 1)->call('moveRoomSurface', 2, 'archived')
        ->call('duplicateRoomSurface', 0)->call('confirmRoomRemoval', 3)->call('deleteRoomSurface')
        ->assertHasNoErrors();
    expect($room->fresh()->name)->toBe('Bedroom')->and($room->surfaces()->count())->toBe(1);
    $this->page->call('commitRoom')->assertHasNoErrors();
    expect($room->refresh()->name)->toBe('Guest room')
        ->and($room->surfaces->pluck('scope_status')->all())->toBe(['included', 'optional', 'archived'])
        ->and($room->surfaces->pluck('prep_hours')->all())->toBe(['1.25', '1.25', '1.25']);

    $this->page->call('editArea', $room->id)->call('confirmRoomRemoval', 0)
        ->call('deleteRoomSurface')->call('moveRoomSurface', 1, 'included')->call('commitRoom')->assertHasNoErrors();
    expect($room->fresh()->surfaces->pluck('scope_status')->all())->toBe(['included', 'archived']);
});

test('a concurrent estimate edit blocks the entire room save', function () {
    ($this->startRoom)();
    $this->option->lineItems()->update(['name' => 'Updated work']);
    $this->page->call('commitRoom')->assertHasErrors('room');
    expect(EstimateArea::query()->count())->toBe(0);
});

test('discarding staged changes does not affect standalone substrate edits', function () {
    ($this->startRoom)()->call('commitRoom')->assertHasNoErrors();
    $room = $this->option->areas()->sole();
    $wall = $room->surfaces->sole();
    $this->page->call('editArea', $room->id)->call('editRoomSurface', 0)
        ->set('surfaceForm.prep_hours', '8')->call('stageRoomSurface')
        ->call('moveRoomSurface', 0, 'optional')->call('cancelRoom')->assertHasNoErrors();
    expect($wall->refresh()->prep_hours)->toBeNull()->and($wall->scope_status)->toBe('included');

    $this->page->call('editSurface', $wall->id)->assertSet('stagingSurface', false)
        ->assertSeeHtml('wire:submit="saveSurface"')
        ->set('surfaceForm.prep_hours', '0.5')->call('saveSurface')->assertHasNoErrors();
    expect($wall->refresh()->prep_hours)->toBe('0.50');
});

test('nested extras are refused when the whole area is optional', function () {
    $this->page->call('newArea', true)->set('areaForm.name', 'Hall')
        ->set('areaForm.width', '10')->set('areaForm.length', '10')->set('areaForm.height', '8')
        ->call('stageRoomDetails')->call('selectSurfaceRate', $this->wall->id)
        ->assertHasNoErrors()->assertSee('This entire area is an option.')
        ->call('moveRoomSurface', 0, 'optional')->assertForbidden();
    expect(EstimateArea::query()->count())->toBe(0);
});

test('invalid room details and an unavailable rate never enter the draft', function () {
    $this->page->call('newArea')
        ->set('areaForm.width', '-1')->set('areaForm.height', 'abc')
        ->set('areaForm.description', str_repeat('a', 5001))->call('stageRoomDetails')
        ->assertHasErrors(['areaForm.name', 'areaForm.width', 'areaForm.length', 'areaForm.height', 'areaForm.description'])
        ->assertSet('roomDetails', []);

    $other = ProductionRate::factory()->create();
    ($this->startRoom)()->call('addRoomSurface')
        ->call('selectSurfaceRate', $other->id)->assertHasErrors('surfaceForm.production_rate_id')
        ->assertCount('roomRows', 1);
    expect(EstimateArea::query()->count())->toBe(0);
});

test('a room opened before a concurrent change cannot overwrite the new room or delete the changed substrate', function () {
    ($this->startRoom)()->call('commitRoom')->assertHasNoErrors();
    $room = $this->option->areas()->sole();
    $wall = $room->surfaces->sole();
    $this->page->call('editArea', $room->id)->call('editRoomDetails')
        ->set('areaForm.name', 'Changed in draft')->call('stageRoomDetails')
        ->call('confirmRoomRemoval', 0)->call('deleteRoomSurface');
    $wall->forceFill(['prep_hours' => '2.5'])->save();
    $this->page->call('commitRoom')->assertHasErrors('room');
    expect($room->refresh()->name)->toBe('Bedroom')
        ->and($room->surfaces->sole()->prep_hours)->toBe('2.50');
});
