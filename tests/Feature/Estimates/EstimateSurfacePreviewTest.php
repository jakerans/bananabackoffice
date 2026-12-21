<?php

use App\Actions\Estimates\RepriceEstimate;
use App\Actions\Proposals\RecordProposalResult;
use App\Enums\RateMeasure;
use App\Enums\Role;
use App\Models\EstimateSurface;
use App\Models\Location;
use App\Models\PaintProduct;
use App\Models\ProductionRate;
use App\Models\Project;
use App\Models\RateCategory;
use App\Models\User;
use App\Support\Pricing\EstimateText;
use App\Support\Projects\WorkFromEstimate;
use App\Support\Queue\CallingHours;
use Livewire\Livewire;

beforeEach(function () {
    $location = Location::factory()->create();
    $this->location = $location;
    $manager = User::factory()->withRoleAt(Role::LocationManager, $location)->create();
    $this->rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $lead = bookableLead($location);
    bookAppointment($lead, $this->rep, $manager);
    $this->lead = $lead->fresh();
    $this->estimate = estimateFor($this->lead, $this->rep);
    $book = ['price_book_id' => $this->estimate->price_book_id];
    $this->category = RateCategory::factory()->create($book);
    $this->paint = PaintProduct::factory()->create($book + ['price_cents' => 2500, 'coverage_area' => '320']);
    $this->walls = ProductionRate::query()->sole();
    $this->walls->forceFill(['rate_category_id' => $this->category->id, 'value_2' => '80', 'paint_product_id' => $this->paint->id])->save();
    $this->page = Livewire::actingAs($this->rep)->test('pages::leads.estimate', ['lead' => $this->lead, 'estimate' => $this->estimate])
        ->call('newArea')->set('areaForm.name', 'Library')->set('areaForm.shape', 'room')
        ->set('areaForm.width', '10')->set('areaForm.length', '10')->set('areaForm.height', '8')
        ->call('stageRoomDetails')->assertHasNoErrors();
});

test('substrate previews use draft measurements and retain the saved price after a book update', function () {
    $this->page->call('selectSurfaceRate', $this->walls->id)
        ->call('editRoomSurface', 0)
        ->set('surfaceForm.prep_hours', '0.5')
        ->assertHasNoErrors()
        ->assertSeeHtml('data-test="surface-price">225.00</output>')
        ->assertSee('With products $225.00 + $50.00 = $275.00');

    $preview = $this->page->get('surfacePreview');
    expect($preview->amount)->toBe(320.0)
        ->and($preview->hours)->toBe(4.0)
        ->and($preview->gallons)->toBe(2.0)
        ->and($preview->totalCents())->toBe(27500)
        ->and(EstimateSurface::query()->count())->toBe(0);

    $this->page->call('stageRoomSurface')->call('commitRoom')->assertHasNoErrors();
    $surface = EstimateSurface::query()->sole();
    $this->walls->forceFill(['value_2' => '40'])->save();
    $this->paint->forceFill(['price_cents' => 5000])->save();
    $this->page->call('editSurface', $surface->id);
    expect($this->page->get('surfacePreview')->totalCents())->toBe($preview->totalCents());

    $this->page->set('surfaceForm.paint_product_id', '')->set('surfaceForm.prep_hours', '1');
    expect($this->page->get('surfacePreview')->totalCents())->toBe(25000)
        ->and($surface->fresh()->paint_product_id)->toBe($this->paint->id)
        ->and($surface->fresh()->prep_hours)->toBe('0.50');
});

test('direct rate selection finds its category and incomplete input clears the previous price', function () {
    $doors = ProductionRate::factory()->create([
        'price_book_id' => $this->estimate->price_book_id, 'rate_category_id' => $this->category->id,
        'measure' => RateMeasure::Count, 'uses_coats' => false, 'value_1' => '0.5',
    ]);
    $this->page->call('selectSurfaceRate', $doors->id)
        ->assertSet('surfaceForm.category_id', (string) $this->category->id)
        ->set('surfaceForm.quantity', '4');
    expect($this->page->get('surfacePreview')->totalCents())->toBe(10000);
    $this->page->set('surfaceForm.quantity', '')->assertHasNoErrors();
    expect($this->page->get('surfacePreview'))->toBeNull();
    $this->page->call('stageRoomSurface')->assertHasErrors('surfaceForm.quantity')->assertSet('roomRows', []);
});

test('the rep can customize labels and crew instructions while keeping pricing and private details separate', function () {
    $this->page->call('selectSurfaceRate', $this->walls->id)->call('editRoomSurface', 0)
        ->set('surfaceForm.details.internal_label', 'Spray on second pass')
        ->set('surfaceForm.details.client_label', 'Refresh library walls')
        ->set('surfaceForm.details.color', 'Crew shade 27')
        ->set('surfaceForm.details.crew_note', EstimateText::PREFIX.'<b>Mask shelves</b>')
        ->call('stageRoomSurface')->assertHasNoErrors()
        ->call('commitRoom')->assertHasNoErrors();

    $this->walls->forceFill(['value_2' => '40'])->save();
    app(RepriceEstimate::class)->handle($this->estimate->refresh(), $this->rep);
    $surface = EstimateSurface::query()->sole();
    expect($surface->rateSnapshot()->valueFor(2))->toBe(40.0)
        ->and($surface->rate['name'])->toBe($this->walls->name)
        ->and($surface->rateSnapshot()->name)->toBe('Spray on second pass')
        ->and($surface->homeownerLabel())->toContain('Refresh library walls')
        ->and($this->walls->fresh()->customer_label)->toBeNull();

    $this->page->call('editSurface', $surface->id)
        ->assertSet('surfaceForm.details.client_label', 'Refresh library walls')
        ->set('tab', 'work-order')->assertSee('Crew shade 27')->assertSeeHtml('<b>Mask shelves</b>');
    $this->actingAs($this->rep)->get(route('leads.estimate.present', [$this->lead, $this->estimate]))
        ->assertOk()->assertSee('Refresh library walls')
        ->assertDontSee('Mask shelves')->assertDontSee('Crew shade 27')->assertDontSee('Spray on second pass');

    $this->travelTo(now()->timezone(CallingHours::timezoneFor($this->location))->addDay()->setTime(15, 30));
    runAppointment($this->lead, $this->rep);
    $proposal = presentEstimate($this->estimate->refresh(), $this->rep);
    app(RecordProposalResult::class)->handle($this->lead->fresh(), $proposal, 'sold', ['optionId' => $this->estimate->options()->sole()->id], $this->rep);
    $project = Project::query()->where('lead_id', $this->lead->id)->sole();
    expect(WorkFromEstimate::for($project)->crewNote)->toContain('Crew shade 27', 'Mask shelves')->not->toContain('<b>');
});

test('a substrate cannot change price book settings through details or bypass crew note limits', function () {
    $this->page->call('selectSurfaceRate', $this->walls->id)->call('editRoomSurface', 0)
        ->set('surfaceForm.details', ['hourly_rate_cents' => 10, 'values' => ['1']])
        ->call('stageRoomSurface')->assertHasErrors('surfaceForm.details')
        ->set('surfaceForm.details', ['crew_note' => str_repeat('x', 501)])
        ->call('stageRoomSurface')->assertHasErrors('surfaceForm.details.crew_note')
        ->call('cancelRoom')->assertSet('roomRows', []);
    expect(EstimateSurface::query()->exists())->toBeFalse();
});
