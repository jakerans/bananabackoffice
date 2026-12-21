<?php

use App\Actions\Estimates\EmailEstimate;
use App\Enums\AgreementEmailOutcome;
use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\AgreementWording;
use App\Models\AuditEvent;
use App\Models\EstimateEmail;
use App\Models\Location;
use App\Models\User;
use App\Notifications\EstimateShared;
use App\Support\Attention\BellNotices;
use Livewire\Livewire;

beforeEach(function () {
    $this->location = Location::factory()->create();
    $this->manager = User::factory()->withRoleAt(Role::LocationManager, $this->location)->create();
    $this->rep = User::factory()->withRoleAt(Role::SalesConsultant, $this->location)->create();
    $lead = bookableLead($this->location, attributes: ['inquiry_email' => 'homeowner@example.org']);
    bookAppointment($lead, $this->rep, $this->manager);
    $this->estimate = estimateFor($lead->refresh(), $this->rep, ['Bedroom' => '1009']);
    $this->page = fn () => Livewire::actingAs($this->rep)->test('pages::leads.estimate', ['lead' => $lead, 'estimate' => $this->estimate]);
});

test('sharing notifies authorized staff through their bell and a removed draft no longer opens from it', function () {
    $other = User::factory()->withRoleAt(Role::LocationManager, Location::factory()->create())->create();
    ($this->page)()->assertSeeInOrder(['Share with Staff', 'Create Invoice', 'Duplicate', 'Save as Template', 'Copy link', 'Download', 'Integrations', 'Archive', 'Delete', 'Settings'])
        ->call('openStaffShare')->assertSee($this->manager->name)->assertDontSee($other->name)
        ->set('shareRecipients', [(string) $this->manager->id])
        ->call('shareEstimate')->assertHasNoErrors()->assertSet('reviewingStaff', false);

    $notices = $this->manager->notifications()->where('type', EstimateShared::class)->get();
    $id = $notices->sole()->id;
    expect(BellNotices::for($this->manager, $notices)[$id]['url'])->toBe(route('leads.estimate', [$this->estimate->lead_id, $this->estimate]))
        ->and(AuditEvent::where('action', AuditAction::LeadEstimateShared)->sole()->after()['recipients'])->toBe([$this->manager->id]);
    $this->estimate->forceFill(['archived_at' => now()])->save();
    expect(BellNotices::for($this->manager, $notices)[$id]['url'])->toBe(route('dashboard'));
});

test('sharing rejects a changed staff list atomically and never grants access', function () {
    $recipient = User::factory()->withRoleAt(Role::LocationManager, $this->location)->create();
    $page = ($this->page)()->call('openStaffShare')->assertSee($recipient->name);
    $recipient->forceFill(['is_active' => false])->save();
    $page->set('shareRecipients', [$this->manager->id, $recipient->id])->call('shareEstimate')->assertHasErrors('shareRecipients')
        ->set('shareRecipients', [$this->rep->id])->call('shareEstimate')->assertHasErrors('shareRecipients');
    expect($this->manager->notifications()->where('type', EstimateShared::class)->exists())->toBeFalse()
        ->and(AuditEvent::where('action', AuditAction::LeadEstimateShared)->exists())->toBeFalse();
});

test('copying the customer link only returns the current invitation without recording a view or delivering a message', function () {
    AgreementWording::factory()->create();
    ($this->page)()->call('currentEstimateLink')->assertReturned(null);
    $estimate = $this->estimate->fresh('options');
    $delivery = EstimateEmail::factory()->create([
        'estimate_id' => $estimate->id, 'sent_by' => $this->rep->id, 'to_address' => $estimate->lead->inquiry_email,
        'outcome' => AgreementEmailOutcome::Sent, 'version' => EmailEstimate::version($estimate, $estimate->options->sole()),
    ]);
    ($this->page)()->call('currentEstimateLink')->assertReturned($delivery->customerUrl());
    expect(EstimateEmail::sole()->opened_at)->toBeNull();
    $this->get($delivery->customerUrl())->assertOk()->assertSee('Link expires')->assertSee('Estimator Signature')
        ->assertSee('Customer Signature')->assertSee('Total value: $1,009.00');
    $this->travel(31)->days();
    ($this->page)()->call('currentEstimateLink')->assertReturned(null);
    $this->travelBack();
    $delivery->forceFill(['version' => str_repeat('a', 64)])->save();
    ($this->page)()->call('currentEstimateLink')->assertReturned(null);
});
