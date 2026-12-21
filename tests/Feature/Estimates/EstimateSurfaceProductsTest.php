<?php

use App\Actions\Estimates\ApplyEstimateTemplate;
use App\Actions\Estimates\RepriceEstimate;
use App\Actions\Estimates\SaveEstimateArea;
use App\Actions\Estimates\SaveEstimateSurface;
use App\Actions\Estimates\SaveEstimateTemplate;
use App\Actions\Estimates\SwapEstimateProducts;
use App\Enums\AuditAction;
use App\Enums\RateMeasure;
use App\Enums\Role;
use App\Models\AuditEvent;
use App\Models\EstimateSurface;
use App\Models\EstimateTemplate;
use App\Models\Location;
use App\Models\PaintProduct;
use App\Models\ProductionRate;
use App\Models\User;
use App\Support\Agreements\AgreementDetails;
use App\Support\Pricing\CustomerEstimateRows;
use App\Support\Pricing\EstimatePricing;
use App\Support\Pricing\EstimateText;
use App\Support\Projects\EstimateWorkOrder;
use App\Support\Projects\HandoffDraft;
use App\Support\Projects\WorkFromEstimate;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $location = Location::factory()->create();
    $this->manager = User::factory()->withRoleAt(Role::LocationManager, $location)->create();
    $this->rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $lead = bookableLead($location);
    bookAppointment($lead, $this->rep, $this->manager);
    $this->lead = $lead->fresh();
    $this->estimate = estimateFor($this->lead, $this->rep, []);
    $this->params = ['lead' => $this->lead, 'estimate' => $this->estimate];
    $this->option = $this->estimate->options->sole();
    $this->room = app(SaveEstimateArea::class)->handle($this->estimate, $this->option, null, [
        'name' => 'Library', 'shape' => 'room', 'width' => '10', 'length' => '10', 'height' => '8',
    ], $this->rep);
    $book = ['price_book_id' => $this->estimate->price_book_id, 'coverage_each' => '0.25'];
    $this->enamel = PaintProduct::factory()->create($book + ['name' => 'Enamel', 'price_cents' => 18700]);
    $this->primer = PaintProduct::factory()->create($book + ['name' => 'Primer', 'price_cents' => 21900]);
    $this->rate = ProductionRate::query()->sole();
    $this->rate->forceFill(['name' => 'Internal roll', 'customer_label' => 'Paint doors', 'measure' => RateMeasure::Count,
        'uses_coats' => false, 'value_1' => '0.5', 'paint_product_id' => $this->enamel->id])->save();
    $this->input = [
        'production_rate_id' => $this->rate->id, 'quantity' => '2', 'paint_product_id' => $this->enamel->id,
        'additional_products' => [['paint_product_id' => $this->primer->id, 'color' => 'Crew shade']],
    ];
    $this->create = fn (array $fields = []) => app(SaveEstimateSurface::class)->handle($this->estimate, $this->room, null, $fields + $this->input, $this->rep);
    $this->pricing = fn () => app(EstimatePricing::class)->price($this->estimate, $this->option->fresh());
});

test('adding, moving and removing products stages per-product coverage and rounded cost until the room is saved', function () {
    $editor = Livewire::actingAs($this->rep)->test('pages::leads.estimate', $this->params)
        ->call('editArea', $this->room->id)->call('addRoomSurface')->call('selectSurfaceRate', $this->rate->id)
        ->set('surfaceForm.quantity', '2')->call('stageRoomSurface')
        ->call('editRoomSurface', 0)->assertSee('Select Product')
        ->call('chooseSurfaceProduct', $this->primer->id, null)
        ->set('surfaceForm.additional_products.0.color', 'Blue')->assertSeeHtml('data-test="surface-product-1"');
    $preview = $editor->get('surfacePreview');
    expect(array_column($preview->products, 'cents'))->toBe([9400, 11000])
        ->and($preview->materialsCents)->toBe(20400)
        ->and($preview->totalCents())->toBe(25400)
        ->and($preview->gallons)->toBe(1.0);
    $editor->call('moveSurfaceProduct', 1, 0)->assertSet('surfaceForm.details.color', 'Blue')
        ->call('stageRoomSurface')->assertHasNoErrors();
    expect(EstimateSurface::query()->count())->toBe(0);

    $editor->call('commitRoom')->assertHasNoErrors();
    $surface = EstimateSurface::query()->sole();
    $order = EstimateWorkOrder::fromPricing(($this->pricing)());
    expect($surface->paint_product_id)->toBe($this->primer->id)
        ->and($surface->crewInstructions())->toContain('Primer: Blue')
        ->and($order->products)->toBe(['Primer' => 0.5, 'Enamel' => 0.5])
        ->and($order->hours)->toBe(1.0)
        ->and($this->option->fresh()->total_cents)->toBe(25400);

    $editor->call('editArea', $this->room->id)->call('editRoomSurface', 0)
        ->call('removeSurfaceProduct', 0)->assertSet('surfaceForm.paint_product_id', (string) $this->enamel->id)
        ->call('stageRoomSurface')->call('cancelRoom');
    expect($surface->fresh()->productRows())->toHaveCount(2);
    $editor->call('editSurface', $surface->id)->call('removeSurfaceProduct', 0)->call('saveSurface')->assertHasNoErrors();
    expect($surface->fresh()->productRows())->toHaveCount(1)
        ->and($surface->fresh()->crewInstructions())->toBeNull()
        ->and($this->option->fresh()->total_cents)->toBe(14400);
});

test('advanced choices project customer scope separately from crew quantities and pricing', function () {
    $surface = ($this->create)(['prep_hours' => '0.5', 'visibility' => [
        'hide_quantity_from_customer' => false, 'hide_quantity_from_crew' => true, 'show_product' => true,
        'show_price' => true, 'show_prep_hours' => true, 'show_coats' => false,
    ]]);
    $priced = ($this->pricing)();
    $room = $this->room->fresh('surfaces');
    $customer = CustomerEstimateRows::for($this->option->fresh(), $priced)['included'][0];
    expect($customer['description'])->toContain('Paint doors', '2 each', 'Prep 0.5 hr', 'Enamel', 'Primer', '$279.00')
        ->not->toContain('Crew shade', 'Internal roll', '$187', '$219')
        ->and($room->includedWork(true, $priced->areas[0]))->toContain($customer['description']);
    $crew = EstimateWorkOrder::fromPricing($priced);
    expect($crew->areas[0]['rows'][0]['detail'])->toBeNull()
        ->and($crew->substrates[0]['rows'][0]['detail'])->toBeNull();
    $signed = ['areas' => ['Library'], 'area_work' => [$room->includedWork(true, $priced->areas[0])]];
    expect(HandoffDraft::signedScope($signed, workOrder: true))->toContain('Paint doors');
    $signed = app(AgreementDetails::class)->for($this->lead, $this->estimate, $this->option->fresh(), null);
    expect($signed['crew_area_work'])->toBe([$room->crewAgreementWork($priced->areas[0])]);
    expect(HandoffDraft::signedScope($signed, workOrder: true))->not->toContain('2 each', '$279.00')
        ->and(HandoffDraft::signedScope($signed))->toContain('2 each', '$279.00');

    Livewire::actingAs($this->rep)->test('pages::leads.estimate', $this->params)->call('editSurface', $surface->id)
        ->set('surfaceForm.visibility.hide_from_customer', true)->call('saveSurface')->assertHasNoErrors();
    $customer = CustomerEstimateRows::for($this->option->fresh(), ($this->pricing)())['included'][0];
    expect($customer['description'])->toBe('')
        ->and($customer['cents'])->toBe(27900)
        ->and($this->room->fresh()->includedWork(true))->toBe('Library')
        ->and(WorkFromEstimate::crewNotes($this->estimate, $this->option->fresh()))->toContain('Internal roll')->not->toContain('2 each', '$279.00');
});

test('a manager can audit a custom substrate rate and a rep cannot set, replace or clear it', function () {
    $surface = ($this->create)();
    $page = fn (User $actor) => Livewire::actingAs($actor)->test('pages::leads.estimate', $this->params)
        ->call('editArea', $this->room->id)->call('editRoomSurface', 0);
    $page($this->rep)->set('surfaceForm.use_custom_hourly_rate', true)->set('surfaceForm.custom_hourly_rate', '85')
        ->call('stageRoomSurface')->assertHasErrors('surfaceForm.custom_hourly_rate');
    $page($this->manager)->set('surfaceForm.use_custom_hourly_rate', true)->set('surfaceForm.custom_hourly_rate', '0')
        ->call('stageRoomSurface')->assertHasErrors('surfaceForm.custom_hourly_rate')
        ->set('surfaceForm.custom_hourly_rate', '85')->call('stageRoomSurface')->call('commitRoom')->assertHasNoErrors();
    expect($this->option->fresh()->total_cents)->toBe(28900)
        ->and($this->estimate->fresh()->hourly_rate_cents)->toBe(5000)
        ->and(AuditEvent::query()->where('action', AuditAction::LeadEstimateHourlyRateChanged)->sole()->after())
        ->toMatchArray(['surface' => $surface->id, 'hourly_rate' => '$85']);
    $page($this->rep)->set('surfaceForm.custom_hourly_rate', '20')
        ->call('stageRoomSurface')->assertHasErrors('surfaceForm.custom_hourly_rate')
        ->set('surfaceForm.use_custom_hourly_rate', false)->call('stageRoomSurface')->assertHasErrors('surfaceForm.custom_hourly_rate');
    $page($this->rep)->set('surfaceForm.quantity', '4')->call('stageRoomSurface')->call('commitRoom')->assertHasNoErrors();
    expect($surface->fresh()->rateSnapshot()->hourlyRateCents)->toBe(8500);
    Livewire::actingAs($this->manager)->test('pages::leads.estimate', $this->params)->call('editSurface', $surface->id)
        ->set('surfaceForm.use_custom_hourly_rate', false)->call('saveSurface')->assertHasNoErrors();
    expect($surface->fresh()->rateSnapshot()->hourlyRateCents)->toBeNull();
});

test('swaps use original products for every slot and repricing refreshes every coverage and price', function () {
    $surface = ($this->create)();
    $replacement = fn (PaintProduct $paint): array => [
        'replacement' => $paint->id, 'surfaces' => [$surface->id], 'version' => SwapEstimateProducts::productVersion($paint),
    ];
    $swaps = [$this->enamel->id => $replacement($this->primer), $this->primer->id => $replacement($this->enamel)];
    app(SwapEstimateProducts::class)->handle($this->estimate, $this->option->id, $swaps, $this->option->fresh()->scopeVersion(), $this->rep);
    expect(array_column($surface->fresh()->productRows(), 'paint_product_id'))->toBe([$this->primer->id, $this->enamel->id]);
    $this->enamel->forceFill(['price_cents' => 4000, 'coverage_each' => '0.5'])->save();
    expect(($this->pricing)()->totalCents)->toBe(25400);
    app(RepriceEstimate::class)->handle($this->estimate, $this->rep);
    expect(($this->pricing)()->totalCents)->toBe(20000)
        ->and($surface->fresh()->crewInstructions())->toContain('Enamel: Crew shade');
});

test('templates keep product references and display choices but no colors, private notes or custom prices', function () {
    $surface = ($this->create)(['visibility' => ['show_product' => true], 'details' => ['crew_note' => 'Keep private']]);
    app(SaveEstimateSurface::class)->handle($this->estimate, $this->room, $surface,
        $this->input + ['use_custom_hourly_rate' => true, 'custom_hourly_rate' => '85'], $this->manager);
    $template = app(SaveEstimateTemplate::class)->handle($this->estimate, $this->option->id, $this->option->fresh()->scopeVersion(), 'Doors', $this->rep);
    expect(json_encode($template->scope))->not->toContain('Crew shade', 'Keep private', 'price_cents', 'custom_hourly');
    $apply = fn () => app(ApplyEstimateTemplate::class)->handle($this->estimate, $this->option->id, $this->option->fresh()->scopeVersion(), $template->selection(), $this->rep);
    $this->primer->forceFill(['is_active' => false])->save();
    expect($apply)->toThrow(ValidationException::class);
    $this->primer->forceFill(['is_active' => true, 'price_cents' => 4000])->save();
    $apply();
    $copy = $this->option->fresh()->includedAreas()->sole()->surfaces->sole();
    expect($copy->productRows())->toHaveCount(2)
        ->and($copy->visibility()['show_product'])->toBeTrue()
        ->and($copy->crewInstructions())->toBeNull()
        ->and(($this->pricing)()->totalCents)->toBe(16400);
});

test('untrusted rows cannot supply pricing, use a foreign book or commit after a product changes', function () {
    $other = PaintProduct::factory()->create();
    $bad = fn (array $fields) => ($this->create)(['additional_products' => [$fields]]);
    expect(fn () => $bad(['paint_product_id' => $other->id]))->toThrow(ValidationException::class)
        ->and(fn () => $bad(['paint_product_id' => $this->primer->id, 'price_cents' => 0]))->toThrow(ValidationException::class);
    $surface = ($this->create)(['additional_products' => []]);
    $editor = Livewire::actingAs($this->rep)->test('pages::leads.estimate', $this->params)->call('editArea', $this->room->id)
        ->call('editRoomSurface', 0)->call('chooseSurfaceProduct', $this->primer->id, null)->call('stageRoomSurface');
    $this->primer->forceFill(['price_cents' => 10])->save();
    $editor->call('commitRoom')->assertHasErrors('room');
    expect($surface->fresh()->productRows())->toHaveCount(1);
});

test('rich substrate descriptions follow the selected view without altering room, rate or private notes', function () {
    $this->rate->forceFill(['notes' => 'Rate only'])->save();
    $this->room->forceFill(['description' => 'Separate room description'])->save();
    $surface = ($this->create)();
    $area = EstimateText::PREFIX.'<b>Mask hardware</b>';
    $substrate = EstimateText::PREFIX.'<u>Use enamel</u>';

    $editor = Livewire::actingAs($this->rep)->test('pages::leads.estimate', $this->params)
        ->call('editArea', $this->room->id)->call('editRoomSurface', 0)
        ->assertSeeHtml('data-test="rich-surfaceForm.details.area_description"')
        ->assertSeeHtml('data-test="rich-surfaceForm.details.substrate_description"')
        ->set('surfaceForm.details.area_description', $area.'<script>unsafe()</script>')
        ->set('surfaceForm.details.substrate_description', $substrate)
        ->set('surfaceForm.details.crew_note', EstimateText::PREFIX.'<i>Private instruction</i>')
        ->call('stageRoomSurface')->assertHasNoErrors();
    expect($surface->fresh()->viewDescription(false))->toBeNull();
    $editor->call('commitRoom')->assertHasNoErrors()
        ->assertSeeHtml('<b>Mask hardware</b>')->assertDontSeeHtml('<u>Use enamel</u>')
        ->set('bySubstrate', true)->assertSeeHtml('<u>Use enamel</u>')->assertDontSeeHtml('<b>Mask hardware</b>')
        ->call('editSurface', $surface->id)
        ->assertSet('surfaceForm.details.area_description', $area)
        ->assertSet('surfaceForm.details.substrate_description', $substrate)
        ->set('tab', 'work-order')->assertSeeHtml('<i>Private instruction</i>')
        ->assertSeeHtml('<b>Mask hardware</b>')->assertSeeHtml('<u>Use enamel</u>');

    $this->actingAs($this->rep)->get(route('leads.estimate.present', [$this->lead, $this->estimate]))
        ->assertOk()->assertSeeHtml('<b>Mask hardware</b>')->assertSee('Separate room description')
        ->assertDontSee('Use enamel')->assertDontSee('Private instruction')->assertDontSee('Rate only')->assertDontSee('unsafe()');
    $crew = EstimateWorkOrder::fromPricing(($this->pricing)());
    expect($crew->areas[0]['rows'][0]['description'])->toBe($area)
        ->and($crew->substrates[0]['rows'][0]['description'])->toBe($substrate)
        ->and($this->rate->fresh()->notes)->toBe('Rate only')
        ->and($this->room->fresh()->includedWork(true))->toContain('Mask hardware', 'Separate room description')
        ->not->toContain('<b>', 'Use enamel', 'Private instruction', 'Rate only');

    $surface->refresh()->forceFill(['scope_status' => 'added'])->save();
    $separate = CustomerEstimateRows::for($this->option->fresh(), ($this->pricing)())['added'][0];
    expect($separate['description'])->toContain('<u>Use enamel</u>')->not->toContain('Mask hardware', 'Private instruction')
        ->and($this->room->fresh()->includedWork(true))->toContain('Use enamel')->not->toContain('Mask hardware');

    $surface->forceFill(['rate' => ['visibility' => ['hide_from_customer' => true]] + $surface->rate])->save();
    $hidden = CustomerEstimateRows::for($this->option->fresh(), ($this->pricing)())['added'][0];
    expect($hidden['description'])->toBe('Separate room description')
        ->and($this->room->fresh()->includedWork(true))->not->toContain('Mask hardware', 'Use enamel', 'Private instruction')
        ->and(WorkFromEstimate::crewNotes($this->estimate, $this->option->fresh()))->toContain('Use enamel', 'Private instruction')->not->toContain('<u>')
        ->and(EstimateWorkOrder::fromPricing(($this->pricing)())->substrates[0]['rows'][0]['description'])->toBe($substrate);
});

test('a template only copies the individual substrate descriptions the rep reviewed', function () {
    $area = EstimateText::PREFIX.'<b>Sand before paint</b>';
    $surface = ($this->create)(['details' => [
        'area_description' => $area, 'substrate_description' => 'Specific to this customer', 'crew_note' => 'Private',
    ]]);

    Livewire::actingAs($this->rep)->test('pages::leads.estimate', $this->params)
        ->call('openSaveEstimateTemplate')->assertSee('Sand before paint')->assertSee('Specific to this customer')
        ->set('templateName', 'Doors')->set('templateDescriptions', [$surface->scopeKey().':area_description'])
        ->call('saveEstimateTemplate')->assertHasNoErrors();
    $template = EstimateTemplate::sole();
    expect($template->scope['areas'][0]['surfaces'][0]['details'])->toBe(['area_description' => $area]);

    app(ApplyEstimateTemplate::class)->handle($this->estimate, $this->option->id, $this->option->fresh()->scopeVersion(), $template->selection(), $this->rep);
    $copy = $this->option->fresh()->includedAreas()->sole()->surfaces->sole();
    expect($copy->viewDescription(false))->toBe($area)
        ->and($copy->viewDescription(true))->toBeNull()->and($copy->crewInstructions())->toBeNull();
});
