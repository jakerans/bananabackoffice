<?php

use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\AuditEvent;
use App\Models\EstimateArea;
use App\Models\Location;
use App\Models\PaintProduct;
use App\Models\ProductionRate;
use App\Models\User;
use Livewire\Livewire;

test('only pricing staff can add an audited product to the current price book from a substrate', function () {
    $location = Location::factory()->create();
    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create();
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $lead = bookableLead($location);
    bookAppointment($lead, $rep, $owner);
    $estimate = estimateFor($lead->refresh(), $rep);
    $rate = ProductionRate::sole();
    $room = EstimateArea::factory()->for($estimate->options->sole(), 'option')->create();
    $open = fn (User $user) => Livewire::actingAs($user)->test('pages::leads.estimate', ['lead' => $lead, 'estimate' => $estimate])
        ->assertOk()->call('editArea', $room->id)->assertOk()->call('addRoomSurface')->assertOk()->call('selectSurfaceRate', $rate->id)
        ->set('customPaint', ['name' => 'Satin', 'price' => '44.90', 'coverage_area' => '350', 'estimate_types' => ['other']]);

    $open($rep)->assertDontSeeHtml('data-test="new-custom-product"')->call('createSurfaceProduct')->assertForbidden();
    expect(PaintProduct::count())->toBe(0);
    $open($owner)->call('createSurfaceProduct', 10)->assertNotFound();
    expect(PaintProduct::count())->toBe(0);
    $page = $open($owner)->assertSee('Custom Product')->set('customPaint.price', '-10')
        ->call('createSurfaceProduct')->assertHasErrors('customPaint.price')
        ->set('customPaint.price', '44.90')->set('customPaint.color', str_repeat('x', 151))
        ->call('createSurfaceProduct')->assertHasErrors('customPaint.color')
        ->set('customPaint.color', ' Fog ')->call('createSurfaceProduct', null)
        ->assertHasNoErrors()->assertDispatched('surface-product-created');
    $paint = PaintProduct::sole();
    $page->assertSet('surfaceForm.paint_product_id', (string) $paint->id)
        ->assertSet('surfaceForm.details.color', 'Fog');
    expect($paint->price_book_id)->toBe($estimate->price_book_id)
        ->and($paint->price_cents)->toBe(4490)
        ->and($paint->estimate_types)->toBe([$estimate->estimate_type->value])
        ->and(AuditEvent::where('action', AuditAction::PricingPaintAdded)->count())->toBe(1);
});
