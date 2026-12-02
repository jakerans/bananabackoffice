<?php

use App\Enums\LeadStatus;
use App\Enums\ProposalResult;
use App\Enums\Role;
use App\Models\Appointment;
use App\Models\Location;
use App\Models\Proposal;
use App\Models\User;
use App\Support\Customers\LeadJourneyStep;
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

test('a customer timeline rejects a visit belonging to a different inquiry', function () {
    $location = Location::factory()->create();
    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create();
    $lead = bookableLead($location);
    $other = bookableLead($location);
    $otherVisit = Appointment::factory()->forLead($other)->create();

    $this->actingAs($owner)->get(route('customers.journey', ['account' => $lead->account_id, 'lead' => $lead->id, 'appointment' => $otherVisit->id]))->assertNotFound();
});
