<?php

use App\Actions\Estimates\ApplyEstimateTemplate;
use App\Actions\Estimates\SaveEstimateArea;
use App\Actions\Estimates\SaveEstimateLineItem;
use App\Actions\Estimates\SaveEstimateSurface;
use App\Actions\Estimates\SaveEstimateTemplate;
use App\Actions\Estimates\StartEstimate;
use App\Enums\AuditAction;
use App\Enums\EstimateType;
use App\Enums\Role;
use App\Models\AuditEvent;
use App\Models\Estimate;
use App\Models\EstimateTemplate;
use App\Models\LineItemTemplate;
use App\Models\Location;
use App\Models\PaintProduct;
use App\Models\PriceBook;
use App\Models\ProductionRate;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $location = Location::factory()->create();
    $this->manager = User::factory()->withRoleAt(Role::LocationManager, $location)->create();
    $this->rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $lead = bookableLead($location);
    bookAppointment($lead, $this->rep, $this->manager);
    $this->lead = $lead->fresh();
    $this->book = PriceBook::factory()->create();
    $this->rate = ProductionRate::factory()->create(['price_book_id' => $this->book->id]);
    $this->paint = PaintProduct::factory()->create(['price_book_id' => $this->book->id, 'coverage_area' => '320', 'price_cents' => 3000]);
    $this->type = EstimateType::ResidentialInterior->value;
    $this->estimate = app(StartEstimate::class)->handle($this->lead, $this->type, $this->rep);
    $this->option = $this->estimate->options->sole();
    $this->room = app(SaveEstimateArea::class)->handle($this->estimate, $this->option, null, [
        'name' => 'Bedroom', 'description' => 'Patch minor holes.', 'shape' => 'room', 'width' => '10', 'length' => '10', 'height' => '8',
    ], $this->rep);
    $this->surface = app(SaveEstimateSurface::class)->handle($this->estimate, $this->room, null, [
        'production_rate_id' => $this->rate->id, 'paint_product_id' => $this->paint->id, 'coats' => 2,
    ], $this->rep);
    $this->params = ['lead' => $this->lead, 'estimate' => $this->estimate];
    $this->save = fn () => app(SaveEstimateTemplate::class)->handle(
        $this->estimate, $this->option->id, $this->option->fresh()->scopeVersion(), 'Bedroom package', $this->rep);
});

test('a named multi-room template starts a priced estimate with reviewed descriptions and options but no customer information', function () {
    $this->estimate->forceFill(['internal_notes' => 'Private', 'crew_note' => 'Crew only', 'homeowner_presentation' => ['recap' => 'Personal recap']])->save();
    $this->option->forceFill(['description' => 'Personal quote'])->save();
    $area = fn (string $name) => app(SaveEstimateArea::class)->handle($this->estimate, $this->option, null, [
        'name' => $name, 'description' => 'Customer detail', 'shape' => 'room', 'width' => '9', 'length' => '11', 'height' => '8', 'scope_status' => 'added',
    ], $this->rep);
    $bathroom = $area('Bathroom');
    $area('Archived room')->forceFill(['scope_status' => 'archived'])->save();
    $surface = fn (string $status) => app(SaveEstimateSurface::class)->handle($this->estimate, $this->room, null, [
        'production_rate_id' => $this->rate->id, 'scope_status' => $status,
    ], $this->rep);
    $surface('added');
    $surface('included')->forceFill(['scope_status' => 'archived'])->save();
    app(SaveEstimateSurface::class)->handle($this->estimate, $bathroom, null, ['production_rate_id' => $this->rate->id], $this->rep);
    $line = LineItemTemplate::factory()->create(['price_book_id' => $this->book->id, 'price_cents' => 5000]);
    $item = app(SaveEstimateLineItem::class)->handle($this->estimate, $this->option, null, [
        'line_item_template_id' => $line->id, 'name' => 'Setup', 'description' => 'Cover furniture.', 'pricing' => 'price', 'price' => '50',
    ], $this->rep);
    app(SaveEstimateLineItem::class)->handle($this->estimate, $this->option, null, [
        'name' => 'Extra trim', 'description' => 'Private note', 'pricing' => 'hours', 'hours' => '2', 'hourly_rate' => '100', 'scope_status' => 'added',
    ], $this->manager);

    Livewire::actingAs($this->rep)->test('pages::leads.estimate', $this->params)
        ->call('openSaveEstimateTemplate')->assertSee('Include reusable descriptions')
        ->set('templateName', 'Two rooms')->set('templateDescriptions', [$this->room->scopeKey(), $item->scopeKey()])
        ->call('saveEstimateTemplate')->assertHasNoErrors()->assertSee('Two rooms');
    $template = EstimateTemplate::sole();
    expect(json_encode($template->scope))->not->toContain('Private', 'Crew only', 'Personal', 'Customer detail', 'Archived room', 'hourly_rate_cents', 'estimate_id')
        ->and($this->option->fresh()->estimate_template_id)->toBeNull();

    $this->paint->forceFill(['price_cents' => 6000])->save();
    $this->rate->forceFill(['value_2' => '160'])->save();
    $this->book->forceFill(['hourly_rate_cents' => 6000])->save();
    $line->forceFill(['price_cents' => 8000])->save();

    proposalsCard($this->rep, $this->lead)->call('openNewEstimate')
        ->set('estimateType', EstimateType::ResidentialExterior->value)->assertDontSee('Two rooms')
        ->set('estimateType', $this->type)->assertSee('Two rooms')
        ->call('start', $template->selection())->assertHasNoErrors()->assertRedirect();

    $new = Estimate::query()->latest('id')->firstOrFail();
    $option = $new->options->sole();
    expect($new->hourly_rate_cents)->toBe(6000)
        ->and($new->internal_notes)->toBeNull()
        ->and($option->estimate_template_id)->toBe($template->id)
        ->and($option->areas->pluck('name')->all())->toBe(['Bedroom', 'Bathroom'])
        ->and($option->areas->first()->description)->toBe('Patch minor holes.')
        ->and($option->areas->last()->scope_status)->toBe('optional')
        ->and($option->areas->first()->surfaces->pluck('scope_status')->all())->toBe(['included', 'optional'])
        ->and($option->areas->last()->surfaces)->toHaveCount(1)
        ->and($option->lineItems->first()->description)->toBe('Cover furniture.')
        ->and($option->lineItems->last()->hourly_rate_cents)->toBeNull()
        ->and($option->lineItems->last()->scope_status)->toBe('optional')
        ->and($option->total_cents)->toBe(32000)
        ->and(AuditEvent::query()->where('action', AuditAction::LeadEstimateTemplateApplied)->sole()->after()['template'])->toBe($template->id);
});

test('templates keep only line material references and quantities and require current products before replacing work', function () {
    $primer = PaintProduct::factory()->create(['price_book_id' => $this->book->id, 'price_cents' => 2400]);
    $materials = [
        ['paint_product_id' => $primer->id, 'quantity' => '0.5'],
        ['paint_product_id' => $this->paint->id, 'quantity' => '2'],
    ];
    $original = app(SaveEstimateLineItem::class)->handle($this->estimate, $this->option, null, [
        'name' => 'Touch up', 'pricing' => 'price', 'price' => '20', 'scope_status' => 'optional', 'materials' => $materials,
    ], $this->rep);
    $template = ($this->save)();
    expect($template->scope['items'][0]['materials'])->toEqual($materials);

    $primer->forceFill(['price_cents' => 5000, 'name' => 'New primer'])->save();
    $apply = fn () => app(ApplyEstimateTemplate::class)->handle(
        $this->estimate, $this->option->id, $this->option->fresh()->scopeVersion(), $template->selection(), $this->rep);
    $apply();
    $copy = $this->option->lineItems()->where('scope_status', 'optional')->sole();
    expect($copy->materials)->toEqual([
        $materials[0] + ['name' => 'New primer', 'unit_price_cents' => 5000],
        $materials[1] + ['name' => $this->paint->name, 'unit_price_cents' => 3000],
    ])->and($original->fresh()->materials[0]['unit_price_cents'])->toBe(2400);

    $primer->forceFill(['is_active' => false])->save();
    expect($apply)->toThrow(ValidationException::class)
        ->and($copy->fresh()->scope_status)->toBe('optional');
});

test('a confirmed replacement archives previous work and invalidates the previous QuickBooks response', function () {
    $template = ($this->save)();
    $this->room->forceFill(['name' => 'Custom room'])->save();
    $this->option->forceFill(['quickbooks_synced_at' => now()])->save();
    Livewire::actingAs($this->rep)->test('pages::leads.estimate', $this->params)
        ->call('reviewEstimateTemplate', $template->selection())->assertSee('Changing the template of this estimate')
        ->call('closeTemplateReview')->call('applyEstimateTemplate')->assertHasErrors('template')
        ->call('reviewEstimateTemplate', $template->selection())->call('applyEstimateTemplate')->assertHasNoErrors();

    $option = $this->option->fresh();
    expect($option->includedAreas()->sole()->name)->toBe('Bedroom')
        ->and($option->includedAreas()->sole()->description)->toBeNull()
        ->and($this->room->fresh()->scope_status)->toBe('archived')
        ->and($option->quickbooks_synced_at)->toBeNull()
        ->and($option->total_cents)->toBe(26000);
});

test('a stale scope, template revision or retired product cannot replace work', function (string $change) {
    $template = ($this->save)();
    $page = Livewire::actingAs($this->rep)->test('pages::leads.estimate', $this->params)->call('reviewEstimateTemplate', $template->selection());
    match ($change) {
        'scope' => $this->room->forceFill(['width' => '13'])->save(),
        'revision' => $template->increment('revision'),
        'product' => $this->paint->forceFill(['is_active' => false])->save(),
    };
    $page->call('applyEstimateTemplate')->assertHasErrors('template');
    expect($this->option->areas()->sole()->scope_status)->toBe('included')
        ->and(AuditEvent::query()->where('action', AuditAction::LeadEstimateTemplateApplied)->count())->toBe(0);
})->with(['scope', 'revision', 'product']);

test('a retired product rolls back the entire new estimate and its audit event', function () {
    $template = ($this->save)();
    $this->paint->forceFill(['is_active' => false])->save();
    expect(fn () => app(StartEstimate::class)->handle($this->lead, $this->type, $this->rep, template: $template->selection()))
        ->toThrow(ValidationException::class)
        ->and(Estimate::count())->toBe(1)
        ->and(AuditEvent::query()->where('action', AuditAction::LeadEstimateStarted)->count())->toBe(1);
});

test('saved templates are scoped to location and book and only the author may update a revision', function () {
    $template = ($this->save)();
    $otherLocation = EstimateTemplate::factory()->create(['price_book_id' => $this->book->id]);
    $otherBook = EstimateTemplate::factory()->create(['location_id' => $this->lead->location_id]);
    $outsider = User::factory()->create();
    expect(StartEstimate::templatesFor($this->book, EstimateType::ResidentialInterior, $this->lead, $outsider))->toBe([])
        ->and(fn () => app(SaveEstimateTemplate::class)->handle(
            $this->estimate, $this->option->id, $this->option->fresh()->scopeVersion(), 'Changed', $this->manager, $template->selection(),
        ))->toThrow(AuthorizationException::class);

    foreach ([$otherLocation, $otherBook] as $forbidden) {
        expect(fn () => app(StartEstimate::class)->handle($this->lead, $this->type, $this->rep, template: $forbidden->selection()))
            ->toThrow(ValidationException::class);
    }

    Livewire::actingAs($this->rep)->test('pages::leads.estimate', $this->params)
        ->assertDontSee($otherLocation->name)->assertDontSee($otherBook->name)
        ->call('openSaveEstimateTemplate')->set('templateName', $template->name)
        ->call('saveEstimateTemplate')->assertHasErrors('templateName')
        ->call('chooseMyTemplate', $template->selection())->set('templateName', 'Updated package')
        ->call('saveEstimateTemplate')->assertHasNoErrors()->assertSee('Updated package');

    expect($template->fresh()->revision)->toBe(2)
        ->and(AuditEvent::query()->where('action', AuditAction::LeadEstimateTemplateSaved)->count())->toBe(2);
});
