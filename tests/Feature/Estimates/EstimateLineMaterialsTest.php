<?php

use App\Actions\Estimates\SaveEstimateLineItem;
use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\AuditEvent;
use App\Models\EstimateDiscount;
use App\Models\EstimateLineItem;
use App\Models\Location;
use App\Models\PaintProduct;
use App\Models\User;
use App\Support\Pricing\CustomerEstimateRows;
use App\Support\Pricing\EstimatePricing;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->travelTo('2026-10-07 14:00:00');
    $location = Location::factory()->create();
    $this->manager = User::factory()->withRoleAt(Role::LocationManager, $location)->create();
    $this->rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $lead = bookableLead($location);
    bookAppointment($lead, $this->rep, $this->manager);
    $this->estimate = estimateFor($lead->fresh(), $this->rep, []);
    $this->estimate->forceFill(['hourly_rate_cents' => 19600])->save();
    $this->option = $this->estimate->options->sole();
    $products = PaintProduct::factory()->state(['price_book_id' => $this->estimate->price_book_id]);
    $this->paint = $products->create(['name' => 'Enamel', 'price_cents' => 18700]);
    $this->primer = $products->create(['name' => 'Primer', 'price_cents' => 21900]);
    $this->rows = [
        ['paint_product_id' => (string) $this->paint->id, 'quantity' => '.5'],
        ['paint_product_id' => $this->primer->id, 'quantity' => '0.50', 'unit_price' => ''],
    ];
    $this->save = fn (array $fields = [], ?EstimateLineItem $item = null, ?User $actor = null): EstimateLineItem => app(SaveEstimateLineItem::class)->handle($this->estimate, $this->option, $item,
        $fields + ['name' => 'Doors', 'pricing' => 'hours', 'hours' => '1', 'materials' => $this->rows],
        $actor ?? $this->rep);
});

test('one hour at $196 plus two half gallons at $187 and $219 makes one $399 line', function () {
    $item = ($this->save)()->fresh();
    $option = $this->option->fresh();
    $price = app(EstimatePricing::class)->price($this->estimate, $option);
    expect($item->materials)->toEqual([
        ['paint_product_id' => $this->paint->id, 'name' => 'Enamel', 'quantity' => '0.5', 'unit_price_cents' => 18700],
        ['paint_product_id' => $this->primer->id, 'name' => 'Primer', 'quantity' => '0.5', 'unit_price_cents' => 21900],
    ])->and($price->hours)->toBe(1.0)
        ->and($price->lineItemsCents)->toBe(39900)
        ->and($price->materialsCents)->toBe(0)
        ->and($option->total_cents)->toBe(39900)
        ->and(CustomerEstimateRows::for($option, $price)['included'])->toBe([
            ['key' => $item->scopeKey(), 'title' => 'Doors', 'description' => null, 'cents' => 39900],
        ]);
});

test('a quantity line combines fractional prices before rounding and applies materials only once', function () {
    ($this->save)(['pricing' => 'quantity', 'quantity' => '2', 'price_each' => '0.25', 'hours_each' => '1',
        'scope_status' => 'optional', 'materials' => [$this->rows[0]]]);
    $price = app(EstimatePricing::class)->price($this->estimate, $this->option->fresh());
    expect($price->lineItems[0]->priceCents)->toBe(9400)
        ->and($price->optionalCents)->toBe(9400)
        ->and($price->totalCents)->toBe(0)
        ->and($price->hours)->toBe(0.0);
});

test('a fixed price includes fractional cents before the whole dollar ceiling, discount and tax', function () {
    $this->estimate->forceFill(['tax_percent' => '10'])->save();
    EstimateDiscount::factory()->create(['estimate_id' => $this->estimate->id, 'value' => '5']);
    ($this->save)(['pricing' => 'price', 'price' => '99', 'materials' => [
        ['paint_product_id' => $this->paint->id, 'quantity' => '.01', 'unit_price' => '0.01'],
    ]], null, $this->manager);
    $price = app(EstimatePricing::class)->price($this->estimate, $this->option->fresh());
    expect($price->subtotalCents)->toBe(10000)
        ->and($price->discountCents)->toBe(500)
        ->and($price->taxCents)->toBe(950)
        ->and($this->option->fresh()->total_cents)->toBe(10450);
});

test('editing keeps a negotiated price and a retired product snapshot through reordering until removal', function () {
    $rows = $this->rows;
    $rows[0]['unit_price'] = '111.05';
    $item = ($this->save)(['materials' => $rows], null, $this->manager);
    $this->paint->forceFill(['is_active' => false, 'price_cents' => 800, 'name' => 'Updated'])->save();
    $rows[0]['unit_price'] = '';
    $rows[0]['quantity'] = '2';
    $edited = ($this->save)(['materials' => array_reverse($rows)], $item)->fresh();
    $audit = AuditEvent::query()->where('action', AuditAction::LeadEstimateScopeChanged)->latest('id')->firstOrFail();
    expect($edited->materials[1])->toEqual(['paint_product_id' => $this->paint->id, 'name' => 'Enamel',
        'quantity' => '2', 'unit_price_cents' => 11105])
        ->and($audit->before()['materials'])->toEqual($item->materials)
        ->and($audit->after()['materials'])->toEqual($edited->materials)
        ->and($this->option->fresh()->total_cents)->toBe(52800);

    expect(fn () => ($this->save)(['materials' => [...$rows, $rows[0]]], $edited))->toThrow(ValidationException::class);
    expect(($this->save)(['materials' => []], $edited)->fresh()->materials)->toBeNull()
        ->and($this->option->fresh()->total_cents)->toBe(19600);
});

test('a rep cannot change the catalog price or replace a saved override with the catalog price', function () {
    $rows = $this->rows;
    $rows[0]['unit_price'] = '0';
    expect(fn () => ($this->save)(['materials' => $rows]))->toThrow(ValidationException::class, 'Only a manager can change the material unit price.');
    $item = ($this->save)(['materials' => $rows], null, $this->manager);
    $rows[0]['unit_price'] = '187';
    expect(fn () => ($this->save)(['materials' => $rows], $item))->toThrow(ValidationException::class)
        ->and($item->fresh()->materials[0]['unit_price_cents'])->toBe(0);
});

test('invalid rows and unavailable products leave the entire line and total untouched', function () {
    $item = ($this->save)(['materials' => [$this->rows[0]]]);
    $foreign = PaintProduct::factory()->create();
    $wrongType = PaintProduct::factory()->create(['price_book_id' => $this->estimate->price_book_id, 'estimate_types' => []]);
    $this->primer->forceFill(['is_active' => false])->save();
    foreach ([
        ['quantity' => ''], ['quantity' => '-1'], ['quantity' => '1.111'], ['unit_price' => '-1'],
        ['name' => 'Forged'], ['unit_price_cents' => 0], ['paint_product_id' => $foreign->id],
        ['paint_product_id' => $wrongType->id], ['paint_product_id' => $this->primer->id],
    ] as $invalid) {
        expect(fn () => ($this->save)(['name' => 'Changed', 'materials' => [$invalid + $this->rows[0]]], $item, $this->manager))
            ->toThrow(ValidationException::class);
    }
    expect($item->fresh()->name)->toBe('Doors')
        ->and($this->option->fresh()->total_cents)->toBe(29000);
});

test('a null materials column keeps old emailed versions valid while any row changes the version', function () {
    ($this->save)(['pricing' => 'price', 'price' => '15.90', 'materials' => []]);
    $option = $this->option->fresh();
    $version = $option->scopeVersion();
    $item = $option->lineItems->sole();
    unset($item->materials);
    expect($option->scopeVersion())->toBe($version);
    $item->materials = [EstimateLineItem::materialSnapshot($this->paint, '0')];
    expect($option->scopeVersion())->not->toBe($version);
});
