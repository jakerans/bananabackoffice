<?php

use App\Actions\Agreements\SignAgreement;
use App\Actions\Estimates\ChangeEstimateScope;
use App\Actions\Estimates\SaveEstimateArea;
use App\Actions\Estimates\SaveEstimateLineItem;
use App\Actions\Estimates\SaveEstimateSurface;
use App\Enums\AuditAction;
use App\Enums\RateCalculation;
use App\Enums\RateMeasure;
use App\Enums\Role;
use App\Models\AgreementWording;
use App\Models\AuditEvent;
use App\Models\Location;
use App\Models\ProductionRate;
use App\Models\User;
use App\Support\Pricing\EstimatePricing;
use App\Support\Projects\ColorChoices;
use App\Support\Projects\HandoffDraft;
use App\Support\Projects\WorkFromEstimate;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->travelTo('2026-10-07 14:00:00');
    $this->location = Location::factory()->create();
    $manager = User::factory()->withRoleAt(Role::LocationManager, $this->location)->create();
    $this->rep = User::factory()->withRoleAt(Role::SalesConsultant, $this->location)->create();
    $this->lead = bookableLead($this->location);
    bookAppointment($this->lead, $this->rep, $manager);
    $this->travelTo('2026-10-08 19:30:00');
    $this->lead->refresh();
    $this->estimate = estimateFor($this->lead, $this->rep, ['Exterior' => '1009']);
    $this->option = $this->estimate->options()->sole();
    $this->scope = app(ChangeEstimateScope::class);
});

test('the status menu opens only the matching lead review and never records a decision on navigation', function () {
    runAppointment($this->lead->fresh(), $this->rep);
    $estimate = $this->estimate;
    $lead = $this->lead->fresh();
    $this->actingAs($this->rep)->get(route('leads.estimate', [$lead, $estimate]))
        ->assertOk()->assertSee('present_estimate='.$estimate->id)->assertDontSee('decline_estimate=');
    $this->get(route('leads.show', [$lead, 'present_estimate' => $estimate->id]))
        ->assertOk()->assertSeeHtml('wire:init="openPresent('.$estimate->id.')"');
    expect($estimate->fresh()->proposal)->toBeNull();

    $proposal = presentEstimate($estimate, $this->rep);
    foreach (['hold' => 'pending', 'decline' => 'lost'] as $action => $result) {
        $this->get(route('leads.show', [$lead, $action.'_estimate' => $estimate->id]))->assertOk()
            ->assertSeeHtml("wire:init=\"openResult({$proposal->id}, '$result')\"");
    }
    $this->get(route('leads.show', [$lead, 'decline_estimate' => $estimate->id + 1]))->assertOk()
        ->assertDontSeeHtml('wire:init="openResult(');
    expect($proposal->fresh()->result->value)->toBe('pending');
});

test('only explicitly saved selections update the pending price and invalidate the previous tax response', function () {
    $extra = app(SaveEstimateLineItem::class)->handle($this->estimate, $this->option, null, [
        'name' => 'Doors', 'pricing' => 'price', 'price' => '290', 'scope_status' => 'optional',
    ], $this->rep);
    runAppointment($this->lead->fresh(), $this->rep);
    $pending = presentEstimate($this->estimate->refresh(), $this->rep);
    $this->option->forceFill(['quickbooks_synced_at' => now()])->save();
    $preview = $this->option->fresh();
    $version = $preview->scopeVersion();
    $preview->previewExtras([$extra->scopeKey()]);
    expect(app(EstimatePricing::class)->price($this->estimate, $preview)->totalCents)->toBe(129900)
        ->and($pending->fresh()->price_cents)->toBe(100900)
        ->and($extra->fresh()->scope_status)->toBe('optional');

    $this->scope->saveSelection($this->estimate, $this->option, [$extra->scopeKey()], $this->rep, $version);
    expect($pending->refresh()->only(['price_from_cents', 'price_cents']))->toBe(['price_from_cents' => 129900, 'price_cents' => 129900])
        ->and($this->option->fresh()->quickbooks_synced_at)->toBeNull()
        ->and($this->option->fresh()->selectedExtras())->toBe([$extra->scopeKey()])
        ->and(AuditEvent::query()->where('action', AuditAction::LeadEstimateScopeChanged)->sole()->after()['work'])->toBe([$extra->scopeKey() => 'added']);

    expect(fn () => $this->scope->saveSelection($this->estimate, $this->option, [], $this->rep, $version))->toThrow(ValidationException::class);
    $this->scope->saveSelection($this->estimate, $this->option, [], $this->rep, $this->option->fresh()->scopeVersion());
    expect($pending->fresh()->price_cents)->toBe(100900);
});

test('a whole area is offered together and excluded work stays out of the signature, colors, handoff and crew hours', function () {
    $room = app(SaveEstimateArea::class)->handle($this->estimate, $this->option, null, [
        'name' => 'Porch', 'description' => 'Sand the rail caps.', 'shape' => 'room', 'width' => '10', 'length' => '10', 'height' => '8', 'scope_status' => 'optional',
    ], $this->rep);
    $rate = fn (string $name) => ProductionRate::factory()->create([
        'price_book_id' => $this->estimate->price_book_id, 'name' => $name, 'customer_label' => $name,
        'measure' => RateMeasure::Count, 'calculation' => RateCalculation::HoursPerUnit,
        'value_1' => '1', 'uses_coats' => false, 'default_coats' => 1,
    ]);
    app(SaveEstimateSurface::class)->handle($this->estimate, $room, null, [
        'production_rate_id' => $rate('Rails')->id, 'quantity' => '3',
    ], $this->rep);
    $option = $this->option->fresh();
    expect($option->total_cents)->toBe(100900);
    $this->scope->handle($this->estimate, $option, $room->scopeKey(), 'included', $this->rep, $option->scopeVersion());
    $extra = app(SaveEstimateSurface::class)->handle($this->estimate, $room, null, [
        'production_rate_id' => $rate('Doors')->id, 'quantity' => '2', 'scope_status' => 'optional',
    ], $this->rep);
    $version = $option->fresh()->scopeVersion();
    $this->scope->handle($this->estimate, $option, $extra->scopeKey(), 'archived', $this->rep, $version);
    expect(app(EstimatePricing::class)->price($this->estimate, $option->fresh())->optionalCents)->toBe(0);
    AgreementWording::factory()->create();
    $sign = fn (string $reviewed) => app(SignAgreement::class)->handle(
        $this->lead->fresh(), $this->estimate, $option, 'Pat Customer', true,
        [array_map(fn (int $i): array => [$i / 10, 0.5], range(0, 9))], $this->rep, reviewedVersion: $reviewed,
    );
    expect(fn () => $sign($version))->toThrow(ValidationException::class, 'The work or price changed.');
    $agreement = $sign($option->fresh()->scopeVersion());
    $project = $agreement->proposal->project;
    expect($agreement->details['area_work'])->toBe(['Porch: Rails — Sand the rail caps.'])
        ->and($agreement->total_cents)->toBe(115900)
        ->and(HandoffDraft::for($project)['includedScope'])->toContain('Porch: Rails — Sand the rail caps.')->not->toContain('Doors')
        ->and(ColorChoices::for($project)->areas)->toBe([['name' => 'Porch', 'surfaces' => ['Rails']]])
        ->and(WorkFromEstimate::for($project)->hours)->toBe(3.0);
});

test('grouping a room prices its surfaces once and keeps internal rate names out of customer labels', function () {
    $room = app(SaveEstimateArea::class)->handle($this->estimate, $this->option, null, [
        'name' => 'Entry', 'shape' => 'room', 'width' => '10', 'length' => '10', 'height' => '8',
    ], $this->rep);
    $extra = app(SaveEstimateSurface::class)->handle($this->estimate, $room, null, [
        'production_rate_id' => ProductionRate::query()->sole()->id, 'scope_status' => 'optional',
    ], $this->rep);
    $option = $this->option->fresh();
    expect($option->includedAreas())->toBeEmpty()
        ->and($extra->homeownerLabel())->toBe('Painting (2 coats)');

    $this->scope->handle($this->estimate, $option, $room->scopeKey(), 'optional', $this->rep, $option->scopeVersion());
    $option->refresh();
    expect($extra->fresh()->scope_status)->toBe('included')
        ->and(fn () => $this->scope->saveSelection($this->estimate, $option, [$extra->scopeKey()], $this->rep, $option->scopeVersion()))->toThrow(ValidationException::class);

    $this->scope->saveSelection($this->estimate, $option, [$room->scopeKey()], $this->rep, $option->scopeVersion());
    expect($option->fresh()->total_cents)->toBe(120900)
        ->and($option->fresh()->selectedExtras())->toBe([$room->scopeKey()]);
});

test('forged extras, foreign rows, and another location’s manager cannot change an estimate', function () {
    $version = $this->option->scopeVersion();
    $key = $this->option->lineItems()->sole()->scopeKey();
    $outsider = User::factory()->withRoleAt(Role::LocationManager, Location::factory()->create())->create();

    expect(fn () => $this->scope->saveSelection($this->estimate, $this->option, [$key], $this->rep, $version))->toThrow(ValidationException::class)
        ->and(fn () => $this->scope->handle($this->estimate, $this->option, 'area:999', 'optional', $this->rep, $version))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->scope->handle($this->estimate, $this->option, $key, 'optional', $outsider, $version))->toThrow(AuthorizationException::class)
        ->and($this->option->fresh()->total_cents)->toBe(100900);
});
