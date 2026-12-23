<?php

use App\Actions\Agreements\SignAgreement;
use App\Actions\Estimates\StartEstimate;
use App\Actions\Proposals\RecordProposalResult;
use App\Actions\Proposals\SubmitAfterActionReport;
use App\Enums\EstimateType;
use App\Enums\Role;
use App\Models\AgreementWording;
use App\Models\Appointment;
use App\Models\Estimate;
use App\Models\Location;
use App\Models\User;
use App\Support\Customers\LeadJourneyStep;
use App\Support\Projects\JobJourneyStep;
use Livewire\Livewire;

/*
 * Sales > Workspace > Today, step 34a (docs/slice-34-sales-workspace-plan.md;
 * decision 212): the salesperson's day, today and the next seven days, with
 * each estimate and what is left to do.
 *
 * It is Thursday 8 October 2026; times are Eastern. Sam Sales has an
 * appointment at 3:00 pm today with an estimate presented and pending, one
 * tomorrow with no estimate, and one in ten days, which is not shown.
 */

beforeEach(function () {
    $this->travelTo('2026-10-06 14:00:00');

    $this->lakeview = Location::factory()->create(['name' => 'Lakeview']);
    $this->manager = User::factory()->withRoleAt(Role::LocationManager, $this->lakeview)->create(['name' => 'Morgan Manager']);
    $this->sam = User::factory()->withRoleAt(Role::SalesConsultant, $this->lakeview)->create(['name' => 'Sam Sales']);
    $this->riley = User::factory()->withRoleAt(Role::SalesConsultant, $this->lakeview)->create(['name' => 'Riley Sales']);

    $this->today = bookableLead($this->lakeview);
    $this->todayAppointment = bookAppointment($this->today, $this->sam, $this->manager, '2026-10-08', '15:00')->appointment;
    $this->estimate = estimateFor($this->today->fresh(), $this->sam, ['Whole exterior' => '8450', 'Front only' => '3200']);

    $this->tomorrow = bookableLead($this->lakeview);
    $this->tomorrowAppointment = bookAppointment($this->tomorrow, $this->sam, $this->manager, '2026-10-09', '10:00')->appointment;

    $this->later = bookableLead($this->lakeview);
    $this->laterAppointment = bookAppointment($this->later, $this->sam, $this->manager, '2026-10-18', '10:00')->appointment;

    $this->rileys = bookableLead($this->lakeview);
    $this->rileysAppointment = bookAppointment($this->rileys, $this->riley, $this->manager, '2026-10-08', '11:00')->appointment;

    $this->travelTo('2026-10-08 14:00:00');
});

test('the salesperson sees today, then the coming days, with each estimate and what is left to do', function () {
    $this->actingAs($this->sam)->get(route('sales.workspace'))->assertOk()
        ->assertSeeHtml('id="sales-overdue-reports"')
        ->assertSeeInOrder(['Today', '3:00 PM', 'Upcoming', 'Residential Exterior estimate', '$3,200 to $8,450', 'Built, not presented', 'Tomorrow', '10:00 AM', 'No estimate yet.'])
        ->assertSee(route('leads.estimate.present', [$this->today, $this->estimate]), false)
        ->assertSee(route('customers.journey', ['account' => $this->today->account_id, 'lead' => $this->today, 'stage' => 'estimate']))
        ->assertSee('Resume visit')
        ->assertSee(route('customers.journey', ['account' => $this->tomorrow->account_id, 'lead' => $this->tomorrow, 'stage' => 'appointment']))
        ->assertSee('Start visit')
        ->assertSee('data-test="workspace-appointment-'.$this->todayAppointment->id.'"', false)
        ->assertDontSee('data-test="workspace-appointment-'.$this->laterAppointment->id.'"', false)
        // Someone else's appointment is not theirs to see.
        ->assertDontSee('data-test="workspace-appointment-'.$this->rileysAppointment->id.'"', false)
        ->assertDontSee('data-test="workspace-who"', false);
});

test('an estimate opened from a filtered sales day returns to the same visit after preview', function () {
    $day = route('sales.workspace', ['who' => $this->sam->id]);
    $visit = $this->todayAppointment->id;
    $parameters = [$this->today, $this->estimate, 'appointment' => $visit, 'from' => 'visits', 'who' => $this->sam->id];
    $editor = route('leads.estimate', $parameters);
    $preview = route('leads.estimate.present', $parameters);

    $this->actingAs($this->manager)->get($day)->assertOk()
        ->assertSeeHtml('id="visit-'.$visit.'"')->assertSee($editor);
    $this->get($editor)->assertOk()->assertSee('Back to Sales visits')
        ->assertSeeHtml('href="'.e($day.'#visit-'.$visit).'" data-test="estimate-return"')
        ->assertSee($preview);
    $this->get($preview)->assertOk()->assertSee($editor)->assertDontSee('data-test="primary-navigation"', false);
});

test('Home, the customer and Sales visits resume a pending presentation for the booked return appointment', function () {
    $this->travelTo('2026-10-08 19:30:00');
    runAppointment($this->today->fresh(), $this->sam);
    presentEstimate($this->estimate, $this->sam, [$this->todayAppointment->id]);
    $return = bookAppointment($this->today->fresh(), $this->sam, $this->sam, '2026-10-09', '15:00')->appointment;
    app(StartEstimate::class)->handle($this->today->fresh(), EstimateType::ResidentialInterior->value, $this->sam, $return->id);
    AgreementWording::factory()->create();

    $this->travelTo($return->starts_at->copy()->subMinute());
    $presentation = route('leads.estimate.present', [$this->today, $this->estimate, 'appointment' => $return->id]);
    $journey = route('customers.journey', ['account' => $return->account_id, 'lead' => $this->today, 'stage' => 'appointment', 'appointment' => $return->id]);
    expect(LeadJourneyStep::for($this->today->fresh(), $this->sam)['url'])->toBe($presentation);
    foreach ([route('dashboard'), $journey, route('sales.workspace')] as $entry) {
        $this->actingAs($this->sam)->get($entry)->assertOk()->assertSee($presentation)->assertSee('Present the estimate');
    }
    $this->get(route('sales.calendar'))->assertOk()->assertSee($journey);
    $reader = User::factory()->withRoleAt(Role::CallCenterAgent, $this->lakeview)->create();
    $this->actingAs($reader)->get($journey)->assertOk()->assertDontSee($presentation);
    $this->get($presentation)->assertOk()->assertDontSee('Signing opens')->assertDontSee('Accept this option');
    $this->actingAs($this->riley)->get(route('sales.workspace'))->assertOk()->assertDontSee($presentation);

    $page = Livewire::actingAs($this->sam)->withQueryParams(['appointment' => $return->id])
        ->test('pages::leads.estimate-present', ['lead' => $this->today->fresh(), 'estimate' => $this->estimate])
        ->assertSee('Signing opens at your appointment on Fri, Oct 9 at 3:00 PM EDT.')
        ->assertSee('Check signing availability')->assertDontSee('Accept this option');

    $this->travelTo($return->starts_at);
    $page->call('$refresh')->assertDontSee('Check signing availability')->assertSee('Accept this option')
        ->assertSeeHtml(route('leads.estimate.sign', [$this->today, $this->estimate, $this->estimate->options->first(), 'appointment' => $return->id]));
});

test('Home resumes an unfinished return and follows the signed job through its report and handoff', function (bool $managerSentHandoff) {
    $this->travelTo('2026-10-08 19:30:00');
    runAppointment($this->today->fresh(), $this->sam);
    $proposal = presentEstimate($this->estimate, $this->sam, [$this->todayAppointment->id]);
    $proposal->forceFill(['follow_up_on' => '2026-10-09'])->save();
    $return = bookAppointment($this->today->fresh(), $this->sam, $this->sam, '2026-10-09', '15:00')->appointment;
    AgreementWording::factory()->create();
    $this->travelTo($return->ends_at->copy()->addHour());
    runAppointment($this->tomorrow->fresh(), $this->sam);
    $presentation = route('leads.estimate.present', [$this->today, $this->estimate, 'appointment' => $return->id]);
    $report = route('leads.report', [$this->today, $return]);
    $this->actingAs($this->sam)->get(route('dashboard'))->assertOk()
        ->assertSeeInOrder(['Return visit · Oct 9, 3:00 PM EDT', $presentation, 'Resume visit', '#estimate-follow-up-'.$proposal->id])
        ->assertDontSee('Call about the estimate');
    $this->get($presentation)->assertOk()->assertSee('Accept this option');
    $this->actingAs($this->riley)->get(route('dashboard'))->assertOk()->assertDontSee($presentation);

    $agreement = app(SignAgreement::class)->handle($this->today->fresh(), $this->estimate, $this->estimate->options->last(), 'Pat Customer',
        true, [array_fill(0, 12, [0.5, 0.5])], $this->sam, appointmentId: $return->id);
    $job = $agreement->proposal->project;
    $handoff = route('projects.handoff', $job);
    $this->travelTo($return->ends_at->copy()->addDays(3));
    $this->actingAs($this->sam)->get(route('dashboard'))->assertOk()->assertSee('Finish visit report')->assertSee($report)
        ->assertDontSee($handoff)->assertDontSee($presentation)->assertDontSee('#estimate-follow-up-'.$proposal->id);
    if ($managerSentHandoff) {
        completeHandoff($job, $this->manager);
        $this->get(route('dashboard'))->assertOk()->assertSee('Finish visit report')->assertSee($report)->assertDontSee($handoff);
    }
    app(SubmitAfterActionReport::class)->handle($this->today->fresh(), $return, [], $this->sam);
    if (! $managerSentHandoff) {
        $this->get(route('dashboard'))->assertOk()->assertSee('Complete sales handoff')->assertSee($handoff)->assertDontSee($report);
        completeHandoff($job, $this->sam);
    }
    $this->actingAs($this->riley)->get(route('dashboard'))->assertOk()->assertDontSee($report)->assertDontSee($handoff);

    $this->actingAs($this->sam)->get(route('dashboard'))->assertOk()->assertDontSee($handoff)->assertDontSee($report);
    $production = User::factory()->withRoleAt(Role::ProductionManager, $this->lakeview)->create();
    $review = JobJourneyStep::reviewHandoffUrl($job->fresh(), ['queue' => 'home']);
    $this->actingAs($production)->get(route('dashboard'))->assertOk()->assertSee($review)->assertSee('Review signed scope')
        ->assertSee('Handoff from '.($managerSentHandoff ? $this->manager->name : $this->sam->name))->assertSee('Finance');
    $this->get($review)->assertOk()->assertSee('Signed option')->assertSee($this->estimate->options->last()->name)
        ->assertDontSee('Take this job');
})->with(['salesperson finishes both' => false, 'manager sends handoff before report' => true]);

test('a return from an earlier local day goes to its report and leaves Home when closed', function (string $time, string $displayTime) {
    $this->travelTo('2026-10-08 19:30:00');
    runAppointment($this->today->fresh(), $this->sam);
    presentEstimate($this->estimate, $this->sam, [$this->todayAppointment->id]);
    $return = bookAppointment($this->today->fresh(), $this->sam, $this->sam, '2026-10-09', $time)->appointment;
    $this->travelTo('2026-10-10 04:01:00');
    runAppointment($this->tomorrow->fresh(), $this->sam);
    $report = route('leads.report', [$this->today, $return]);
    $presentation = route('leads.estimate.present', [$this->today, $this->estimate, 'appointment' => $return->id]);
    $this->actingAs($this->sam)->get(route('dashboard'))->assertOk()
        ->assertSeeInOrder(['Return visit · Oct 9, '.$displayTime.' EDT', $report, 'Finish visit report'])->assertDontSee($presentation);
    $this->get($presentation)->assertOk()->assertDontSee('Accept this option');

    app(SubmitAfterActionReport::class)->handle($this->today->fresh(), $return, ['outcome' => 'no_show'], $this->sam);
    $this->get(route('dashboard'))->assertOk()->assertDontSee($report)->assertDontSee($presentation);
})->with(['ended yesterday' => ['15:00', '3:00 PM'], 'spans midnight' => ['23:30', '11:30 PM']]);

test('signing after the visit report takes Home straight to the exact handoff', function () {
    $this->travelTo('2026-10-08 20:30:00');
    runAppointment($this->today->fresh(), $this->sam);
    presentEstimate($this->estimate, $this->sam, [$this->todayAppointment->id]);
    AgreementWording::factory()->create();
    $agreement = app(SignAgreement::class)->handle($this->today->fresh(), $this->estimate, $this->estimate->options->last(), 'Pat Customer',
        true, [array_fill(0, 12, [0.5, 0.5])], $this->sam, appointmentId: $this->todayAppointment->id);

    $this->actingAs($this->sam)->get(route('dashboard'))->assertOk()
        ->assertSee(route('projects.handoff', $agreement->proposal->project))->assertSee('Complete sales handoff')
        ->assertDontSee(route('leads.report', [$this->today, $this->todayAppointment]));
});

test('a return visit offers its eligible presentations by name and leaves earlier unrelated drafts in history', function () {
    $other = estimateFor($this->today->fresh(), $this->sam, ['Porch railings' => '500']);
    $priorDraft = estimateFor($this->today->fresh(), $this->sam, ['Old unpresented draft' => '900']);
    $priorDraft->forceFill(['appointment_id' => $this->todayAppointment->id])->save();
    $this->travelTo('2026-10-08 19:30:00');
    runAppointment($this->today->fresh(), $this->sam);
    $return = bookAppointment($this->today->fresh(), $this->sam, $this->sam, '2026-10-09', '15:00')->appointment;
    expect(LeadJourneyStep::for($this->today->fresh(), $this->sam)['action'])->toBe('Review the visit and discovery');
    presentEstimate($this->estimate, $this->sam, [$this->todayAppointment->id]);
    presentEstimate($other, $this->sam, [$this->todayAppointment->id]);
    $this->travelTo($return->starts_at->copy()->subHour());

    $stage = route('customers.journey', ['account' => $return->account_id, 'lead' => $this->today, 'stage' => 'estimate', 'appointment' => $return->id]);
    $choice = $stage.'#visit-presentations';
    expect(LeadJourneyStep::for($this->today->fresh(), $this->sam)['url'])->toBe($choice);
    $this->actingAs($this->sam)->get(route('dashboard'))->assertOk()->assertSee($choice);
    $this->get(route('sales.workspace'))->assertOk()->assertSee($choice)->assertSee('Choose the estimate for this visit');
    $present = fn (Estimate $estimate): string => route('leads.estimate.present', [$this->today, $estimate, 'appointment' => $return->id]);
    $this->get($stage)->assertOk()->assertSeeHtml('id="visit-presentations"')->assertSee('Choose an estimate to present')
        ->assertSee('Present #'.$this->estimate->id.' · Whole exterior / Front only')->assertSee($present($this->estimate))
        ->assertSee('Present #'.$other->id.' · Porch railings')->assertSee($present($other))->assertDontSee($present($priorDraft));
    $this->get($present($priorDraft))->assertNotFound();
});

test('the day follows the appointment: going on, report due, and the rest after signing', function () {
    $this->travelTo('2026-10-08 19:30:00');

    $this->actingAs($this->sam)->get(route('sales.workspace'))->assertOk()->assertSee('Going on now');

    $this->travelTo('2026-10-08 21:00:00');

    $this->actingAs($this->sam)->get(route('sales.workspace'))->assertOk()
        ->assertSee('Report due')
        ->assertSee('data-test="workspace-report-'.$this->todayAppointment->id.'"', false);

    $this->travelTo('2026-10-08 19:30:00');
    AgreementWording::factory()->create();
    $otherDraft = estimateFor($this->today->fresh(), $this->sam, ['Optional deck' => '800']);
    app(SignAgreement::class)->handle($this->today->fresh(), $this->estimate, $this->estimate->options->last(), 'Pat Customer', true, [array_fill(0, 12, [0.5, 0.5])], $this->sam);

    $this->actingAs($this->sam)->get(route('sales.workspace'))->assertOk()
        ->assertSeeInOrder(['Signed. Finish the report', 'Signed: Front only, $3,200'])
        ->assertSee(route('leads.report', [$this->today, $this->todayAppointment]), false)
        ->assertDontSee('data-test="workspace-present-'.$this->estimate->id.'"', false);

    $this->travelTo('2026-10-09 18:00:00');
    $this->get(route('sales.workspace'))->assertOk()
        ->assertSee('Finish visit report')
        ->assertSeeHtml(route('leads.report', [$this->today, $this->todayAppointment]))
        ->assertDontSeeHtml(route('leads.estimate.present', [$this->today, $otherDraft, 'appointment' => $this->todayAppointment->id]));
});

test('a report left from an earlier day is listed first', function () {
    $this->travelTo('2026-10-09 18:00:00');
    AgreementWording::factory()->create();
    $visit = $this->todayAppointment;
    $presentation = route('leads.estimate.present', [$this->today, $this->estimate, 'appointment' => $visit->id]);
    $customer = route('customers.journey', ['account' => $visit->account_id, 'lead' => $this->today->id, 'stage' => 'appointment', 'appointment' => $visit->id]);

    $this->actingAs($this->sam)->get(route('sales.workspace'))->assertOk()
        ->assertSeeHtml('href="#sales-appointments"')
        ->assertSeeHtml('id="sales-appointments"')
        ->assertSee($customer)
        ->assertSeeHtml($presentation)
        ->assertSeeHtml(route('leads.report', [$this->today, $visit]))
        ->assertSeeInOrder(['Visit reports due', 'Thu, Oct 8 at 3:00 PM', 'Present estimate', 'Finish visit report', 'Today', '10:00 AM']);

    $this->get($customer)->assertOk()->assertSeeHtml('data-test="customer-journey"');
    $this->get($presentation)->assertOk()->assertSee('Whole exterior')->assertSee('Front only')
        ->assertDontSeeHtml('data-test="accept-'.$this->estimate->options->first()->id.'"');
});

test('an overdue visit offers each of its priced estimates by name and omits drafts that cannot be presented', function () {
    $visit = $this->todayAppointment;
    $second = estimateFor($this->today->fresh(), $this->sam, ['Trim and doors' => '1850']);
    $this->estimate->forceFill(['appointment_id' => $visit->id])->save();
    $second->forceFill(['appointment_id' => $visit->id])->save();
    $empty = app(StartEstimate::class)->handle($this->today->fresh(), EstimateType::ResidentialExterior->value, $this->sam, $visit->id);
    $otherVisit = Appointment::factory()->forLead($this->today)->with($this->sam)->at(now()->addWeeks(2))->create();
    $elsewhere = estimateFor($this->today->fresh(), $this->sam, ['Separate visit' => '900']);
    $elsewhere->forceFill(['appointment_id' => $otherVisit->id])->save();
    $ambiguous = estimateFor($this->today->fresh(), $this->sam, ['Older draft without a visit' => '1950']);

    $present = fn (Estimate $estimate): string => route('leads.estimate.present', [$this->today, $estimate, 'appointment' => $visit->id]);
    $this->actingAs($this->sam)->get(route('sales.workspace'))->assertOk()
        ->assertSeeHtml($present($second))->assertDontSeeHtml($present($ambiguous))
        ->assertSee('View all estimates for this inquiry');

    $this->travelTo('2026-10-09 18:00:00');
    $this->actingAs($this->manager)->get(route('sales.workspace', ['who' => (string) $this->sam->id]))->assertOk()
        ->assertSee('Choose an estimate to present')
        ->assertSee('Whole exterior')->assertSee('Front only')->assertSee('Trim and doors')
        ->assertSeeHtml($present($this->estimate))->assertSeeHtml($present($second))
        ->assertDontSeeHtml($present($empty))->assertDontSeeHtml($present($elsewhere))->assertDontSeeHtml($present($ambiguous));
});

test('reassigning the inquiry removes the old salesperson’s overdue presentation and report actions', function () {
    $visit = $this->todayAppointment;
    $this->today->forceFill(['assigned_user_id' => $this->riley->id])->save();
    $this->travelTo('2026-10-09 18:00:00');

    $this->actingAs($this->sam)->get(route('sales.workspace'))->assertOk()
        ->assertDontSee(route('customers.journey', ['account' => $visit->account_id, 'lead' => $this->today->id, 'stage' => 'appointment', 'appointment' => $visit->id]))
        ->assertDontSeeHtml(route('leads.estimate.present', [$this->today, $this->estimate, 'appointment' => $visit->id]))
        ->assertDontSeeHtml(route('leads.report', [$this->today, $visit]));
});

test('the booked visit keeps another visit’s estimate in the inquiry history', function () {
    $prior = Appointment::factory()->forLead($this->today)->with($this->sam)->at(now()->subWeek())->create();
    $this->estimate->forceFill(['appointment_id' => $prior->id])->save();

    $this->actingAs($this->sam)->get(route('sales.workspace'))->assertOk()
        ->assertDontSeeHtml('data-test="workspace-present-'.$this->estimate->id.'"')
        ->assertSee('View all estimates for this inquiry')
        ->assertSee('Create estimate');
});

test('an estimate sold without signing, presented or lost reads so', function () {
    $this->travelTo('2026-10-08 21:00:00');
    runAppointment($this->today->fresh(), $this->sam);
    $proposal = presentEstimate($this->estimate, $this->sam);

    $this->actingAs($this->sam)->get(route('sales.workspace'))->assertOk()->assertSee('Presented, pending')->assertSee('Run');

    app(RecordProposalResult::class)->handle($this->today->fresh(), $proposal, 'sold', ['optionId' => $this->estimate->options->first()->id], $this->sam);

    $this->actingAs($this->sam)->get(route('sales.workspace'))->assertOk()->assertSee('Sold: Whole exterior, $8,450');
});

test('a manager sees their own day, everyone\'s at their Locations, or one salesperson\'s', function () {
    Livewire::actingAs($this->manager)->test('pages::sales.workspace')
        ->assertSeeHtml('data-test="workspace-who"')
        ->assertSee('Sam Sales')
        ->assertSeeHtml('data-test="workspace-empty"')
        ->assertSeeHtml('id="sales-overdue-reports"')
        ->assertSee('View team visits')
        ->set('who', 'everyone')
        ->assertDontSee('View team visits')
        ->assertSeeHtml('data-test="workspace-appointment-'.$this->todayAppointment->id.'"')
        ->assertSeeHtml('data-test="workspace-appointment-'.$this->rileysAppointment->id.'"')
        ->set('who', (string) $this->riley->id)
        ->assertSeeHtml('data-test="workspace-appointment-'.$this->rileysAppointment->id.'"')
        ->assertDontSeeHtml('data-test="workspace-appointment-'.$this->todayAppointment->id.'"');
});

test('a salesperson cannot look at someone else\'s day, and the page is for Sales only', function () {
    Livewire::actingAs($this->sam)->test('pages::sales.workspace', ['who' => (string) $this->riley->id])
        ->assertSeeHtml('data-test="workspace-appointment-'.$this->todayAppointment->id.'"')
        ->assertDontSeeHtml('data-test="workspace-appointment-'.$this->rileysAppointment->id.'"');

    // Another Location's manager sees none of these.
    $elsewhere = User::factory()->withRoleAt(Role::LocationManager, Location::factory()->create())->create();
    Livewire::actingAs($elsewhere)->test('pages::sales.workspace', ['who' => 'everyone'])->assertSeeHtml('data-test="workspace-empty"');

    $this->actingAs(User::factory()->withRoleEverywhere(Role::CallCenterAgent)->create())->get(route('sales.workspace'))->assertForbidden();
});

test('Sales opens the Workspace on Today, and Commissions opens My pay', function () {
    $this->actingAs($this->sam)->get(route('sales.workspace'))->assertOk()
        ->assertSee(route('pay'), false)
        ->assertSee('Commissions');
});
