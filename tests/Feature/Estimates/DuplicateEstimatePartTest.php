<?php

use App\Actions\Estimates\DuplicateEstimatePart;
use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\AuditEvent;
use App\Models\Estimate;
use App\Models\EstimateArea;
use App\Models\EstimateSurface;
use App\Models\Location;
use App\Models\PaintProduct;
use App\Models\ProductionRate;
use App\Models\User;
use App\Support\Pricing\EstimatePricing;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $location = Location::factory()->create();
    $manager = User::factory()->withRoleAt(Role::LocationManager, $location)->create();
    $this->rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $lead = bookableLead($location);
    bookAppointment($lead, $this->rep, $manager);
    $this->estimate = estimateFor($lead->fresh(), $this->rep, ['Exterior' => '950']);
    $this->option = $this->estimate->options->sole();
    $this->duplicate = app(DuplicateEstimatePart::class);
});

test('duplicating an area keeps its price snapshots and extras but omits archived surfaces', function () {
    $room = EstimateArea::factory()->for($this->option, 'option')->create();
    $rate = ProductionRate::query()->sole();
    $rate->forceFill(['is_active' => false])->save();
    $paint = PaintProduct::factory()->create(['price_book_id' => $this->estimate->price_book_id, 'is_active' => false]);
    $wall = EstimateSurface::factory()->for($room, 'area')->create(['production_rate_id' => $rate->id, 'paint_product_id' => $paint->id, 'prep_hours' => '0.75']);
    EstimateSurface::factory()->for($room, 'area')->create(['scope_status' => 'optional']);
    EstimateSurface::factory()->for($room, 'area')->create(['scope_status' => 'archived']);
    $this->option->forceFill(['quickbooks_synced_at' => now(), 'quickbooks_estimate_id' => '37'])->save();
    $priced = app(EstimatePricing::class)->price($this->estimate, $this->option);

    $this->duplicate->handle($this->estimate, $this->option, $room->scopeKey(), $this->rep, $this->option->scopeVersion());

    $option = $this->estimate->options()->sole();
    $copy = $option->areas->last();
    $walls = $copy->surfaces->first();
    $fields = ['production_rate_id', 'paint_product_id', 'rate', 'paint', 'coats', 'quantity', 'prep_hours'];
    expect(Estimate::query()->count())->toBe(1)
        ->and($option->areas)->toHaveCount(2)
        ->and($copy->id)->not->toBe($room->id)
        ->and($copy->surfaces->pluck('scope_status')->all())->toBe(['included', 'optional'])
        ->and($walls->id)->not->toBe($wall->id)
        ->and($walls->only($fields))->toBe($wall->fresh()->only($fields))
        ->and($option->total_cents)->toBe(95000 + 2 * ($priced->totalCents - 95000))
        ->and($option->quickbooks_synced_at)->toBeNull()
        ->and($option->quickbooks_estimate_id)->toBe('37')
        ->and(AuditEvent::query()->where('action', AuditAction::LeadEstimateScopeChanged)->sole()->after()['work'])
        ->toEqual([$copy->scopeKey() => 'included', $walls->scopeKey() => 'included', $copy->surfaces->last()->scopeKey() => 'optional']);
});

test('duplicating a single surface or optional area preserves the parent and leaves excluded work out of totals', function () {
    $room = EstimateArea::factory()->for($this->option, 'option')->create(['scope_status' => 'optional']);
    $wall = EstimateSurface::factory()->for($room, 'area')->create();
    $this->duplicate->handle($this->estimate, $this->option, $wall->scopeKey(), $this->rep, $this->option->scopeVersion());
    expect($room->surfaces()->count())->toBe(2)->and($this->option->areas()->count())->toBe(1);

    $this->duplicate->handle($this->estimate, $this->option, $room->scopeKey(), $this->rep, $this->option->fresh()->scopeVersion());
    $option = $this->option->fresh();
    expect($option->areas->pluck('scope_status')->all())->toBe(['optional', 'optional'])
        ->and($option->areas->last()->surfaces)->toHaveCount(2)
        ->and($option->total_cents)->toBe(95000);
});

test('line items duplicate once per reviewed version without creating a separate quote', function () {
    $item = $this->option->lineItems()->sole();
    $version = $this->option->scopeVersion();
    $duplicate = fn () => $this->duplicate->handle($this->estimate, $this->option, $item->scopeKey(), $this->rep, $version);
    $duplicate();

    expect($duplicate)->toThrow(ValidationException::class)
        ->and($this->estimate->options()->sole()->total_cents)->toBe(190000)
        ->and($this->option->lineItems()->count())->toBe(2);
});

test('archived work, foreign rows and unauthorized staff cannot be used to create copies', function () {
    $room = EstimateArea::factory()->for($this->option, 'option')->create(['scope_status' => 'archived']);
    $wall = EstimateSurface::factory()->for($room, 'area')->create();
    $other = estimateFor($this->estimate->lead, $this->rep)->options->sole();
    $outsider = User::factory()->withRoleAt(Role::LocationManager, Location::factory()->create())->create();
    $version = $this->option->scopeVersion();
    $duplicate = fn (string $key) => $this->duplicate->handle($this->estimate, $this->option, $key, $this->rep, $version);

    expect(fn () => $duplicate($room->scopeKey()))->toThrow(ValidationException::class)
        ->and(fn () => $duplicate($wall->scopeKey()))->toThrow(ValidationException::class)
        ->and(fn () => $duplicate($other->lineItems->sole()->scopeKey()))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->duplicate->handle($this->estimate, $other, $other->lineItems->sole()->scopeKey(), $this->rep, $other->scopeVersion()))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->duplicate->handle($this->estimate, $this->option, $this->option->lineItems->sole()->scopeKey(), $outsider, $version))->toThrow(AuthorizationException::class)
        ->and($this->option->fresh()->scopeVersion())->toBe($version)
        ->and(AuditEvent::query()->where('action', AuditAction::LeadEstimateScopeChanged)->exists())->toBeFalse();
});
