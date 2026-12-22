<?php

use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\AuditEvent;
use App\Models\Estimate;
use App\Models\EstimateEmail;
use App\Models\Location;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $location = Location::factory()->create();
    $this->manager = User::factory()->withRoleAt(Role::LocationManager, $location)->create();
    $this->rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $lead = bookableLead($location);
    bookAppointment($lead, $this->rep, $this->manager);
    $this->lead = $lead->fresh();
    $this->first = estimateFor($this->lead, $this->rep, ['Bedroom' => '894']);
    $this->second = estimateFor($this->lead, $this->rep, ['Hall' => '656']);
    $this->ids = [$this->second->id, (string) $this->first->id];
    $this->directory = fn () => Livewire::actingAs($this->rep)->test('pages::leads.estimates');
});

test('the reviewed estimates can be archived and unarchived together after sorting by price', function () {
    $other = estimateFor($this->lead, $this->rep);
    $page = ($this->directory)()->call('orderBy', 'value')
        ->call('reviewBulk', $this->ids, 'archive')->assertSet('bulkReview.action', 'archive');
    expect(Estimate::query()->whereNotNull('archived_at')->count())->toBe(0);

    $page->call('confirmBulk')->assertHasNoErrors()->assertSet('bulkReview', null)
        ->assertDispatched('estimate-selection-cleared');
    expect(Estimate::query()->whereNotNull('archived_at')->where('draft_revision', 1)->count())->toBe(2)
        ->and($other->refresh()->archived_at)->toBeNull()
        ->and(AuditEvent::query()->where('action', AuditAction::LeadEstimateArchived)->count())->toBe(2);

    $page->call('reviewBulk', $this->ids, 'unarchive')->call('confirmBulk')->assertHasNoErrors();
    expect(Estimate::query()->whereNull('archived_at')->where('draft_revision', 2)->count())->toBe(2)
        ->and(AuditEvent::query()->where('action', AuditAction::LeadEstimateRestored)->count())->toBe(2);
});

test('editing an archived draft restores it after confirmation and duplicating leaves the original archived', function () {
    $id = $this->first->id;
    ($this->directory)()->call('reviewBulk', [$id], 'archive')->call('confirmBulk')->assertHasNoErrors();
    ($this->directory)()->call('reviewBulk', [$id], 'duplicate')
        ->assertSeeInOrder(['Duplicate Estimate', 'Job Address', $this->lead->property->address, 'Confirm'])
        ->call('confirmBulk')->assertHasNoErrors()->assertRedirect();

    $copy = Estimate::query()->whereKeyNot([$id, $this->second->id])->sole();
    expect($this->first->refresh()->archived_at)->not->toBeNull()
        ->and($copy->archived_at)->toBeNull()->and($copy->options->sole()->total_cents)->toBe(89400);

    $page = ($this->directory)()->set('archived', 'only')->call('reviewBulk', [$id], 'edit');
    expect($this->first->refresh()->archived_at)->not->toBeNull();
    $page->call('confirmBulk')->assertHasNoErrors()->assertRedirect();
    expect($this->first->refresh()->archived_at)->toBeNull();
    ($this->directory)()->call('reviewBulk', [$id], 'edit')->assertStatus(409);
});

test('deleting a mixed selection keeps both drafts recoverable and records the previous status', function () {
    $this->second->forceFill(['archived_at' => now()->subDay(), 'draft_revision' => 1])->save();
    $archivedAt = $this->second->archived_at->toDateTimeString();

    ($this->directory)()->call('reviewBulk', $this->ids, 'archive')->assertHasErrors('bulkAction')
        ->call('reviewBulk', $this->ids, 'unarchive')->assertHasErrors('bulkAction')
        ->call('reviewBulk', $this->ids, 'delete')->call('confirmBulk')->assertHasNoErrors()
        ->assertSee('No estimates found.');

    expect(Estimate::query()->whereNotNull('archived_at')->where('draft_deleted', true)->count())->toBe(2)
        ->and($this->second->refresh()->archived_at->toDateTimeString())->toBe($archivedAt)
        ->and($this->second->draft_revision)->toBe(2)
        ->and(AuditEvent::query()->where('action', AuditAction::LeadEstimateDeleted)->get()
            ->map(fn (AuditEvent $event) => $event->before()['status'])->all())->toEqualCanonicalizing(['active', 'archived']);

    proposalsCard($this->rep, $this->lead)->call('openRestoreDraft', $this->second->id)->call('restoreDraft')->assertHasNoErrors();
    expect($this->second->refresh()->archived_at)->toBeNull()->and($this->second->draft_deleted)->toBeFalse();
});

test('a change to one estimate cancels the whole batch before any audit or removal', function (string $change) {
    $page = ($this->directory)()->call('reviewBulk', $this->ids, 'delete');
    match ($change) {
        'scope' => $this->second->options->sole()->lineItems->sole()->forceFill(['name' => 'Revised'])->save(),
        'email' => EstimateEmail::factory()->create(['estimate_id' => $this->second->id, 'sent_by' => $this->rep->id]),
        'accounting' => $this->second->options->sole()->forceFill(['quickbooks_estimate_id' => 'example'])->save(),
    };

    $page->call('confirmBulk')->assertHasErrors('bulkAction');

    expect(Estimate::query()->whereNotNull('archived_at')->count())->toBe(0)
        ->and(AuditEvent::query()->where('action', AuditAction::LeadEstimateDeleted)->count())->toBe(0);
})->with(['scope', 'email', 'accounting']);

test('a visible draft that is no longer assigned to the rep blocks the entire selection', function () {
    $lead = bookableLead($this->lead->location);
    bookAppointment($lead, $this->rep, $this->manager, time: '11:00');
    $other = estimateFor($lead->fresh(), $this->rep);
    $page = ($this->directory)()->call('reviewBulk', [$this->first->id, $other->id], 'archive');
    $lead->forceFill(['assigned_user_id' => $this->manager->id])->save();

    $page->call('confirmBulk')->assertForbidden();
    expect(Estimate::query()->whereNotNull('archived_at')->count())->toBe(0);
});

test('bulk actions reject forged ids and estimates outside the current filtered page', function () {
    $outside = Estimate::factory()->create();
    $page = ($this->directory)()->call('reviewBulk', [$outside->id], 'archive')->assertHasErrors('bulkAction')
        ->call('reviewBulk', $this->ids, 'archive')->assertHasNoErrors()
        ->set('search', '#'.$this->first->id);
    $page->call('reviewBulk', $this->ids, 'archive')->assertHasErrors('bulkAction')->assertSet('bulkReview', null);

    ($this->directory)()->call('reviewBulk', [$this->first->id, (string) $this->first->id], 'delete')->assertStatus(422);
    ($this->directory)()->call('reviewBulk', [true], 'delete')->assertStatus(422);
    expect(Estimate::query()->whereNotNull('archived_at')->count())->toBe(0);
});

test('editing the last archive on a page returns to the previous page of archived drafts', function () {
    $this->first->forceFill(['archived_at' => now(), 'draft_revision' => 1])->save();
    Estimate::factory()->count(25)->create([
        'location_id' => $this->lead->location_id, 'lead_id' => $this->lead->id, 'archived_at' => now(), 'draft_revision' => 1,
    ]);
    ($this->directory)()->set('archived', 'only')->call('nextPage')
        ->call('reviewBulk', [$this->first->id], 'edit')->call('confirmBulk')->assertHasNoErrors()
        ->assertRedirect(route('leads.estimate', [
            'lead' => $this->lead->id, 'estimate' => $this->first->id, 'appointment' => $this->first->appointment_id,
            'from' => 'estimates', 'archived' => 'only',
        ]));
});

test('removing the only draft on the last page returns the rep to the remaining estimates', function () {
    Estimate::factory()->count(24)->create([
        'location_id' => $this->lead->location_id,
        'lead_id' => $this->lead->id,
    ]);

    ($this->directory)()->call('reviewBulk', [$this->first->id], 'archive')->assertHasErrors('bulkAction')
        ->call('nextPage')->assertSee('$894.00')
        ->call('reviewBulk', [$this->first->id], 'delete')->call('confirmBulk')
        ->assertHasNoErrors()->assertSee('Page 1 of 1')->assertSee('$656.00')->assertDontSee('$894.00');
});
