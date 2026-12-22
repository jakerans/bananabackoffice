<?php

use App\Actions\Estimates\EmailEstimate;
use App\Actions\Estimates\SaveEstimateLineItem;
use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\AuditEvent;
use App\Models\Estimate;
use App\Models\EstimateArea;
use App\Models\EstimateEmail;
use App\Models\EstimateSurface;
use App\Models\Location;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-10-07 14:00:00');
    $location = Location::factory()->create();
    $manager = User::factory()->withRoleAt(Role::LocationManager, $location)->create();
    $this->rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $this->lead = bookableLead($location);
    bookAppointment($this->lead, $this->rep, $manager);
    $this->lead->refresh()->forceFill(['inquiry_email' => 'homeowner@example.org'])->save();
    $this->estimate = estimateFor($this->lead, $this->rep, ['Interior' => '1009']);
    $this->option = $this->estimate->options->sole();
    $this->page = fn () => Livewire::actingAs($this->rep)->test('pages::leads.estimate', [
        'lead' => $this->lead, 'estimate' => $this->estimate,
    ]);
});

test('duplicating an estimate preserves active work and optional prices on an independent draft', function () {
    $room = EstimateArea::factory()->for($this->option, 'option')->create(['name' => 'Bedroom', 'crew_note' => 'Private']);
    EstimateSurface::factory()->for($room, 'area')->create(['scope_status' => 'optional']);
    EstimateSurface::factory()->for($room, 'area')->create(['scope_status' => 'archived']);
    app(SaveEstimateLineItem::class)->handle($this->estimate, $this->option, null, [
        'name' => 'Doors', 'pricing' => 'price', 'price' => '290', 'scope_status' => 'optional', 'client_note' => 'Personal',
    ], $this->rep);
    $this->option->forceFill(['quickbooks_estimate_id' => 'abc'])->save();
    $this->estimate->forceFill(['internal_notes' => 'Private', 'quickbooks_tax_at' => now()])->save();

    $this->travelTo('2026-10-09 01:00:00');
    config(['app.display_timezone' => 'America/Denver']);
    $page = ($this->page)()->call('openDraftAction', 'duplicate')
        ->assertSeeInOrder(['Duplicate Estimate', 'Duplicate estimate #'.$this->estimate->id, 'Status', 'Draft', 'Date', 'Oct 8, 2026', 'Job Address', $this->lead->property->address, 'Cancel', 'Confirm']);
    expect($this->lead->estimates()->count())->toBe(1);
    $page->call('confirmDraftAction')->assertHasNoErrors()->assertRedirect();

    $draft = $this->lead->estimates()->whereKeyNot($this->estimate->id)->sole();
    $option = $draft->options->sole();
    expect($draft->internal_notes)->toBeNull()
        ->and($draft->quickbooks_tax_at)->toBeNull()
        ->and($draft->proposal)->toBeNull()
        ->and($option->quickbooks_estimate_id)->toBeNull()
        ->and($option->total_cents)->toBe(100900)
        ->and($option->areas->sole()->id)->not->toBe($room->id)
        ->and($option->areas->sole()->crew_note)->toBeNull()
        ->and($option->areas->sole()->surfaces->sole()->scope_status)->toBe('optional')
        ->and($option->lineItems->sole('name', 'Doors')->client_note)->toBeNull()
        ->and($option->lineItems->sole('name', 'Doors')->price_cents)->toBe(29000)
        ->and($this->option->fresh()->quickbooks_estimate_id)->toBe('abc')
        ->and(AuditEvent::query()->where('action', AuditAction::LeadEstimateDuplicated)->sole()->after()['estimate'])->toBe($draft->id);
});

test('removing a draft is reversible without reviving a customer link', function (string $action, AuditAction $audit) {
    $delivery = EstimateEmail::factory()->create([
        'estimate_id' => $this->estimate->id, 'sent_by' => $this->rep->id,
        'to_address' => $this->lead->inquiry_email, 'version' => EmailEstimate::version($this->estimate, $this->option),
    ]);
    expect($delivery->reviewableEstimate()->id)->toBe($this->estimate->id);

    ($this->page)()->call('openDraftAction', $action)->call('confirmDraftAction')->assertHasNoErrors()->assertRedirect();
    expect($this->lead->estimates()->exists())->toBeFalse()
        ->and($this->estimate->refresh()->draft_deleted)->toBe($action === 'delete')
        ->and(AuditEvent::query()->where('action', $audit)->count())->toBe(1);
    $this->get($delivery->customerUrl())->assertGone();

    proposalsCard($this->rep, $this->lead)
        ->assertSee($action === 'delete' ? 'Restore' : 'Unarchive')
        ->call('openRestoreDraft', $this->estimate->id)->call('restoreDraft')->assertHasNoErrors()
        ->assertDontSee('Archived and deleted drafts');
    expect($this->lead->estimates()->sole()->id)->toBe($this->estimate->id)
        ->and($this->option->fresh()->total_cents)->toBe(100900)
        ->and(AuditEvent::query()->where('action', AuditAction::LeadEstimateRestored)->count())->toBe(1);
    $this->get($delivery->customerUrl())->assertGone();
})->with([['archive', AuditAction::LeadEstimateArchived], ['delete', AuditAction::LeadEstimateDeleted]]);

test('the lead cannot restore pre-launch estimates or a draft from another lead', function () {
    $this->estimate->forceFill(['archived_at' => now()])->save();
    $other = Estimate::factory()->create(['archived_at' => now(), 'draft_revision' => 1]);
    foreach ([$this->estimate, $other] as $hidden) {
        proposalsCard($this->rep, $this->lead)->assertDontSee('Archived and deleted drafts')
            ->call('openRestoreDraft', $hidden->id)->assertNotFound();
    }
});

test('a change after opening the delete dialog must be reviewed first', function () {
    $page = ($this->page)()->call('openDraftAction', 'delete');
    $this->option->lineItems->sole()->forceFill(['name' => 'Changed'])->save();
    $page->call('confirmDraftAction')->assertHasErrors('draftAction');
    expect($this->estimate->refresh()->archived_at)->toBeNull();
});

test('a presentation or accounting link added after the review stops draft removal', function (string $link) {
    $page = ($this->page)()->call('openDraftAction', 'archive');
    if ($link === 'proposal') {
        $this->travelTo('2026-10-08 19:00:00');
        runAppointment($this->lead->fresh(), $this->rep);
        presentEstimate($this->estimate, $this->rep);
    } else {
        $this->option->forceFill(['quickbooks_estimate_id' => 'linked'])->save();
    }
    $page->call('confirmDraftAction')->assertHasErrors('draftAction');
    expect($this->estimate->refresh()->archived_at)->toBeNull();
})->with(['proposal', 'quickbooks']);

test('a salesperson cannot remove a previously reviewed draft after reassignment', function () {
    $page = ($this->page)()->call('openDraftAction', 'delete');
    $other = User::factory()->withRoleAt(Role::SalesConsultant, $this->lead->location)->create();
    $this->lead->forceFill(['assigned_user_id' => $other->id])->save();
    $page->call('confirmDraftAction')->assertForbidden();
    expect($this->estimate->refresh()->archived_at)->toBeNull();
});
