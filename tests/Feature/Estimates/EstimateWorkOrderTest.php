<?php

use App\Actions\Estimates\SaveEstimateLineItem;
use App\Actions\Estimates\SaveEstimateNote;
use App\Actions\Projects\RecordPayments;
use App\Actions\Projects\TakeProject;
use App\Actions\Proposals\RecordProposalResult;
use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\AuditEvent;
use App\Models\EstimateArea;
use App\Models\EstimateLineItem;
use App\Models\EstimateSurface;
use App\Models\Location;
use App\Models\PaintProduct;
use App\Models\Project;
use App\Models\User;
use App\Support\Pricing\EstimatePricing;
use App\Support\Projects\EstimateWorkOrder;
use App\Support\Projects\WorkFromEstimate;
use App\Support\Queue\CallingHours;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->location = Location::factory()->create();
    $this->manager = User::factory()->withRoleAt(Role::LocationManager, $this->location)->create();
    $this->rep = User::factory()->withRoleAt(Role::SalesConsultant, $this->location)->create();
    $lead = bookableLead($this->location);
    bookAppointment($lead, $this->rep, $this->manager);
    $this->lead = $lead->fresh();
    $this->estimate = estimateFor($this->lead, $this->rep);
    $this->option = $this->estimate->options->sole();
});

test('the two work order views count only included work, including prep and chosen extras', function () {
    $room = EstimateArea::factory()->for($this->option, 'option')->create(['name' => 'Bedroom']);
    EstimateSurface::factory()->for($room, 'area')->create(['prep_hours' => '0.50', 'scope_status' => 'added']);
    EstimateSurface::factory()->for($room, 'area')->create(['scope_status' => 'optional']);
    EstimateSurface::factory()->for($room, 'area')->create(['scope_status' => 'archived']);
    $extra = EstimateArea::factory()->for($this->option, 'option')->create(['name' => 'Garage', 'scope_status' => 'optional']);
    EstimateSurface::factory()->for($extra, 'area')->create();
    $this->option->lineItems()->update(['scope_status' => 'optional']);

    $work = EstimateWorkOrder::fromPricing(app(EstimatePricing::class)->price($this->estimate, $this->option));

    expect($work->hours)->toBe(3.5)
        ->and($work->products)->toBe(['Sample paint' => 1.664])
        ->and($work->dimensions)->toBe(['wall_area' => 416.0])
        ->and($work->areas)->toHaveCount(1)
        ->and($work->areas[0]['title'])->toBe('Bedroom')
        ->and($work->areas[0]['rows'])->toHaveCount(1)
        ->and($work->substrates)->toHaveCount(1)
        ->and($work->substrates[0]['rows'][0]['label'])->toBe('Bedroom');
});

test('the rep can edit options alongside the work order without listing hidden work or notes', function () {
    $this->option->forceFill(['closets_out' => true])->save();
    $room = EstimateArea::factory()->for($this->option, 'option')->create(['name' => 'Bedroom']);
    $doors = EstimateSurface::factory()->for($room, 'area')->create(['scope_status' => 'optional']);
    $doors->forceFill(['rate' => [...$doors->rate, 'customer_label' => 'Paint doors']])->save();
    $line = EstimateLineItem::factory()->for($this->option, 'option')->create([
        'name' => 'Patch drywall', 'scope_status' => 'optional', 'crew_note' => 'Private instructions', 'client_note' => 'Customer request',
    ]);
    foreach ([['hidden_on_work_order' => true], ['is_closet' => true]] as $excluded) {
        EstimateLineItem::factory()->for($this->option, 'option')->create([...$excluded, 'scope_status' => 'optional', 'name' => 'Excluded work']);
    }

    Livewire::actingAs($this->rep)->test('pages::leads.estimate', ['lead' => $this->lead, 'estimate' => $this->estimate])
        ->set('tab', 'work-order')
        ->assertSeeInOrder(['Options', 'Bedroom', 'Paint doors', 'Patch drywall', 'Add Option'])
        ->assertDontSee('Excluded work')->assertDontSee('Private instructions')->assertDontSee('Customer request')
        ->call('editArea', $room->id, $doors->id)->assertSet('roomFocus', $doors->id)
        ->call('cancelRoom')->call('editLineItem', $line->id)->assertSet('lineItemForm.name', 'Patch drywall')
        ->call('chooseItem', true)->assertSet('addingOption', true)->assertDispatched('modal-show', name: 'estimate-add-item');
});

test('both crew views share line materials and combine them with surface paint without prices or excluded work', function () {
    $this->option->forceFill(['closets_out' => true])->save();
    $room = EstimateArea::factory()->for($this->option, 'option')->create();
    EstimateSurface::factory()->for($room, 'area')->create();
    $paint = ['paint_product_id' => 1, 'name' => 'Sample paint', 'quantity' => '0.50', 'unit_price_cents' => 18700];
    $primer = ['paint_product_id' => 2, 'name' => 'Primer', 'quantity' => '0.33', 'unit_price_cents' => 5400];
    $this->option->lineItems()->sole()->forceFill(['materials' => [$paint, $primer]])->save();
    foreach (['0.56', '0.11'] as $index => $quantity) {
        EstimateLineItem::factory()->for($this->option, 'option')->create([
            'scope_status' => 'added', 'sort_order' => $index + 2, 'materials' => [[...$primer, 'quantity' => $quantity]],
        ]);
    }
    foreach ([['scope_status' => 'optional'], ['scope_status' => 'archived'], ['hidden_on_work_order' => true], ['is_closet' => true]] as $excluded) {
        EstimateLineItem::factory()->for($this->option, 'option')->create([...$excluded, 'materials' => [$paint]]);
    }

    $work = EstimateWorkOrder::fromPricing(app(EstimatePricing::class)->price($this->estimate, $this->option));

    expect($work->products)->toBe(['Sample paint' => 2.164, 'Primer' => 1.0])
        ->and($work->areas)->toHaveCount(4)
        ->and($work->substrates)->toHaveCount(4)
        ->and($work->areas[1]['rows'][0]['products'])->toBe([
            ['name' => 'Sample paint', 'gallons' => 0.5],
            ['name' => 'Primer', 'gallons' => 0.33],
        ])
        ->and($work->substrates[1])->toBe($work->areas[1]);
});

test('crew dimensions count each room once per measurement and display the substrate and rate separately', function () {
    $room = EstimateArea::factory()->for($this->option, 'option')->create(['name' => 'Kitchen', 'description' => 'Cover the cabinets.']);
    $secondRoom = EstimateArea::factory()->for($this->option, 'option')->create(['name' => 'Office']);
    $walls = EstimateSurface::factory()->for($room, 'area')->create();
    $walls->forceFill(['rate' => [...$walls->rate, 'name' => 'Walls roll', 'customer_label' => 'Paint walls']])->save();
    EstimateSurface::factory()->for($room, 'area')->create(['scope_status' => 'added']);
    EstimateSurface::factory()->for($secondRoom, 'area')->create();

    $work = EstimateWorkOrder::fromPricing(app(EstimatePricing::class)->price($this->estimate, $this->option));

    expect($work->dimensions)->toBe(['wall_area' => 832.0])
        ->and($work->areas[0]['rows'][0]['label'])->toBe('Paint walls')
        ->and($work->areas[0]['rows'][0]['rate'])->toBe('Walls roll');

    Livewire::actingAs($this->rep)->test('pages::leads.estimate', ['lead' => $this->lead, 'estimate' => $this->estimate])
        ->set('tab', 'work-order')->assertSeeInOrder(['Dimensions', 'Walls', '832 sq ft', 'Kitchen', 'Paint walls', 'Walls roll', 'Cover the cabinets.']);
});

test('substrates combine visible measurements by customer label while keeping each production rate and all hours', function () {
    $first = EstimateArea::factory()->for($this->option, 'option')->create(['name' => 'Bedroom']);
    $second = EstimateArea::factory()->for($this->option, 'option')->create(['name' => 'Office']);
    $walls = EstimateSurface::factory()->for($first, 'area')->create(['prep_hours' => '0.50']);
    $walls->forceFill(['rate' => [...$walls->rate, 'name' => 'Roll', 'customer_label' => 'Paint walls']])->save();
    EstimateSurface::factory()->for($second, 'area')->create([
        'rate' => [...$walls->rate, 'name' => 'Spray', 'visibility' => ['hide_quantity_from_crew' => true]],
    ]);

    $work = EstimateWorkOrder::fromPricing(app(EstimatePricing::class)->price($this->estimate, $this->option));

    expect($work->substrates)->toHaveCount(1)
        ->and($work->substrates[0]['title'])->toBe('Paint walls')
        ->and($work->substrates[0]['dimensions'])->toBe('416 sq ft')
        ->and(array_column($work->substrates[0]['rows'], 'rate'))->toBe(['Roll', 'Spray'])
        ->and($work->substrates[0]['breakdown'])->toBe(['prep' => 0.5, 'painting' => 6.0]);
});

test('notes reject stale edits, unrelated fields and staff from another location', function () {
    $notes = app(SaveEstimateNote::class);
    $other = User::factory()->withRoleAt(Role::LocationManager, Location::factory()->create())->create();

    $notes->handle($this->estimate, 'crew_note', 'Mask the trim', null, $this->rep);
    expect(fn () => $notes->handle($this->estimate, 'crew_note', 'Overwrite', null, $this->manager))
        ->toThrow(ValidationException::class)
        ->and(fn () => $notes->handle($this->estimate, 'crew_note', 'Overwrite', 'Mask the trim', $other))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => $notes->handle($this->estimate, 'product_description', str_repeat('a', 501), null, $this->rep))
        ->toThrow(ValidationException::class);
    expect($this->estimate->refresh()->crew_note)->toBe('Mask the trim')
        ->and(collect(AuditEvent::query()->where('action', AuditAction::LeadEstimateNoteChanged)->sole()->after())->sortKeys()->all())
        ->toBe(['characters' => 13, 'estimate' => $this->estimate->id, 'field' => 'crew_note']);

    Livewire::actingAs($this->rep)->test('pages::leads.estimate', ['lead' => $this->lead, 'estimate' => $this->estimate])
        ->call('editEstimateNote', 'hourly_rate_cents')->assertNotFound();
});

test('crew instructions go to Production review while internal notes stay private and the homeowner sees neither', function () {
    $this->travelTo(now()->timezone(CallingHours::timezoneFor($this->location))->addDay()->setTime(15, 30));
    runAppointment($this->lead, $this->rep);
    $paint = PaintProduct::factory()->create(['price_book_id' => $this->estimate->price_book_id, 'name' => 'Cabinet enamel', 'price_cents' => 18700]);
    app(SaveEstimateLineItem::class)->handle($this->estimate, $this->option, null, [
        'name' => 'Cabinets', 'pricing' => 'hours', 'hours' => '2',
        'materials' => [['paint_product_id' => $paint->id, 'quantity' => '1.25']],
    ], $this->rep);
    $notes = app(SaveEstimateNote::class);
    Livewire::actingAs($this->rep)->test('pages::leads.estimate', ['lead' => $this->lead, 'estimate' => $this->estimate])
        ->set('tab', 'work-order')
        ->assertSee('Add Crew Note')
        ->assertSee('Add Product Description')
        ->assertSee('Cabinet enamel - 1.25 gal')
        ->assertSee('Total hours')
        ->call('editEstimateNote', 'crew_note')
        ->set('noteText', 'Mask the trim')
        ->call('saveEstimateNote')
        ->assertHasNoErrors()
        ->assertSee('Mask the trim')
        ->call('editEstimateNote', 'product_description')
        ->set('noteText', 'Use the labeled cans')
        ->call('saveEstimateNote')
        ->assertHasNoErrors()
        ->assertSee('Use the labeled cans')
        ->set('tab', 'notes')
        ->assertSee('Add Note')
        ->call('editEstimateNote', 'internal_notes')
        ->set('noteText', 'Private follow-up plan')
        ->call('saveEstimateNote')
        ->assertHasNoErrors()
        ->assertSee('Private follow-up plan')
        ->set('tab', 'work-order')
        ->assertDontSee('Private follow-up plan');
    expect($this->estimate->refresh()->internal_notes)->toBe('Private follow-up plan');

    $this->actingAs($this->rep)->get(route('leads.estimate.present', [$this->lead, $this->estimate]))
        ->assertOk()->assertDontSee('Private follow-up plan')->assertDontSee('Mask the trim')->assertDontSee('Use the labeled cans');

    $proposal = presentEstimate($this->estimate->refresh(), $this->rep);
    app(RecordProposalResult::class)->handle($this->lead->fresh(), $proposal, 'sold', ['optionId' => $this->option->id], $this->rep);
    $project = Project::query()->where('lead_id', $this->lead->id)->sole();

    expect(WorkFromEstimate::for($project)->scope)->toContain('Mask the trim', 'Use the labeled cans')->not->toContain('Private follow-up plan')
        ->and(fn () => $notes->handle($this->estimate, 'crew_note', 'Late edit', 'Mask the trim', $this->manager))->toThrow(AuthorizationException::class);

    $production = User::factory()->withRoleAt(Role::ProductionManager, $this->location)->create();
    completeHandoff($project, $this->rep);
    app(RecordPayments::class)->changeDeposit($project, '0', 'Returning customer.', $this->manager);
    app(TakeProject::class)->handle($project->refresh(), $production);
    Livewire::actingAs($production)->test('pages::projects.work', ['project' => $project->refresh()])
        ->call('openScopeReview')
        ->assertSee('Cabinet enamel · 2 gal')
        ->assertDontSee('$187.00')
        ->assertSee('Mask the trim')
        ->assertSee('Use the labeled cans')
        ->assertDontSee('Private follow-up plan');
});

test('inline work order notes save before a field or tab switch and late blur events cannot save another draft', function () {
    $page = Livewire::actingAs($this->rep)->test('pages::leads.estimate', ['lead' => $this->lead, 'estimate' => $this->estimate])
        ->set('tab', 'work-order')
        ->call('editEstimateNote', 'crew_note')->assertSeeHtml('data-test="editing-crew_note"')
        ->assertSeeHtml('data-test="rich-noteText"')->assertNotDispatched('modal-show')
        ->set('noteText', 'Protect the piano')
        ->call('editEstimateNote', 'product_description')->assertHasNoErrors()
        ->assertSeeHtml('data-test="editing-product_description"')
        ->set('noteText', 'Primer and finish')
        ->call('saveEstimateNote', 'crew_note')
        ->assertSet('noteField', 'product_description')->assertSet('noteText', 'Primer and finish');

    expect($this->estimate->refresh()->crew_note)->toBe('Protect the piano')
        ->and($this->estimate->product_description)->toBeNull();

    $page->set('tab', 'notes')->assertHasNoErrors()->assertSet('noteField', 'internal_notes')
        ->set('noteText', 'Private draft')->call('saveEstimateNote', 'product_description')
        ->assertSet('noteText', 'Private draft');
    expect($this->estimate->refresh()->product_description)->toBe('Primer and finish')
        ->and($this->estimate->internal_notes)->toBeNull();
});

test('invalid inline edits stay visible until corrected or cancelled', function () {
    $page = Livewire::actingAs($this->rep)->test('pages::leads.estimate', ['lead' => $this->lead, 'estimate' => $this->estimate])
        ->set('tab', 'work-order')->call('editEstimateNote', 'crew_note')
        ->set('noteText', str_repeat('a', 501))
        ->set('tab', 'notes')->assertHasErrors('noteText')
        ->assertSet('tab', 'work-order')->assertSet('noteField', 'crew_note')
        ->call('cancelWorkOrderNote', 'crew_note')->assertHasNoErrors()->assertSet('noteField', '');
    expect($this->estimate->refresh()->crew_note)->toBeNull();

    $page->call('editEstimateNote', 'crew_note')->set('noteText', 'Cover the sofa')
        ->call('saveEstimateNote', 'crew_note')->assertHasNoErrors()->assertSet('noteField', '');
    expect($this->estimate->refresh()->crew_note)->toBe('Cover the sofa');
});
