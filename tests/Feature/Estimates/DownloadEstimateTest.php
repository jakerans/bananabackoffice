<?php

use App\Actions\Estimates\SaveEstimateLineItem;
use App\Enums\Role;
use App\Models\AgreementWording;
use App\Models\EstimateArea;
use App\Models\EstimateOption;
use App\Models\EstimateSurface;
use App\Models\Location;
use App\Models\PaintProduct;
use App\Models\User;
use App\Support\Pricing\PaintSnapshot;
use Illuminate\Support\Facades\View;
use Illuminate\View\View as BladeView;

beforeEach(function () {
    $this->travelTo('2026-10-07 14:00:00');
    $location = Location::factory()->create();
    $manager = User::factory()->withRoleAt(Role::LocationManager, $location)->create();
    $this->rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $this->lead = bookableLead($location);
    bookAppointment($this->lead, $this->rep, $manager);
    $this->estimate = estimateFor($this->lead->fresh(), $this->rep, ['Interior' => '1009']);
    $this->option = $this->estimate->options->sole();
    $this->downloadUrl = fn (string $document): string => route('leads.estimate.download', [$this->lead, $this->estimate, $this->option, $document]);
});

test('estimate downloads render only the work and notes intended for that recipient', function (string $document) {
    $this->estimate->forceFill(['internal_notes' => 'Never export', 'crew_note' => 'Crew entrance'])->save();
    $room = EstimateArea::factory()->for($this->option, 'option')->create(['name' => 'Bedroom', 'crew_note' => 'Move desk']);
    $walls = EstimateSurface::factory()->for($room, 'area')->create();
    $walls->forceFill([
        'rate' => $walls->rate + ['visibility' => ['hide_quantity_from_crew' => true]],
        ...EstimateSurface::productAttributes([
            ...$walls->productRows(),
            ['paint_product_id' => null, 'paint' => (new PaintSnapshot('Primer', 3000, '300'))->toArray(), 'color' => 'Sandstone'],
        ]),
    ])->save();
    app(SaveEstimateLineItem::class)->handle($this->estimate, $this->option, null, [
        'name' => 'Doors', 'pricing' => 'price', 'price' => '290', 'scope_status' => 'optional', 'crew_note' => 'Unselected instructions',
    ], $this->rep);
    app(SaveEstimateLineItem::class)->handle($this->estimate, $this->option, null, [
        'name' => 'Travel fee', 'pricing' => 'price', 'price' => '15', 'hidden_on_work_order' => true, 'crew_note' => 'Hidden instructions',
    ], $this->rep);
    $paint = PaintProduct::factory()->create(['price_book_id' => $this->estimate->price_book_id, 'name' => 'Cabinet enamel', 'price_cents' => 18700]);
    app(SaveEstimateLineItem::class)->handle($this->estimate, $this->option, null, [
        'name' => 'Cabinets', 'pricing' => 'hours', 'hours' => '2',
        'materials' => [['paint_product_id' => $paint->id, 'quantity' => '0.50']],
    ], $this->rep);
    AgreementWording::factory()->create();

    View::composer('partials.estimate-pdf', function (BladeView $view) {
        $this->documentData = $view->getData();
    });
    $response = $this->actingAs($this->rep)->get(($this->downloadUrl)($document))
        ->assertOk()->assertDownload('banana-'.$document.'-'.$this->estimate->id.'-'.$this->option->id.'.pdf')
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($response->getContent())->toStartWith('%PDF-')->toContain('/Subtype /Image')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store', 'private');
    $html = view('partials.estimate-pdf', $this->documentData)->render();
    expect($html)->toContain('Bedroom', 'The work')
        ->not->toContain('Never export', 'Unselected instructions', 'Hidden instructions');

    if ($document === 'estimate') {
        expect($html)->toContain('Doors', '$290.00', 'Travel fee', '$1,009.00', 'Not included in your total.', 'PAYMENT TERMS', 'Customer Signature', 'Estimator Signature')
            ->not->toContain('Crew entrance', 'Move desk', 'Sample paint', 'Primer', 'Sandstone', 'Cabinet enamel', '$187.00');
    } else {
        expect($html)->toContain('Draft', 'Crew entrance', 'Move desk', 'Sample paint', 'Primer', 'Sandstone', 'Cabinet enamel · 0.5 gal')
            ->not->toContain('416 sq ft', 'Doors', 'Travel fee', '$1,009.00', '$187.00', 'PAYMENT TERMS', 'Customer Signature');
    }
})->with(['estimate', 'work-order']);

test('estimate downloads require current authorization and an active option on this lead and estimate', function () {
    $url = ($this->downloadUrl)('estimate');
    $this->get($url)->assertRedirect();
    $this->actingAs(User::factory()->withRoleAt(Role::SalesConsultant, $this->lead->location)->create())
        ->get($url)->assertForbidden();
    $this->actingAs($this->rep);
    $this->get(($this->downloadUrl)('unknown'))->assertNotFound();
    $other = EstimateOption::factory()->create();
    $this->get(route('leads.estimate.download', [$this->lead, $this->estimate, $other, 'work-order']))->assertNotFound();
    $this->get(route('leads.estimate.download', [$this->lead, $other->estimate, $other, 'estimate']))->assertNotFound();
    $this->estimate->forceFill(['archived_at' => now()])->save();
    $this->get($url)->assertNotFound();
});
