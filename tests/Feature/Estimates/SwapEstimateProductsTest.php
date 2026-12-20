<?php

use App\Actions\Estimates\SaveEstimateArea;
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

test('swap products updates only reviewed surfaces, reprices once and records the change', function () {
    $surface = fn (EstimateArea $area, string $status) => EstimateSurface::factory()->for($area, 'area')->create([
        'paint_product_id' => $this->source->id, 'paint' => $this->walls->paint, 'scope_status' => $status,
    ]);
    $optional = $surface($this->area, 'optional');
    $archived = $surface($this->area, 'archived');
    $other = $surface(EstimateArea::factory()->for($this->option, 'option')->create(['scope_status' => 'archived']), 'included');
    $this->option->forceFill(['quickbooks_synced_at' => now()])->save();

    Livewire::actingAs($this->rep)->test('pages::leads.estimate', $this->params)
        ->assertSee('Swap Products')->call('openProductSwap')->assertSee('2 surfaces will change')
        ->assertSee('Exterior satin')->set('swapReplacement', (string) $this->target->id)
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

test('changing the source clears the replacement and swaps only the newly reviewed group', function () {
    $other = EstimateSurface::factory()->for($this->area, 'area')->create([
        'paint_product_id' => $this->target->id, 'paint' => PaintSnapshot::fromPaintProduct($this->target->fresh())->toArray(),
    ]);

    Livewire::actingAs($this->rep)->test('pages::leads.estimate', $this->params)
        ->call('openProductSwap')->call('chooseSwapSource', $this->source->id)
        ->set('swapReplacement', (string) $this->target->id)
        ->call('chooseSwapSource', $this->target->id)->assertSet('swapReplacement', '')
        ->set('swapReplacement', (string) $this->source->id)
        ->call('swapProducts')->assertHasNoErrors();

    expect($other->fresh()->paint_product_id)->toBe($this->source->id)
        ->and($this->walls->fresh()->paint_product_id)->toBe($this->source->id)
        ->and(AuditEvent::query()->where('action', AuditAction::LeadEstimateProductsSwapped)->sole()->after()['surfaces'])->toBe([$other->id]);
});

test('the swap cannot silently include work another rep added after review', function () {
    $page = Livewire::actingAs($this->rep)->test('pages::leads.estimate', $this->params)
        ->call('openProductSwap')->assertSee('1 surface will change')->set('swapReplacement', (string) $this->target->id);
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
        $this->estimate, $this->option->id, $this->source->id, $this->target->id, [$this->walls->id], $version, $price, $this->rep,
    ))->toThrow(ValidationException::class)
        ->and($this->walls->fresh()->paint_product_id)->toBe($this->source->id);
})->with(['book', 'type', 'retired', 'price']);
