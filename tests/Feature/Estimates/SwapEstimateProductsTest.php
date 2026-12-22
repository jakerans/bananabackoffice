<?php

use App\Actions\Estimates\SaveEstimateArea;
use App\Actions\Estimates\SaveEstimateLineItem;
use App\Actions\Estimates\SaveEstimateSurface;
use App\Actions\Estimates\SwapEstimateProducts;
use App\Enums\AuditAction;
use App\Enums\EstimateType;
use App\Enums\Role;
use App\Models\AuditEvent;
use App\Models\EstimateArea;
use App\Models\EstimateSurface;
use App\Models\Location;
use App\Models\PaintProduct;
use App\Models\PriceBook;
use App\Models\ProductionRate;
use App\Models\User;
use App\Support\Pricing\PaintSnapshot;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $location = Location::factory()->create();
    $manager = User::factory()->withRoleAt(Role::LocationManager, $location)->create();
    $this->rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $lead = bookableLead($location);
    bookAppointment($lead, $this->rep, $manager);
    $this->estimate = estimateFor($lead->fresh(), $this->rep, ['Exterior' => '1009']);
    $this->params = ['lead' => $lead->fresh(), 'estimate' => $this->estimate];
    $this->option = $this->estimate->options->sole();
    $this->source = PaintProduct::factory()->create([
        'price_book_id' => $this->estimate->price_book_id, 'name' => 'Exterior flat', 'price_cents' => 3000, 'coverage_area' => '320',
    ]);
    $this->target = PaintProduct::factory()->create([
        'price_book_id' => $this->estimate->price_book_id, 'name' => 'Exterior satin', 'price_cents' => 6000, 'coverage_area' => '320',
    ]);
    $this->area = app(SaveEstimateArea::class)->handle($this->estimate, $this->option, null, [
        'name' => 'Porch', 'shape' => 'room', 'width' => '10', 'length' => '10', 'height' => '8',
    ], $this->rep);
    $this->walls = app(SaveEstimateSurface::class)->handle($this->estimate, $this->area, null, [
        'production_rate_id' => ProductionRate::query()->sole()->id, 'paint_product_id' => $this->source->id, 'coats' => 2,
    ], $this->rep);
});

test('a checked product swap uses the reviewed room and line without its separate door option', function () {
    $doors = EstimateSurface::factory()->for($this->area, 'area')->create([
        'paint_product_id' => $this->source->id, 'paint' => $this->walls->paint, 'scope_status' => 'optional',
    ]);
    $line = app(SaveEstimateLineItem::class)->handle($this->estimate, $this->option, null, [
        'name' => 'Trim', 'pricing' => 'price', 'price' => '20',
        'materials' => [['paint_product_id' => $this->source->id, 'quantity' => '0.5']],
    ], $this->rep);

    Livewire::actingAs($this->rep)->test('pages::leads.estimate', $this->params)
        ->set('selectedWork', [$this->area->scopeKey(), $line->scopeKey()])
        ->call('openProductSwap', true)->assertHasNoErrors()
        ->assertSet('swapSources', [null])->assertSet('swapReplacements', [''])
        ->call('chooseSwapSource', 0, (string) $this->source->id)
        ->assertSee('1 surface will change')->assertSee('1 line item will change')
        ->assertSee('reset-product-swap')->set('swapReplacements.0', (string) $this->target->id)
        ->call('chooseSwapSource', 0, '')->assertSet('swapSources', [null])->assertSet('swapReplacements', [''])
        ->call('chooseSwapSource', 0, (string) $this->source->id)
        ->set('selectedWork', [$doors->scopeKey()])
        ->set('swapReplacements.0', (string) $this->target->id)
        ->call('swapProducts')->assertHasNoErrors()->assertSet('selectedWork', []);
    expect($this->walls->fresh()->paint_product_id)->toBe($this->target->id)
        ->and($line->fresh()->materials[0]['paint_product_id'])->toBe($this->target->id)
        ->and($doors->fresh()->paint_product_id)->toBe($this->source->id)
        ->and(AuditEvent::query()->where('action', AuditAction::LeadEstimateProductsSwapped)->sole()->after()['surfaces'])->toBe([$this->walls->id]);
});

test('a missing or unpriced selection never broadens a product swap to the whole estimate', function () {
    Livewire::actingAs($this->rep)->test('pages::leads.estimate', $this->params)
        ->set('selectedWork', ['surface:0'])->call('openProductSwap', true)->assertHasErrors('selection')
        ->set('selectedWork', [$this->option->lineItems->sole()->scopeKey()])
        ->call('openProductSwap', true)->assertHasErrors('selection')->assertSet('swapReview', null);
    expect($this->walls->fresh()->paint_product_id)->toBe($this->source->id);
});

test('swap products updates only reviewed surfaces, reprices once and records the change', function () {
    $surface = fn (EstimateArea $area, string $status) => EstimateSurface::factory()->for($area, 'area')->create([
        'paint_product_id' => $this->source->id, 'paint' => $this->walls->paint, 'scope_status' => $status,
    ]);
    $optional = $surface($this->area, 'optional');
    $archived = $surface($this->area, 'archived');
    $other = $surface(EstimateArea::factory()->for($this->option, 'option')->create(['scope_status' => 'archived']), 'included');
    $this->option->forceFill(['quickbooks_synced_at' => now()])->save();

    Livewire::actingAs($this->rep)->test('pages::leads.estimate', $this->params)
        ->assertSee('Swap Products')->call('openProductSwap')->call('chooseSwapSource', 0, (string) $this->source->id)->assertSee('2 surfaces will change')
        ->assertSee('Exterior satin')->set('swapReplacements.0', (string) $this->target->id)
        ->call('swapProducts')->assertHasNoErrors()->assertSet('swapReview', null);

    expect($this->walls->fresh()->paint_product_id)->toBe($this->target->id)
        ->and($this->walls->fresh()->paint)->toEqual(PaintSnapshot::fromPaintProduct($this->target->fresh())->toArray())
        ->and($optional->fresh()->paint_product_id)->toBe($this->target->id)
        ->and($optional->fresh()->scope_status)->toBe('optional')
        ->and($archived->fresh()->paint_product_id)->toBe($this->source->id)
        ->and($other->fresh()->paint_product_id)->toBe($this->source->id)
        ->and($this->option->fresh()->quickbooks_synced_at)->toBeNull()
        ->and($this->option->fresh()->total_cents)->toBe(132900)
        ->and(AuditEvent::query()->where('action', AuditAction::LeadEstimateProductsSwapped)->sole()->after()['surfaces'])->toEqualCanonicalizing([$this->walls->id, $optional->id]);
});

test('swapping surface and line products together preserves optional quantities and leaves archived work alone', function () {
    $line = fn () => app(SaveEstimateLineItem::class)->handle($this->estimate, $this->option, null, [
        'name' => 'Porch trim', 'pricing' => 'price', 'price' => '20', 'scope_status' => 'optional',
        'materials' => [
            ['paint_product_id' => $this->source->id, 'quantity' => '0.5', 'color' => 'Grey'],
            ['paint_product_id' => $this->target->id, 'quantity' => '1.25'],
        ],
    ], $this->rep);
    $item = $line();
    $archived = $line()->forceFill(['scope_status' => 'archived']);
    $archived->save();

    Livewire::actingAs($this->rep)->test('pages::leads.estimate', $this->params)
        ->call('openProductSwap')->call('chooseSwapSource', 0, (string) $this->source->id)
        ->assertSee('1 surface will change')->assertSee('1 line item will change')
        ->set('swapReplacements.0', (string) $this->target->id)
        ->call('addProductSwap')->call('chooseSwapSource', 1, (string) $this->target->id)
        ->set('swapReplacements.1', (string) $this->source->id)
        ->call('swapProducts')->assertHasNoErrors();

    expect($item->fresh()->materials)->toEqual([
        ['paint_product_id' => $this->target->id, 'name' => 'Exterior satin', 'quantity' => '0.5', 'color' => 'Grey', 'unit_price_cents' => 6000],
        ['paint_product_id' => $this->source->id, 'name' => 'Exterior flat', 'quantity' => '1.25', 'unit_price_cents' => 3000],
    ])->and($item->fresh()->scope_status)->toBe('optional')
        ->and($this->walls->fresh()->paint_product_id)->toBe($this->target->id)
        ->and($archived->fresh()->materials)->toEqual($archived->materials)
        ->and(AuditEvent::query()->where('action', AuditAction::LeadEstimateProductsSwapped)->first()->after()['line_items'])->toBe([$item->id]);
});

test('changing the source clears the replacement and swaps only the newly reviewed group', function () {
    $other = EstimateSurface::factory()->for($this->area, 'area')->create([
        'paint_product_id' => $this->target->id, 'paint' => PaintSnapshot::fromPaintProduct($this->target->fresh())->toArray(),
    ]);

    Livewire::actingAs($this->rep)->test('pages::leads.estimate', $this->params)
        ->call('openProductSwap')->call('chooseSwapSource', 0, (string) $this->source->id)
        ->set('swapReplacements.0', (string) $this->target->id)
        ->call('chooseSwapSource', 0, (string) $this->target->id)->assertSet('swapReplacements.0', '')
        ->set('swapReplacements.0', (string) $this->source->id)
        ->call('swapProducts')->assertHasNoErrors();

    expect($other->fresh()->paint_product_id)->toBe($this->source->id)
        ->and($this->walls->fresh()->paint_product_id)->toBe($this->source->id)
        ->and(AuditEvent::query()->where('action', AuditAction::LeadEstimateProductsSwapped)->sole()->after()['surfaces'])->toBe([$other->id]);
});

test('the swap cannot silently include work another rep added after review', function () {
    $page = Livewire::actingAs($this->rep)->test('pages::leads.estimate', $this->params)
        ->call('openProductSwap')->call('chooseSwapSource', 0, (string) $this->source->id)->assertSee('1 surface will change')->set('swapReplacements.0', (string) $this->target->id);
    $new = EstimateSurface::factory()->for($this->area, 'area')->create(['paint_product_id' => $this->source->id, 'paint' => $this->walls->paint]);
    $page->call('swapProducts')->assertHasErrors('productSwap');

    expect($this->walls->fresh()->paint_product_id)->toBe($this->source->id)
        ->and($new->fresh()->paint_product_id)->toBe($this->source->id)
        ->and(AuditEvent::query()->where('action', AuditAction::LeadEstimateProductsSwapped)->exists())->toBeFalse();
});

test('the locked replacement must still be offered for this price book and estimate type at the reviewed price', function (string $change) {
    $version = $this->option->fresh()->scopeVersion();
    $price = SwapEstimateProducts::productVersion($this->target->fresh());
    $this->target->forceFill(match ($change) {
        'price' => ['price_cents' => 6200],
        'book' => ['price_book_id' => PriceBook::factory()->create(['location_id' => Location::factory()->create()->id])->id],
        'type' => ['estimate_types' => [EstimateType::ResidentialInterior->value]],
        'retired' => ['is_active' => false],
    })->save();

    expect(fn () => app(SwapEstimateProducts::class)->handle(
        $this->estimate, $this->option->id, [
            $this->source->id => ['replacement' => $this->target->id, 'surfaces' => [$this->walls->id], 'version' => $price],
        ], $version, $this->rep,
    ))->toThrow(ValidationException::class)
        ->and($this->walls->fresh()->paint_product_id)->toBe($this->source->id);
})->with(['book', 'type', 'retired', 'price']);

test('two product swaps use the reviewed surfaces even when both products trade places', function (bool $stale) {
    $other = EstimateSurface::factory()->for($this->area, 'area')->create([
        'paint_product_id' => $this->target->id, 'paint' => PaintSnapshot::fromPaintProduct($this->target->fresh())->toArray(),
    ]);
    $page = Livewire::actingAs($this->rep)->test('pages::leads.estimate', $this->params)
        ->call('openProductSwap')->assertSee('Add product swap')
        ->call('chooseSwapSource', 0, (string) $this->source->id)
        ->set('swapReplacements.0', (string) $this->target->id)
        ->call('addProductSwap')
        ->call('chooseSwapSource', 1, (string) $this->source->id)->assertHasErrors('productSwap')
        ->call('chooseSwapSource', 1, (string) $this->target->id)
        ->call('swapProducts')->assertHasErrors('productSwap')
        ->set('swapReplacements.1', (string) $this->source->id);

    if ($stale) {
        $this->source->forceFill(['price_cents' => 7100])->save();
        $page->call('swapProducts')->assertHasErrors('productSwap');
    } else {
        $page->call('swapProducts')->assertHasNoErrors()->assertSet('swapReview', null);
    }

    expect($this->walls->fresh()->paint_product_id)->toBe($stale ? $this->source->id : $this->target->id)
        ->and($other->fresh()->paint_product_id)->toBe($stale ? $this->target->id : $this->source->id)
        ->and(AuditEvent::query()->where('action', AuditAction::LeadEstimateProductsSwapped)->count())->toBe($stale ? 0 : 2);
})->with(['approved swaps' => false, 'second price changed' => true]);

test('removing the first swap keeps the remaining source and replacement paired', function () {
    $other = EstimateSurface::factory()->for($this->area, 'area')->create([
        'paint_product_id' => $this->target->id, 'paint' => PaintSnapshot::fromPaintProduct($this->target->fresh())->toArray(),
    ]);

    Livewire::actingAs($this->rep)->test('pages::leads.estimate', $this->params)
        ->call('openProductSwap')->call('addProductSwap')
        ->call('chooseSwapSource', 1, (string) $this->target->id)
        ->set('swapReplacements.1', (string) $this->source->id)
        ->call('removeProductSwap', 0)->assertSet('swapSources', [$this->target->id])
        ->call('swapProducts')->assertHasNoErrors();

    expect($other->fresh()->paint_product_id)->toBe($this->source->id)
        ->and(AuditEvent::query()->where('action', AuditAction::LeadEstimateProductsSwapped)->sole()->after()['surfaces'])->toBe([$other->id]);
});
