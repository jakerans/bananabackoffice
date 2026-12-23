<?php

use App\Actions\Estimates\EmailEstimate;
use App\Enums\LeadStatus;
use App\Enums\ProposalResult;
use App\Enums\Role;
use App\Models\AgreementWording;
use App\Models\Appointment;
use App\Models\Location;
use App\Models\Proposal;
use App\Models\User;
use App\Support\Customers\LeadJourneyStep;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

test('the estimate breadcrumb returns to the selected customer visit and stays off the homeowner presentation', function () {
    $branch = Location::factory()->create();
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $branch)->create();
    $lead = bookableLead($branch);
    $visit = bookAppointment($lead, $rep, User::factory()->withRoleEverywhere(Role::Owner)->create())->appointment;
    $estimate = estimateFor($lead->fresh(), $rep);
    $visitParameters = ['lead' => $lead, 'estimate' => $estimate, 'appointment' => $visit->id];
    $detail = $this->actingAs($rep)->get(route('leads.estimate', $visitParameters))->assertOk();
    $trail = Str::between($detail->getContent(), 'data-test="page-orientation">', '</nav>');
    $back = route('customers.journey', ['account' => $lead->account_id, 'lead' => $lead->id, 'stage' => 'estimate', 'appointment' => $visit->id]);

    expect($trail)->toContain('Sales Center', e($back), e($lead->account->display_name), 'aria-current="page"');
    $this->get(route('leads.estimate.present', $visitParameters))->assertOk()->assertDontSee('data-test="page-orientation"', false);
});

test('a priced visit has one next action and a named owner even when the employee revisits another stage', function () {
    $location = Location::factory()->create();
    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create();
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create(['name' => 'Morgan Fields']);
    $reader = User::factory()->withRoleAt(Role::CallCenterAgent, $location)->create();
    $lead = bookableLead($location);
    $visit = bookAppointment($lead, $rep, $owner)->appointment;
    $estimate = estimateFor($lead->fresh(), $rep);
    $url = route('customers.journey', ['account' => $lead->account_id, 'lead' => $lead->id, 'stage' => 'lead', 'appointment' => $visit->id]);
    $presentation = route('leads.estimate.present', ['lead' => $lead, 'estimate' => $estimate, 'appointment' => $visit->id]);

    $this->actingAs($rep)->get($url)->assertOk()->assertSeeInOrder(['Next step', 'Owner', 'Morgan Fields', 'Present the estimate'])
        ->assertSee($presentation)->assertSee('Lead details');
    $this->actingAs($reader)->get($url)->assertOk()->assertSee('Morgan Fields')->assertSee('Present the estimate')
        ->assertDontSee($presentation);
});

test('the next action differentiates multiple drafts, a visit that has ended, and a pending callback', function () {
    $location = Location::factory()->create();
    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create();
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $lead = bookableLead($location);
    $visit = bookAppointment($lead, $rep, $owner)->appointment;
    $lead->refresh();
    estimateFor($lead, $rep);
    estimateFor($lead, $rep);
    expect(LeadJourneyStep::for($lead, $rep)['action'])->toBe('Choose the estimate for this visit');

    $this->travelTo($visit->ends_at->copy()->addHour());
    expect(LeadJourneyStep::for($lead, $rep)['url'])->toBe(route('leads.report', [$lead, $visit]));

    $pendingLead = bookableLead($location, $rep, ['status' => LeadStatus::AppointmentRun]);
    $proposal = Proposal::factory()->forLead($pendingLead)->create(['result' => ProposalResult::Pending, 'follow_up_on' => '2026-12-04']);
    $next = LeadJourneyStep::for($pendingLead, $rep);
    expect($next['owner'])->toBe($rep->name)
        ->and($next['detail'])->toContain('Dec 4, 2026')
        ->and($next['url'])->toEndWith('#estimate-follow-up-'.$proposal->id);
});

test('a draft cannot displace booking and only current estimates can lead a booked visit', function () {
    $location = Location::factory()->create();
    $manager = User::factory()->withRoleAt(Role::LocationManager, $location)->create();
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $lead = bookableLead($location, $manager);
    $estimate = estimateFor($lead, $manager);

    $booking = LeadJourneyStep::for($lead->fresh(), $manager);
    expect($booking['action'])->toBe('Book the appointment')
        ->and($booking['url'])->toEndWith('#lead-appointment');

    $visit = bookAppointment($lead, $rep, $manager)->appointment;
    $estimate->forceFill(['appointment_id' => $visit->id, 'archived_at' => now()])->save();
    $discovery = LeadJourneyStep::forVisit($lead->fresh(), $visit, $rep);
    expect($discovery['action'])->toBe('Review the visit and discovery')
        ->and($discovery['url'])->toEndWith('appointment='.$visit->id.'#discovery');
});

test('a current invitation changes the rep’s next step until the estimate changes', function () {
    config(['mail.customers.enabled' => true, 'mail.customers.to_anyone' => false,
        'mail.customers.test_domains' => ['example.org'], 'mail.mailers.customers.transport' => 'array']);
    Storage::fake('files');
    AgreementWording::factory()->create();
    $location = Location::factory()->create();
    $manager = User::factory()->withRoleAt(Role::LocationManager, $location)->create();
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $lead = bookableLead($location, null, ['inquiry_email' => 'homeowner@example.org']);
    $visit = bookAppointment($lead, $rep, $manager)->appointment;
    $estimate = estimateFor($lead->fresh(), $rep)->refresh();
    $option = $estimate->options->sole();
    $delivery = app(EmailEstimate::class)->handle($estimate, $option->id, EmailEstimate::version($estimate, $option), 'Review', 'Thank you', $rep);

    expect(LeadJourneyStep::for($lead->fresh(), $rep)['action'])->toBe('Review sent estimate');
    $origin = ['from' => 'visits', 'who' => (string) $rep->id];
    $step = LeadJourneyStep::presentation($lead, $visit, $manager, $lead->estimates()->get(), $origin);
    expect($step['action'])->toBe('Review sent estimate')
        ->and($step['url'])->toBe(route('leads.estimate.present', [$lead, $estimate, 'appointment' => $visit->id, ...$origin]));

    $delivery->forceFill(['opened_at' => now()])->save();
    $this->actingAs($rep)->get(route('leads.show', $lead))->assertOk()->assertSee('The customer opened this estimate.');
    $this->travelTo($visit->starts_at);
    runAppointment($lead->fresh(), $rep);
    $this->travelTo($delivery->expiresAt());
    expect(LeadJourneyStep::for($lead->fresh(), $rep)['action'])->toBe('Review expired invitation');
    $this->travelTo($visit->ends_at);
    $delivery->forceFill(['declined_at' => now()])->save();
    $declined = LeadJourneyStep::for($lead->fresh(), $rep);
    expect($declined['action'])->toBe('Review customer feedback')
        ->and($declined['url'])->toBe(route('leads.estimate', [$lead, $estimate]));

    $estimate->increment('draft_revision');
    expect(LeadJourneyStep::for($lead->fresh(), $rep)['action'])->toBe('Present the estimate');
});

test('a customer timeline rejects a visit belonging to a different inquiry', function () {
    $location = Location::factory()->create();
    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create();
    $lead = bookableLead($location);
    $other = bookableLead($location);
    $otherVisit = Appointment::factory()->forLead($other)->create();

    $this->actingAs($owner)->get(route('customers.journey', ['account' => $lead->account_id, 'lead' => $lead->id, 'appointment' => $otherVisit->id]))->assertNotFound();
});
