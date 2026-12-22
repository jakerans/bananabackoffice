<?php

use App\Actions\Agreements\SignEmailedEstimate;
use App\Actions\Estimates\ChangeEstimateClosets;
use App\Actions\Estimates\EmailEstimate;
use App\Actions\Estimates\SaveEstimateArea;
use App\Actions\Estimates\SaveEstimateLineItem;
use App\Actions\Estimates\SaveEstimateSurface;
use App\Actions\Estimates\SaveEstimateTemplate;
use App\Actions\Estimates\StartEstimate;
use App\Enums\EstimateType;
use App\Enums\RateCalculation;
use App\Enums\RateMeasure;
use App\Enums\Role;
use App\Models\AgreementWording;
use App\Models\AreaTemplate;
use App\Models\Estimate;
use App\Models\LineItemTemplate;
use App\Models\Location;
use App\Models\PaintProduct;
use App\Models\PriceBook;
use App\Models\ProductionRate;
use App\Models\User;
use App\Support\Pricing\EstimatePricing;
use Livewire\Drawer\Utils;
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

test('a two-room template keeps the rounded quote through delivery, trial doors, reload and signing', function (bool $includeDoors, int $total) {
    config([
        'mail.customers.enabled' => true,
        'mail.customers.to_anyone' => false,
        'mail.customers.test_domains' => ['example.org'],
        'mail.mailers.customers.transport' => 'array',
    ]);
    $this->lead->forceFill(['inquiry_email' => 'homeowner@example.org'])->save();
    AgreementWording::factory()->create();
    $this->book->forceFill(['hourly_rate_cents' => 17800])->save();
    $walls = ProductionRate::sole();
    $walls->forceFill(['value_1' => '160'])->save();
    $doors = ProductionRate::factory()->create([
        'price_book_id' => $this->book->id, 'measure' => RateMeasure::Count,
        'calculation' => RateCalculation::HoursPerUnit, 'value_1' => '0.5',
    ]);
    $paint = PaintProduct::factory()->create([
        'price_book_id' => $this->book->id, 'price_cents' => 18700, 'coverage_area' => '200', 'coverage_each' => '0.25',
    ]);
    $type = EstimateType::ResidentialInterior->value;
    $source = app(StartEstimate::class)->handle($this->lead, $type, $this->rep);
    $original = $source->options->sole();
    foreach (['Bedroom' => ['12', '12'], 'Hall' => ['5', '15']] as $name => [$width, $length]) {
        $room = app(SaveEstimateArea::class)->handle($source, $original, null, [
            'name' => $name, 'shape' => 'room', 'width' => $width, 'length' => $length, 'height' => '8',
        ], $this->rep);
        app(SaveEstimateSurface::class)->handle($source, $room, null, [
            'production_rate_id' => $walls->id, 'paint_product_id' => $paint->id, 'coats' => 1,
        ], $this->rep);
        if ($name === 'Bedroom') {
            app(SaveEstimateSurface::class)->handle($source, $room, null, [
                'production_rate_id' => $doors->id, 'paint_product_id' => $paint->id, 'coats' => 1,
                'quantity' => '2', 'scope_status' => 'optional',
            ], $this->rep);
        }
    }
    expect($original->refresh()->total_cents)->toBe(155000);
    $template = app(SaveEstimateTemplate::class)->handle($source, $original->id, $original->scopeVersion(), 'Bedroom and Hall', $this->rep);

    $estimate = app(StartEstimate::class)->handle($this->lead, $type, $this->rep, template: $template->selection());
    $option = $estimate->options()->sole();
    $price = app(EstimatePricing::class)->price($estimate, $option);
    expect($price->hours)->toBe(5.0)
        ->and($price->areas[0]->totalCents())->toBe(89400)
        ->and($price->areas[1]->totalCents())->toBe(65600)
        ->and($price->optionalCents)->toBe(27200)
        ->and($option->total_cents)->toBe(155000);

    $this->travelTo($this->lead->standingAppointment()->starts_at->copy()->addMinutes(15));
    runAppointment($this->lead, $this->rep);
    $delivery = app(EmailEstimate::class)->handle($estimate, $option->id, EmailEstimate::version($estimate, $option), 'Review', 'Thanks', $this->rep);
    expect($delivery->message['total'])->toBe(155000);
    $url = $delivery->customerUrl();
    $preview = $this->get($url)->assertOk()->assertSee('$1,550.00')->assertSee('$894.00')->assertSee('$656.00')->assertSee('$272.00');
    $snapshot = Utils::extractAttributeDataFromHtml($preview->getContent(), 'wire:snapshot');
    $extra = $option->areas->first()->surfaces->sole('scope_status', 'optional')->scopeKey();
    $added = sendLivewireAction($snapshot, 'chooseExtra', [$extra, true])->assertOk();
    expect($added->json('components.0.effects.html'))->toContain('$1,822.00', 'Options Added');
    $removed = sendLivewireAction(json_decode($added->json('components.0.snapshot'), true), 'chooseExtra', [$extra, false])->assertOk();
    expect($removed->json('components.0.effects.html'))->toContain('$1,550.00')->not->toContain('$1,822.00');
    $this->flushHeaders();
    $this->get($url)->assertOk()->assertSee('$1,550.00')->assertDontSee('$1,822.00');
    $this->assertGuest();
    expect($option->refresh()->selectedExtras())->toBe([])->and($option->total_cents)->toBe(155000);
    $agreement = app(SignEmailedEstimate::class)->handle(
        $delivery, $includeDoors ? [$extra] : [], 'Test Customer', true, [], null, null, $total, typed: true,
    );
    expect($agreement->total_cents)->toBe($total)
        ->and($option->refresh()->total_cents)->toBe($total)
        ->and($delivery->fresh()->message['total'])->toBe(155000);
})->with(['base only' => [false, 155000], 'with doors' => [true, 182200]]);

test('reusing a template keeps excluded closets out of the price and counts only the current closets', function () {
    $type = EstimateType::ResidentialInterior->value;
    $source = app(StartEstimate::class)->handle($this->lead, $type, $this->rep);
    $original = $source->options->sole();
    $room = app(SaveEstimateArea::class)->handle($source, $original, null, [
        'name' => 'Hall closet', 'shape' => 'room', 'width' => '2', 'length' => '2', 'height' => '8', 'is_closet' => true,
    ], $this->rep);
    app(SaveEstimateSurface::class)->handle($source, $room, null, [
        'production_rate_id' => ProductionRate::sole()->id, 'coats' => 1,
    ], $this->rep);
    $lines = app(SaveEstimateLineItem::class);
    $lines->handle($source, $original, null, ['name' => 'Hall', 'pricing' => 'price', 'price' => '100'], $this->rep);
    $lines->handle($source, $original, null, [
        'name' => 'Closet doors', 'pricing' => 'price', 'price' => '75', 'is_closet' => true,
    ], $this->rep);
    app(ChangeEstimateClosets::class)->handle($source, $original, true, $this->rep);
    $template = app(SaveEstimateTemplate::class)->handle($source, $original->id, $original->refresh()->scopeVersion(), 'Hall and closets', $this->rep);

    $estimate = app(StartEstimate::class)->handle($this->lead, $type, $this->rep, template: $template->selection());
    expect($estimate->options()->sole()->total_cents)->toBe(10000);
    $page = Livewire::actingAs($this->rep)->test('pages::leads.estimate', ['lead' => $this->lead, 'estimate' => $estimate])
        ->assertSee('Put the 2 closets back')->call('setClosetsOut', false)->assertHasNoErrors();
    expect($estimate->options()->sole()->total_cents)->toBe(22500);

    $page->call('reviewEstimateTemplate', $template->selection())->call('applyEstimateTemplate')
        ->assertHasNoErrors()->assertSee('Put the 2 closets back');
    expect($estimate->options()->sole()->total_cents)->toBe(10000);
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
