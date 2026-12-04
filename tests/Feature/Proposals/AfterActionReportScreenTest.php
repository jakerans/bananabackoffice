<?php

use App\Enums\AppointmentState;
use App\Enums\LeadStatus;
use App\Enums\ProposalResult;
use App\Enums\Role;
use App\Models\AgreementWording;
use App\Models\Appointment;
use App\Models\Lead;
use App\Models\Location;
use App\Models\Objection;
use App\Models\Proposal;
use App\Models\SalesLossReason;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * The after-action report page
 * (docs/slice-7-appointment-results-plan.md, step 7c), where what was
 * presented is ticked from the Lead's estimates (step 31e; decision 207).
 *
 * The appointment is on Thursday 8 October 2026 at 3:00 pm Eastern with Sam
 * Sales. Tests start at 4:35 pm that day, just after it ended, with nothing
 * said about it yet.
 */

beforeEach(function () {
    $this->travelTo('2026-10-07 14:00:00');

    $this->lakeview = Location::factory()->create(['name' => 'Lakeview']);
    $this->manager = User::factory()->withRoleAt(Role::LocationManager, $this->lakeview)->create(['name' => 'Morgan Manager']);
    $this->agent = User::factory()->withRoleEverywhere(Role::CallCenterAgent)->create(['name' => 'Casey Caller']);
    $this->sam = User::factory()->withRoleAt(Role::SalesConsultant, $this->lakeview)->create(['name' => 'Sam Sales']);
    $this->riley = User::factory()->withRoleAt(Role::SalesConsultant, $this->lakeview)->create(['name' => 'Riley Rep']);

    $this->price = SalesLossReason::query()->where('name', 'Price')->sole();
    $this->thinking = Objection::query()->where('name', 'Wants to think it over')->sole();

    $this->lead = bookableLead($this->lakeview);
    $this->lead->account->forceFill(['display_name' => 'Pat Customer'])->save();
    $this->appointment = bookAppointment($this->lead, $this->sam, $this->manager)->appointment;

    // Built before the visit: two options, $8,450 and $3,200 (step 31e).
    $this->exterior = estimateFor($this->lead->fresh(), $this->sam, ['Whole exterior' => '8450', 'Front only' => '3200']);
    [$this->wholeExterior, $this->frontOnly] = $this->exterior->options->all();

    $this->travelTo('2026-10-08 20:35:00');
    $this->lead = $this->lead->fresh();
});

/**
 * The report page for an appointment, as a staff member opens it.
 */
function reportPage(User $user, Lead $lead, Appointment $appointment): Testable
{
    return Livewire::actingAs($user)->test('pages::leads.report', ['lead' => $lead, 'appointment' => $appointment]);
}

test('the appointment card, the calendar and the prompt lead to the report once the time has come', function () {
    $report = route('leads.report', [$this->lead, $this->appointment]);

    appointmentCard($this->sam, $this->lead)
        ->assertSeeHtml('data-test="after-action-report-link"')
        ->assertSeeHtml('href="'.$report.'"')
        // The two quick answers are still there.
        ->assertSeeHtml('data-test="close-out-run"')
        ->assertSeeHtml('data-test="close-out-no-show"');

    Livewire::actingAs($this->sam)->test('pages::sales.calendar')->assertSeeHtml('href="'.$report.'"');
    Livewire::actingAs($this->sam)->test('pages::sales.close-out-prompt')->assertSeeHtml('href="'.$report.'"');

    // Someone who may not answer is not offered it.
    appointmentCard($this->agent, $this->lead)->assertDontSeeHtml('data-test="after-action-report-link"');
});

test('who may open the report', function (Closure $person, int $status) {
    $this->actingAs($person($this))->get(route('leads.report', [$this->lead, $this->appointment]))->assertStatus($status);
})->with([
    'the salesperson whose appointment it is' => [fn ($test) => $test->sam, 200],
    'the Location Manager there' => [fn ($test) => $test->manager, 200],
    'a Call Center Agent' => [fn ($test) => $test->agent, 403],
    'another Sales Consultant there' => [fn ($test) => $test->riley, 403],
    'a Sales Consultant somewhere else' => [fn ($test) => User::factory()->withRoleAt(Role::SalesConsultant, Location::factory()->create())->create(), 403],
]);

test('the report is for an appointment of that lead, and nobody signed out reaches it', function () {
    $other = bookableLead($this->lakeview);
    $theirs = Appointment::factory()->forLead($other)->with($this->sam)->create();

    $this->actingAs($this->manager)->get(route('leads.report', [$this->lead, $theirs]))->assertNotFound();

    auth()->logout();

    $this->get(route('leads.report', [$this->lead, $this->appointment]))->assertRedirect(route('login'));
});

test('a visit that has not started or is already answered returns to its appointment stage', function () {
    $this->travelTo('2026-10-08 18:00:00');

    reportPage($this->sam, $this->lead, $this->appointment)->assertRedirect(route('customers.journey', ['account' => $this->lead->account, 'lead' => $this->lead, 'stage' => 'appointment', 'appointment' => $this->appointment]));

    $this->travelTo('2026-10-08 20:35:00');
    runAppointment($this->lead, $this->sam);

    reportPage($this->sam, $this->lead->fresh(), $this->appointment->fresh())->assertRedirect(route('customers.journey', ['account' => $this->lead->account, 'lead' => $this->lead, 'stage' => 'appointment', 'appointment' => $this->appointment]));
});

test('the report asks only what the answers so far make necessary', function () {
    reportPage($this->sam, $this->lead, $this->appointment)
        ->assertSee('After-action report')
        ->assertSee('Pat Customer')
        ->assertSee('1. What happened?')
        ->assertDontSeeHtml('data-test="report-presented"')
        ->assertDontSeeHtml('data-test="report-estimates"')
        ->assertDontSeeHtml('data-test="report-submit"')
        ->set('outcome', 'run')
        ->assertSee('2. Was anything presented?')
        ->assertDontSeeHtml('data-test="report-estimates"')
        ->assertSeeHtml('data-test="report-submit"')
        ->set('presented', 'yes')
        ->assertSee('3. Which estimate was presented?')
        // The estimate as it is: its options' range, and its options by name.
        ->assertSee('Residential Exterior estimate, $3,200 to $8,450')
        ->assertSee('Whole exterior · Front only')
        ->assertDontSee('What became of it?')
        ->set('estimates.'.$this->exterior->id.'.presented', true)
        ->assertSee('What became of it?')
        ->assertDontSeeHtml('data-test="result-option"')
        ->set('estimates.'.$this->exterior->id.'.result', 'sold')
        // Sold for the option the customer chose, never a typed amount.
        ->assertSeeHtml('data-test="result-option"')
        ->assertSee('Front only, $3,200')
        ->assertDontSeeHtml('data-test="result-sold-amount"')
        ->set('estimates.'.$this->exterior->id.'.result', 'lost')
        ->assertSeeHtml('data-test="result-loss-reason"')
        ->assertSeeHtml('data-test="result-objection"')
        ->set('presented', 'no')
        ->assertDontSeeHtml('data-test="report-estimates"')
        ->assertSee('Why was nothing presented? (required)')
        ->assertSee('The appointment will count as run with nothing presented, whatever the reason.')
        ->set('presented', 'yes')
        ->assertDontSeeHtml('data-test="report-no-demo-reason"')
        ->set('presented', 'no')
        ->set('outcome', 'no_show')
        ->assertDontSeeHtml('data-test="report-presented"')
        ->assertSeeHtml('data-test="report-submit"');
});

test('a no-show returns to the customer appointment stage', function () {
    $appointmentStage = route('customers.journey', ['account' => $this->lead->account_id, 'lead' => $this->lead, 'stage' => 'appointment']);
    reportPage($this->sam, $this->lead, $this->appointment)
        ->set('bookReturn', true)
        ->set('outcome', 'no_show')
        ->set('note', 'Nobody home.')
        ->call('submit')
        ->assertHasNoErrors()
        ->assertRedirect($appointmentStage);
    $this->get($appointmentStage)->assertOk()->assertDontSeeHtml('wire:init="openBook"');

    expect($this->appointment->fresh()->state)->toBe(AppointmentState::NoShow);
    expect($this->appointment->fresh()->state_note)->toBe('Nobody home.');
    expect($this->lead->fresh()->status)->toBe(LeadStatus::AppointmentCancelled);
});

test('run, the estimate presented and sold: the whole report in one save', function () {
    reportPage($this->sam, $this->lead, $this->appointment)
        ->set('outcome', 'run')
        ->set('presented', 'yes')
        ->set('estimates.'.$this->exterior->id.'.presented', true)
        ->set('estimates.'.$this->exterior->id.'.result', 'sold')
        ->set('estimates.'.$this->exterior->id.'.optionId', (string) $this->wholeExterior->id)
        ->set('note', 'Signed on the spot.')
        ->call('submit')
        ->assertHasNoErrors()
        ->assertRedirect(route('customers.journey', ['account' => $this->lead->account_id, 'lead' => $this->lead, 'project' => $this->lead->projects()->sole(), 'stage' => 'handoff']));

    expect($this->appointment->fresh()->state)->toBe(AppointmentState::Run);
    expect($this->appointment->fresh()->state_note)->toBe('Signed on the spot.');
    expect(Proposal::query()->sole()->only(['estimate_id', 'estimate_option_id', 'sold_cents']))->toBe(['estimate_id' => $this->exterior->id, 'estimate_option_id' => $this->wholeExterior->id, 'sold_cents' => 845000]);
    expect($this->lead->fresh()->status)->toBe(LeadStatus::Sold);
});

test('two sales at one visit return to the lead to choose which job to hand over', function () {
    $garage = estimateFor($this->lead, $this->sam, ['Garage' => '1200']);

    reportPage($this->sam, $this->lead, $this->appointment)
        ->set('outcome', 'run')
        ->set('presented', 'yes')
        ->set('estimates.'.$this->exterior->id.'.presented', true)
        ->set('estimates.'.$this->exterior->id.'.result', 'sold')
        ->set('estimates.'.$this->exterior->id.'.optionId', (string) $this->wholeExterior->id)
        ->set('estimates.'.$garage->id.'.presented', true)
        ->set('estimates.'.$garage->id.'.result', 'sold')
        ->set('estimates.'.$garage->id.'.optionId', (string) $garage->options->sole()->id)
        ->call('submit')
        ->assertHasNoErrors()
        ->assertRedirect(route('customers.journey', ['account' => $this->lead->account_id, 'lead' => $this->lead, 'stage' => 'handoff']));

    expect($this->lead->projects()->count())->toBe(2);
});

test('a refusal lands on the estimate it is about, and nothing is saved', function () {
    $cabinets = estimateFor($this->lead, $this->sam, ['Cabinets only' => '3200']);

    reportPage($this->sam, $this->lead, $this->appointment)
        ->set('outcome', 'run')
        ->set('presented', 'yes')
        ->set('estimates.'.$this->exterior->id.'.presented', true)
        ->set('estimates.'.$this->exterior->id.'.result', 'pending')
        ->set('estimates.'.$this->exterior->id.'.objectionId', (string) $this->thinking->id)
        ->set('estimates.'.$cabinets->id.'.presented', true)
        ->set('estimates.'.$cabinets->id.'.result', 'sold')
        ->call('submit')
        ->assertHasErrors('estimates.'.$cabinets->id.'.optionId')
        ->assertHasNoErrors('estimates.'.$this->exterior->id.'.optionId')
        ->assertSee('Choose the option the customer chose.')
        ->assertNoRedirect()
        ->set('estimates.'.$cabinets->id.'.result', 'lost')
        ->assertHasNoErrors()
        ->call('submit')
        ->assertHasErrors('estimates.'.$cabinets->id.'.lossReasonId')
        ->assertNoRedirect();

    expect($this->appointment->fresh()->state)->toBe(AppointmentState::Booked);
    expect(Proposal::query()->count())->toBe(0);
    expect($this->lead->fresh()->status)->toBe(LeadStatus::AppointmentBooked);
});

test('something presented with nothing ticked is refused', function () {
    reportPage($this->sam, $this->lead, $this->appointment)
        ->set('outcome', 'run')
        ->set('presented', 'yes')
        ->call('submit')
        ->assertHasErrors('presented')
        ->assertSee('Tick the estimate that was presented, or answer that nothing was.')
        ->assertNoRedirect();

    expect($this->appointment->fresh()->state)->toBe(AppointmentState::Booked);
});

test('with no estimate on the lead, the report says to build it first', function () {
    $lead = bookableLead($this->lakeview);
    $this->travelTo('2026-10-07 14:00:00');
    $appointment = bookAppointment($lead, $this->sam, $this->manager, '2026-10-08', '17:00', 30)->appointment;
    $this->travelTo('2026-10-08 22:00:00');

    reportPage($this->sam, $lead->fresh(), $appointment)
        ->set('outcome', 'run')
        ->set('presented', 'yes')
        ->assertSeeHtml('data-test="report-no-estimates"')
        ->assertSee('There is no estimate to record yet. Your draft will be here when you return.')
        ->assertSee('Create the estimate');
});

test('on a return visit the report lists what is still pending and can sell it', function () {
    runAppointment($this->lead, $this->sam);
    $exterior = addProposal($this->lead->fresh(), $this->sam);

    $second = bookAppointment($this->lead->fresh(), $this->sam, $this->sam, '2026-10-12', '10:00')->appointment;
    $this->travelTo('2026-10-12 15:35:00');

    reportPage($this->sam, $this->lead->fresh(), $second)
        ->set('outcome', 'run')
        ->set('presented', 'yes')
        ->assertSee('From an earlier visit')
        ->assertSee('Whole exterior, $8,450')
        // Recorded by hand before step 31e, and still given its result here.
        ->assertSee('Recorded by hand')
        ->assertSee('New today')
        ->set('existing.'.$exterior->id.'.presented', true)
        ->assertSee('What became of it?')
        ->call('submit')
        // It was presented again, so it needs its result.
        ->assertHasErrors('existing.'.$exterior->id.'.proposalResult')
        ->set('existing.'.$exterior->id.'.result', 'sold')
        ->set('existing.'.$exterior->id.'.soldAmount', '8,000')
        ->call('submit')
        ->assertHasNoErrors()
        ->assertRedirect(route('customers.journey', ['account' => $this->lead->account_id, 'lead' => $this->lead, 'project' => $exterior->fresh()->project, 'stage' => 'handoff']));

    expect($exterior->fresh()->result)->toBe(ProposalResult::Sold);
    expect($exterior->fresh()->sold_cents)->toBe(800000);
    expect($exterior->appointments()->count())->toBe(2);
    // The estimate not ticked was not presented.
    expect(Proposal::query()->count())->toBe(1);
    expect($this->lead->fresh()->status)->toBe(LeadStatus::Sold);
});

test('ending a presentation selects that estimate in a private resumable report and queues the promised callback', function () {
    $this->actingAs($this->sam)->get(route('leads.estimate.present', [$this->lead, $this->exterior, 'appointment' => $this->appointment->id]))
        ->assertOk()->assertSee(route('leads.report', [$this->lead, $this->appointment, 'estimate' => $this->exterior->id]));
    expect(Proposal::count())->toBe(0)->and(DB::table('appointment_report_drafts')->count())->toBe(0);

    $visit = Livewire::withQueryParams(['estimate' => $this->exterior->id])->actingAs($this->sam)->test('pages::leads.report', ['lead' => $this->lead, 'appointment' => $this->appointment]);
    $key = 'estimates.'.$this->exterior->id;
    $visit->assertSet($key.'.presented', true)->set($key.'.result', 'pending')
        ->set($key.'.objectionId', (string) $this->thinking->id)->set($key.'.followUpOn', '2026-10-09')->set('note', 'Asked us to call tomorrow.');
    reportPage($this->manager, $this->lead, $this->appointment)->assertSet('note', '');
    expect($this->appointment->fresh()->state)->toBe(AppointmentState::Booked)->and(Proposal::count())->toBe(0);

    $returnBooking = route('customers.journey', ['account' => $this->lead->account_id, 'lead' => $this->lead->id, 'stage' => 'appointment']);
    reportPage($this->sam, $this->lead, $this->appointment)->assertSet('note', 'Asked us to call tomorrow.')
        ->assertSet($key.'.followUpOn', '2026-10-09')
        ->set($key.'.followUpOn', '2026-10-07')->call('submit')->assertHasErrors($key.'.followUpOn')
        ->set($key.'.followUpOn', '2027-10-09')->call('submit')->assertHasErrors($key.'.followUpOn')
        ->set($key.'.followUpOn', '2026-10-09')->set('bookReturn', true)->call('submit')->assertHasNoErrors()
        ->assertRedirect($returnBooking.'#lead-appointment');
    $this->get($returnBooking)->assertOk()->assertSeeHtml('wire:init="openBook"');
    $this->get($returnBooking)->assertOk()->assertDontSeeHtml('wire:init="openBook"');
    expect($this->lead->appointments()->count())->toBe(1);
    expect(Proposal::query()->sole()->follow_up_on->toDateString())->toBe('2026-10-09')
        ->and(DB::table('appointment_report_drafts')->count())->toBe(0);
    $this->get(route('sales.workspace'))->assertOk()->assertSee('Customer callbacks')->assertSee('Open callback');
    $this->actingAs($this->riley)->get(route('sales.workspace'))->assertDontSee('Open callback');
});

test('an older report tab cannot overwrite a newer private draft or submit it', function () {
    $older = reportPage($this->sam, $this->lead, $this->appointment);
    reportPage($this->sam, $this->lead, $this->appointment)->set('note', 'The current answer');
    $older->set('note', 'Older window')->assertHasErrors('draft');
    $older->set('outcome', 'no_show')->call('submit')->assertHasErrors('draft');
    reportPage($this->sam, $this->lead, $this->appointment)->assertSet('note', 'The current answer');
    expect($this->appointment->fresh()->state)->toBe(AppointmentState::Booked);
});

test('rapid report edits advance one revision per request and submit the last answers together', function () {
    $page = reportPage($this->sam, $this->lead, $this->appointment);
    $page->update(updates: ['outcome' => 'run', 'presented' => 'no', 'noDemoReason' => 'No decision maker present.', 'note' => 'First note'])
        ->assertHasNoErrors()->assertSet('draftRevision', 1)->assertDontSeeHtml('wire:model.live');
    $page->update(calls: [['method' => 'submit', 'params' => [], 'path' => '']], updates: ['noDemoReason' => 'Customer asked to reschedule.', 'note' => 'Final note'])
        ->assertHasNoErrors()->assertRedirect();

    expect($this->appointment->refresh()->state_note)->toBe('Final note')
        ->and($this->appointment->no_demo_reason)->toBe('Customer asked to reschedule.')
        ->and(DB::table('appointment_report_drafts')->count())->toBe(0);
});

test('leaving a report flushes the last edit and reopening recovers the private draft', function () {
    $otherTab = reportPage($this->sam, $this->lead, $this->appointment);
    reportPage($this->sam, $this->lead, $this->appointment)->call('leave')->assertRedirect();
    expect(DB::table('appointment_report_drafts')->count())->toBe(0);
    $key = 'estimates.'.$this->exterior->id;
    reportPage($this->sam, $this->lead, $this->appointment)
        ->update(updates: ['outcome' => 'run', 'presented' => 'yes', $key.'.presented' => true, $key.'.result' => 'pending'])
        ->assertDontSeeHtml('wire:model.live')
        ->update(calls: [['method' => 'leave', 'params' => [], 'path' => '']], updates: [$key.'.objectionId' => (string) $this->thinking->id, 'note' => 'Call on Friday.'])
        ->assertHasNoErrors()->assertRedirect(route('customers.journey', ['account' => $this->lead->account_id, 'lead' => $this->lead->id, 'stage' => 'appointment', 'appointment' => $this->appointment->id]));

    $otherTab->update(calls: [['method' => 'leave', 'params' => [], 'path' => '']], updates: ['note' => 'Stale note'])
        ->assertHasErrors('draft')->assertNoRedirect();
    reportPage($this->sam, $this->lead, $this->appointment)->assertSet('draftRevision', 2)->assertSet('note', 'Call on Friday.')
        ->assertSet($key.'.objectionId', (string) $this->thinking->id)->assertSet($key.'.result', 'pending');
    expect($this->appointment->refresh()->state)->toBe(AppointmentState::Booked)->and(Proposal::count())->toBe(0);
});

test('a supplied visit must match the selected lead for estimates and presentations', function () {
    $other = bookableLead($this->lakeview);
    $elsewhere = Appointment::factory()->forLead($other)->with($this->sam)->create();
    $this->actingAs($this->sam)->get(route('leads.estimate.present', [$this->lead, $this->exterior, 'appointment' => $elsewhere->id]))->assertNotFound();
    $this->get(route('leads.estimate', [$this->lead, $this->exterior, 'appointment' => $elsewhere->id]))->assertNotFound();
});

test('opening a linked estimate directly keeps its overdue visit through presentation and report without offering a late signature', function () {
    $this->exterior->forceFill(['appointment_id' => $this->appointment->id])->save();
    AgreementWording::factory()->create();
    $this->travelTo('2026-10-09 20:35:00');

    $this->actingAs($this->sam)->get(route('leads.estimate', [$this->lead, $this->exterior]))
        ->assertOk()->assertSee(route('leads.estimate.present', [$this->lead, $this->exterior, 'appointment' => $this->appointment->id]))
        ->assertSee(route('customers.journey', ['account' => $this->lead->account_id, 'lead' => $this->lead->id, 'stage' => 'estimate', 'appointment' => $this->appointment->id]));
    $this->get(route('leads.estimate.present', [$this->lead, $this->exterior]))
        ->assertOk()->assertSee(route('leads.report', [$this->lead, $this->appointment, 'estimate' => $this->exterior->id]))
        ->assertDontSee('Accept this option');
    $this->actingAs($this->riley)->get(route('leads.estimate.present', [$this->lead, $this->exterior]))
        ->assertOk()->assertDontSee('data-test="finish-presentation"', false);
});

test('an estimate on a different visit cannot be signed or selected by this report even when both visits belong to the lead', function () {
    $otherVisit = Appointment::factory()->forLead($this->lead)->with($this->sam)->at(now(), 45)->create();
    $this->exterior->forceFill(['appointment_id' => $otherVisit->id])->save();
    $wrongContext = ['appointment' => $this->appointment->id];

    $this->actingAs($this->sam)->get(route('leads.estimate', [$this->lead, $this->exterior, ...$wrongContext]))->assertNotFound();
    $this->get(route('leads.estimate.present', [$this->lead, $this->exterior, ...$wrongContext]))->assertNotFound();
    $this->get(route('leads.estimate.sign', [$this->lead, $this->exterior, $this->frontOnly, ...$wrongContext]))->assertNotFound();
    $this->get(route('leads.report', [$this->lead, $this->appointment, 'estimate' => $this->exterior->id]))->assertNotFound();
    $key = 'estimates.'.$this->exterior->id;
    reportPage($this->sam, $this->lead, $this->appointment)->assertSet('estimates', [])
        ->set('outcome', 'run')->set('presented', 'yes')->set($key.'.presented', true)->set($key.'.result', 'pending')
        ->call('submit')->assertHasErrors($key.'.estimate');
    expect($this->appointment->refresh()->state)->toBe(AppointmentState::Booked)->and(Proposal::count())->toBe(0);
});

test('a legacy draft resolves its unique matching visit without guessing between two possible bookings', function () {
    $this->travelTo('2026-10-09 18:00:00');
    $present = route('leads.estimate.present', [$this->lead, $this->exterior]);
    $this->actingAs($this->sam)->get($present)->assertOk()
        ->assertSee(route('leads.report', [$this->lead, $this->appointment, 'estimate' => $this->exterior->id]));

    Appointment::factory()->forLead($this->lead)->with($this->sam)->at(now()->subHour(), 45)->create();
    $this->get($present)->assertOk()->assertDontSee('data-test="finish-presentation"', false)->assertDontSee('Accept this option');
    $this->get(route('leads.report', [$this->lead, $this->appointment, 'estimate' => $this->exterior->id]))->assertNotFound();
});

test('an overdue report cannot list or record a pending estimate first presented at a later visit', function () {
    $this->travelTo('2026-10-12 18:00:00');
    $later = Appointment::factory()->forLead($this->lead)->with($this->sam)->at(now()->subHour(), 45)->create(['state' => AppointmentState::Run]);
    $proposal = presentEstimate($this->exterior, $this->sam, [$later->id]);
    $key = 'existing.'.$proposal->id;

    reportPage($this->sam, $this->lead->fresh(), $this->appointment)->assertSet('existing', [])
        ->set('outcome', 'run')->set('presented', 'yes')->set($key.'.presented', true)->set($key.'.result', 'pending')
        ->call('submit')->assertHasErrors($key.'.presented');
    expect($this->appointment->refresh()->state)->toBe(AppointmentState::Booked)
        ->and($proposal->appointments()->pluck('appointments.id')->all())->toBe([$later->id]);
});

test('a return appointment resumes only its own draft estimate', function () {
    runAppointment($this->lead, $this->sam);
    $second = bookAppointment($this->lead->fresh(), $this->sam, $this->sam, '2026-10-12', '10:00')->appointment;
    expect($this->exterior->belongsToVisit($second))->toBeFalse();
    $page = Livewire::actingAs($this->sam)->test('pages::leads.proposals', ['lead' => $this->lead->fresh(), 'journeyAccountId' => $this->lead->account_id, 'journeyAppointmentId' => $second->id]);
    $page->set('estimateType', $this->exterior->estimate_type->value)->call('start')->assertHasNoErrors();
    $draft = $this->lead->estimates()->where('appointment_id', $second->id)->sole();
    expect($draft->belongsToVisit($second))->toBeTrue()->and($this->exterior->belongsToVisit($second))->toBeFalse();
    $page->assertRedirect(route('leads.estimate', [$this->lead, $draft, 'appointment' => $second->id]));
});

test('someone who may not answer cannot save the report, whatever the browser sends', function () {
    reportPage($this->agent, $this->lead, $this->appointment)->assertForbidden();

    // Riley can see the Lead's Location but it is not their appointment.
    reportPage($this->riley, $this->lead, $this->appointment)->assertForbidden();

    expect($this->appointment->fresh()->state)->toBe(AppointmentState::Booked);
});
