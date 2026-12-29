<?php

use App\Actions\Agreements\SignAgreement;
use App\Actions\Estimates\SaveHomeownerPresentation;
use App\Actions\Projects\AwardWorkPackage;
use App\Actions\Projects\ChangeWorkPackages;
use App\Actions\Projects\RecordPayments;
use App\Actions\Projects\TakeProject;
use App\Actions\Proposals\CorrectProposalResult;
use App\Actions\Proposals\RecordProposalResult;
use App\Actions\Subcontractors\RecordCompliance;
use App\Enums\AppointmentState;
use App\Enums\AuditAction;
use App\Enums\LeadStatus;
use App\Enums\ProposalResult;
use App\Enums\Role;
use App\Enums\SubcontractorStanding;
use App\Mail\SignedAgreementCopy;
use App\Models\Agreement;
use App\Models\AgreementWording;
use App\Models\AuditEvent;
use App\Models\ComplianceRequirement;
use App\Models\Estimate;
use App\Models\EstimateArea;
use App\Models\EstimateLineItem;
use App\Models\Location;
use App\Models\Objection;
use App\Models\Proposal;
use App\Models\Subcontractor;
use App\Models\User;
use App\Support\Pricing\EstimatePricing;
use App\Support\Projects\HandoffDraft;
use App\Support\Projects\WorkFromEstimate;
use Dom\HTMLDocument;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * Signing the agreement, step 33b (docs/slice-33-agreement-plan.md;
 * decisions 210 and 211). Made-up wording and prices only.
 *
 * Sam Sales's appointment with the customer is on Thursday 8 October 2026 at
 * 3:00 pm Eastern; the tests start at 3:30 pm, while it is going on, before
 * anyone has marked it run. The estimate has two options, $8,450 and $3,200;
 * Lakeview asks for a 50% deposit.
 */

/**
 * A few lines drawn in the signature box.
 *
 * @return list<list<array{0: float, 1: float}>>
 */
function drawnSignature(): array
{
    return [
        array_map(fn (int $step): array => [round(0.1 + $step * 0.05, 2), round(0.5 + ($step % 2) * 0.1, 2)], range(0, 9)),
        [[0.7, 0.4], [0.8, 0.6]],
    ];
}

function signFor(Estimate $estimate, int $optionId, User $by, array $overrides = []): Agreement
{
    $lead = $estimate->lead()->firstOrFail();

    return app(SignAgreement::class)->handle(
        $lead,
        $estimate,
        $estimate->options()->findOrFail($optionId),
        $overrides['name'] ?? 'Pat Customer',
        $overrides['agreed'] ?? true,
        array_key_exists('signature', $overrides) ? $overrides['signature'] : drawnSignature(),
        $by,
    );
}

beforeEach(function () {
    $this->travelTo('2026-10-07 14:00:00');

    $this->lakeview = Location::factory()->create(['name' => 'Lakeview']);
    $this->manager = User::factory()->withRoleAt(Role::LocationManager, $this->lakeview)->create(['name' => 'Morgan Manager']);
    $this->agent = User::factory()->withRoleEverywhere(Role::CallCenterAgent)->create(['name' => 'Casey Caller']);
    $this->sam = User::factory()->withRoleAt(Role::SalesConsultant, $this->lakeview)->create(['name' => 'Sam Sales']);

    $this->lead = bookableLead($this->lakeview);
    $this->lead->account->forceFill(['display_name' => 'Pat Customer'])->save();
    $this->appointment = bookAppointment($this->lead, $this->sam, $this->manager)->appointment;
    $this->estimate = estimateFor($this->lead->fresh(), $this->sam, ['Whole exterior' => '8450', 'Front only' => '3200']);
    [$this->wholeExterior, $this->frontOnly] = $this->estimate->options->all();
    $this->wording = AgreementWording::factory()->create();

    $this->travelTo('2026-10-08 19:30:00');
    $this->lead = $this->lead->fresh();
});

test('a saved price that disagrees with the scope cannot be signed or advance the visit', function () {
    $this->frontOnly->forceFill(['total_cents' => 319999])->save();
    expect(fn () => signFor($this->estimate, $this->frontOnly->id, $this->sam))
        ->toThrow(ValidationException::class, 'The total has changed.');
    expect(Agreement::query()->exists())->toBeFalse()
        ->and(Proposal::query()->exists())->toBeFalse()
        ->and($this->appointment->fresh()->state)->toBe(AppointmentState::Booked);
});

test('signing during the appointment marks it run, sells the estimate for that option and keeps what the customer signed', function () {
    $agreement = signFor($this->estimate, $this->frontOnly->id, $this->sam);

    $proposal = Proposal::query()->sole();
    $appointment = $this->appointment->fresh();

    expect($appointment->state)->toBe(AppointmentState::Run)
        ->and($appointment->rest_of_report_due)->toBeTrue()
        ->and($proposal->only(['estimate_id', 'estimate_option_id', 'sold_cents']))->toBe(['estimate_id' => $this->estimate->id, 'estimate_option_id' => $this->frontOnly->id, 'sold_cents' => 320000])
        ->and($proposal->result)->toBe(ProposalResult::Sold)
        ->and($proposal->appointments->modelKeys())->toBe([$this->appointment->id])
        ->and($proposal->project)->not->toBeNull()
        ->and($this->lead->fresh()->status)->toBe(LeadStatus::Sold)
        ->and($this->estimate->fresh()->isSettled())->toBeTrue();

    expect($agreement->fresh()->only(['proposal_id', 'appointment_id', 'agreement_wording_id', 'total_cents', 'deposit_cents', 'signer_name', 'signed_by_name']))->toBe([
        'proposal_id' => $proposal->id,
        'appointment_id' => $this->appointment->id,
        'agreement_wording_id' => $this->wording->id,
        'total_cents' => 320000,
        'deposit_cents' => 160000,
        'signer_name' => 'Pat Customer',
        'signed_by_name' => 'Sam Sales',
    ])
        ->and($agreement->fresh()->details)->toMatchArray([
            'customer' => $this->lead->displayName(),
            'property' => $this->lead->property->address,
            'option' => ['name' => 'Front only', 'description' => null],
            'total_cents' => 320000,
            'deposit_percent' => 50,
            'deposit_cents' => 160000,
        ])
        ->and($agreement->fresh()->signature)->toEqual(drawnSignature());

    $event = AuditEvent::query()->where('action', AuditAction::LeadAgreementSigned)->sole();

    expect($event->after())->toMatchArray(['option' => 'Front only', 'total' => '$3,200', 'deposit_due' => '$1,600', 'wording_version' => 1]);
});

test('the signed agreement shows what was signed, the wording and the signature, and keeps it after the wording changes', function () {
    $agreement = signFor($this->estimate, $this->frontOnly->id, $this->sam);
    AgreementWording::factory()->create(['title' => 'A NEWER AGREEMENT']);

    $this->actingAs($this->sam)->get(route('leads.agreement', [$this->lead, $agreement]))->assertOk()
        ->assertSee(route('leads.report', [$this->lead, $this->appointment]))
        ->assertSee('Return to staff · Finish visit report')
        ->assertSee('Signing did not charge you.')
        ->assertSeeInOrder(['CUSTOMER AGREEMENT', 'Signed by Pat Customer on Oct 8, 2026 at 3:30 PM EDT. Presented by Sam Sales.', 'Front only', '$3,200', 'Deposit due on acceptance: $1,600 (50% of the price before tax).', '1. SCOPE OF WORK', 'Accepted and signed'])
        ->assertSee('d="M60.0 100.0 L90.0 120.0', false)
        ->assertSee('version 1 of the wording')
        ->assertDontSee('A NEWER AGREEMENT')
        ->assertSee('data-test="print-agreement"', false);

    $job = $agreement->proposal->project;
    $document = route('leads.agreement', [$this->lead, $agreement]);
    $this->get(route('customers.journey', ['account' => $job->account_id, 'project' => $job->id]))
        ->assertOk()->assertSee('Job #'.$job->id)
        ->assertSeeHtml('data-test="journey-agreement"')->assertSee($document)
        ->assertSee('#discovery')->assertSee('#estimates')->assertSee('#contact-attempts');
    $this->get(route('leads.show', $this->lead))->assertOk()
        ->assertSeeHtml('data-test="lead-shortcuts"')->assertSee($document);

    // The Project's people may read it from the Project.
    $this->actingAs($this->sam)->get(route('projects.show', $agreement->proposal->project))->assertOk()
        ->assertSee(route('leads.agreement', [$this->lead, $agreement]), false)
        ->assertSee('Signed by Pat Customer');

    $elsewhere = User::factory()->withRoleAt(Role::SalesConsultant, Location::factory()->create())->create();
    $this->actingAs($elsewhere)->get(route('leads.agreement', [$this->lead, $agreement]))->assertForbidden();

    // An agreement is only found under its own lead.
    $this->actingAs($this->sam)->get(route('leads.agreement', [bookableLead($this->lakeview), $agreement]))->assertNotFound();
});

test('choosing a presented option keeps the sales visit filter through signing', function () {
    $context = ['appointment' => $this->appointment->id, 'from' => 'visits', 'who' => 'everyone'];
    $preview = route('leads.estimate.present', [$this->lead, $this->estimate, ...$context]);
    $sign = route('leads.estimate.sign', [$this->lead, $this->estimate, $this->frontOnly, ...$context]);

    $this->actingAs($this->manager)->get($preview)->assertOk()->assertSeeHtml('href="'.e($sign).'"');
    $this->get($sign)->assertOk()->assertSeeHtml('href="'.e($preview).'"');
});

test('the salesperson takes the option chosen from the presentation to the agreement, and the customer signs there', function () {
    $this->actingAs($this->sam)->get(route('leads.estimate.present', [$this->lead, $this->estimate]))->assertOk()
        ->assertSee('data-test="accept-'.$this->frontOnly->id.'"', false)
        ->assertSee(route('leads.estimate.sign', [$this->lead, $this->estimate, $this->frontOnly]), false);

    $page = Livewire::actingAs($this->sam)->test('pages::leads.estimate-sign', ['lead' => $this->lead, 'estimate' => $this->estimate, 'option' => $this->frontOnly])
        ->assertSeeInOrder(['Customer agreement', $this->lead->displayName(), 'Front only', '$3,200', 'Deposit due on acceptance: $1,600', '1. SCOPE OF WORK', 'Sign to accept'])
        ->assertSeeHtml('data-test="signature-pad"')
        // Agreeing is at the top of the terms too, and goes straight down to the signature (slice 40).
        ->assertSeeInOrder(['I have read and agree to the terms below', '1. SCOPE OF WORK', 'Sign to accept'])
        ->assertSeeHtml('data-test="agree-and-sign"')
        ->assertSeeHtml('id="sign-to-accept"')
        ->call('sign', drawnSignature())
        ->assertSee('The customer types their full name.')
        ->set('signerName', 'Pat Customer')
        ->set('agreed', true)
        ->call('sign', [])
        ->assertSee('The customer signs in the box.')
        ->call('sign', drawnSignature())
        ->assertHasNoErrors();

    $agreement = Agreement::query()->sole();
    $page->assertRedirect(route('leads.agreement', [$this->lead, $agreement]));
});

test('accepting is not offered to someone who may not sell, after the appointment\'s day, or without wording', function () {
    $present = fn (User $user) => $this->actingAs($user)->get(route('leads.estimate.present', [$this->lead, $this->estimate]))->assertOk();

    $present($this->manager)->assertSee('data-test="accept-', false);
    $present($this->agent)->assertDontSee('data-test="accept-', false);
    $this->actingAs($this->agent)->get(route('leads.estimate.sign', [$this->lead, $this->estimate, $this->frontOnly]))->assertForbidden();

    AgreementWording::query()->delete();
    $present($this->sam)->assertDontSee('data-test="accept-', false);
    AgreementWording::factory()->create();

    $this->travelTo('2026-10-09 15:00:00');
    $present($this->sam)->assertDontSee('data-test="accept-', false);
    Livewire::actingAs($this->sam)->test('pages::leads.estimate-sign', ['lead' => $this->lead, 'estimate' => $this->estimate, 'option' => $this->frontOnly])
        ->assertSeeHtml('data-test="sign-unavailable"')
        ->assertDontSeeHtml('data-test="signature-pad"');
});

test('signing is refused without a name, a tick, a signature, wording or an appointment going on, and nothing is saved', function (array $overrides, ?Closure $before, string $message) {
    if ($before !== null) {
        $before->call($this);
    }

    expect(fn () => signFor($this->estimate, $this->frontOnly->id, $this->sam, $overrides))->toThrow(ValidationException::class, $message);

    expect(Agreement::query()->count())->toBe(0)
        ->and(Proposal::query()->count())->toBe(0)
        ->and($this->appointment->fresh()->state)->toBe(AppointmentState::Booked);
})->with([
    'no name' => [['name' => '  '], null, 'types their full name'],
    'not ticked' => [['agreed' => false], null, 'ticks that they have read'],
    'no signature' => [['signature' => []], null, 'signs in the box'],
    'a tap' => [['signature' => [[[0.5, 0.5]]]], null, 'signs in the box'],
    'outside the box' => [['signature' => [array_fill(0, 12, [1.5, 0.5])]], null, 'signs in the box'],
    'not numbers' => [['signature' => [array_fill(0, 12, ['<b>', 0.5])]], null, 'signs in the box'],
    'no wording' => [[], fn () => AgreementWording::query()->delete(), 'no agreement wording yet'],
    'before the appointment' => [[], fn () => $this->travelTo('2026-10-08 18:00:00'), 'signs during the appointment'],
    'the day after' => [[], fn () => $this->travelTo('2026-10-09 15:00:00'), 'signs during the appointment'],
]);

test('only the appointment\'s salesperson or a manager may have the customer sign', function () {
    $other = User::factory()->withRoleAt(Role::SalesConsultant, $this->lakeview)->create();

    expect(fn () => signFor($this->estimate, $this->frontOnly->id, $this->agent))->toThrow(AuthorizationException::class)
        ->and(fn () => signFor($this->estimate, $this->frontOnly->id, $other))->toThrow(AuthorizationException::class);

    signFor($this->estimate, $this->wholeExterior->id, $this->manager);

    expect(Proposal::query()->sole()->sold_cents)->toBe(845000);
});

test('an estimate already sold cannot be signed for again', function () {
    signFor($this->estimate, $this->frontOnly->id, $this->sam);

    expect(fn () => signFor($this->estimate, $this->wholeExterior->id, $this->sam))->toThrow(ValidationException::class, 'already sold');

    expect(Agreement::query()->count())->toBe(1);
});

test('an estimate presented at an earlier visit is signed for at the return visit, presented again there', function () {
    runAppointment($this->lead->fresh(), $this->sam);
    $proposal = presentEstimate($this->estimate, $this->sam, [$this->appointment->id]);

    $returnVisit = bookAppointment($this->lead->fresh(), $this->sam, $this->sam, '2026-10-09', '15:00')->appointment;
    $this->travelTo('2026-10-09 19:30:00');

    signFor($this->estimate, $this->wholeExterior->id, $this->sam);

    expect($proposal->fresh()->result)->toBe(ProposalResult::Sold)
        ->and($proposal->appointments()->orderBy('starts_at')->pluck('appointments.id')->all())->toBe([$this->appointment->id, $returnVisit->id])
        ->and(Agreement::query()->sole()->appointment_id)->toBe($returnVisit->id);
});

test('after signing, the report asks only the rest: other estimates and notes', function () {
    $other = estimateFor($this->lead->fresh(), $this->sam, ['Fence' => '900']);
    $agreement = signFor($this->estimate, $this->frontOnly->id, $this->sam);
    $handoffUrl = route('customers.journey', ['account' => $this->lead->account_id, 'lead' => $this->lead, 'project' => $agreement->proposal->project, 'stage' => 'handoff']);
    $this->actingAs($this->sam)->get($handoffUrl)->assertOk()->assertSee('Sam Sales still needs to finish the visit report.')->assertSee('Open visit report');
    $otherRep = User::factory()->withRoleAt(Role::SalesConsultant, $this->lakeview)->create();
    $this->actingAs($otherRep)->get(route('leads.agreement', [$this->lead, $agreement]))->assertOk()
        ->assertSee($handoffUrl)->assertDontSee('data-test="return-to-visit-report"', false);
    $this->get($handoffUrl)->assertOk()->assertSee('Sam Sales still needs to finish the visit report.')->assertDontSee('Open visit report');

    $this->actingAs($this->sam)->get(route('leads.show', $this->lead))->assertOk()
        ->assertSee('data-test="rest-of-report"', false)
        ->assertSee(route('leads.report', [$this->lead, $this->appointment]), false);

    Livewire::actingAs($this->sam)->test('pages::leads.report', ['lead' => $this->lead->fresh(), 'appointment' => $this->appointment])
        ->assertSeeHtml('data-test="report-signed"')
        ->assertSee('Residential Exterior estimate: sold for Front only, $3,200.')
        ->assertSee('Deposit due on acceptance: $1,600')
        ->assertSee('Save report and continue')
        ->assertDontSeeHtml('data-test="report-outcome"')
        ->assertDontSeeHtml('data-test="report-presented"')
        ->assertSeeHtml('data-test="report-estimate-'.$other->id.'"')
        ->set("estimates.{$other->id}.presented", true)
        ->set("estimates.{$other->id}.result", 'pending')
        ->set("estimates.{$other->id}.objectionId", (string) Objection::factory()->create()->id)
        ->set('note', 'Signed for the front; thinking about the fence.')
        ->call('submit')
        ->assertHasNoErrors()
        ->assertRedirect(route('customers.journey', ['account' => $this->lead->account_id, 'lead' => $this->lead, 'project' => $agreement->proposal->project, 'stage' => 'handoff']));

    $appointment = $this->appointment->fresh();

    $this->actingAs($this->sam)->get(route('leads.agreement', [$this->lead, $agreement]))->assertOk()
        ->assertSee($handoffUrl)->assertDontSee('data-test="return-to-visit-report"', false);
    $this->get($handoffUrl)->assertOk()->assertSee('Visit report saved.')->assertDontSee('Open visit report');

    expect($appointment->rest_of_report_due)->toBeFalse()
        ->and($appointment->state_note)->toBe('Signed for the front; thinking about the fence.')
        ->and($other->fresh()->proposal->result)->toBe(ProposalResult::Pending)
        ->and($this->lead->fresh()->status)->toBe(LeadStatus::Sold);

    $this->actingAs($this->sam)->get(route('leads.show', $this->lead))->assertOk()->assertDontSee('data-test="rest-of-report"', false);
});

test('the rest of the report can be sent with nothing more ticked', function () {
    signFor($this->estimate, $this->frontOnly->id, $this->sam);

    Livewire::actingAs($this->sam)->test('pages::leads.report', ['lead' => $this->lead->fresh(), 'appointment' => $this->appointment])
        ->call('submit')
        ->assertHasNoErrors();

    expect($this->appointment->fresh()->rest_of_report_due)->toBeFalse();
});

test('the card links a signed sale to its agreement, and says when a sale was not signed in Backoffice', function () {
    $other = estimateFor($this->lead->fresh(), $this->sam, ['Fence' => '900']);
    $agreement = signFor($this->estimate, $this->frontOnly->id, $this->sam);
    $fence = presentEstimate($other, $this->sam, [$this->appointment->id]);
    app(RecordProposalResult::class)->handle($this->lead->fresh(), $fence, 'sold', ['optionId' => $other->options->first()->id], $this->sam);

    $card = Livewire::actingAs($this->sam)->test('pages::leads.proposals', ['lead' => $this->lead->fresh()])
        ->assertSeeHtml('data-test="signed-agreement-link"')
        ->assertSee('Signed agreement: Pat Customer, Oct 8, 2026')
        ->assertSeeHtml('data-test="not-signed"')
        ->assertSee('Not signed in Backoffice');

    $card->assertSeeHtml(route('leads.agreement', [$this->lead, $agreement]));

    $this->actingAs($this->sam)->get(route('projects.show', $fence->fresh()->project))->assertOk()->assertSee('Not signed in Backoffice');
    $this->actingAs($this->sam)->get(route('leads.estimate', [$this->lead, $this->estimate]))->assertOk()->assertSee('data-test="estimate-agreement-link"', false);
});

test('a manager correcting the sale keeps the agreement, marked void with the reason, and the customer can sign again', function () {
    $agreement = signFor($this->estimate, $this->frontOnly->id, $this->sam);
    $proposal = Proposal::query()->sole();

    app(CorrectProposalResult::class)->handle($this->lead->fresh(), $proposal, 'The customer chose the whole exterior.', $this->manager);

    $agreement = $agreement->fresh();

    expect($agreement->isVoid())->toBeTrue()
        ->and($agreement->only(['voided_by_name', 'void_reason']))->toBe(['voided_by_name' => 'Morgan Manager', 'void_reason' => 'The customer chose the whole exterior.'])
        ->and($proposal->fresh()->agreement)->toBeNull()
        ->and(AuditEvent::query()->where('action', AuditAction::LeadAgreementVoided)->sole()->reason)->toBe('The customer chose the whole exterior.');

    $this->actingAs($this->sam)->get(route('leads.agreement', [$this->lead, $agreement]))->assertOk()
        ->assertSee('data-test="agreement-void"', false)
        ->assertSee('The customer chose the whole exterior.');

    $again = signFor($this->estimate, $this->wholeExterior->id, $this->sam);

    expect($proposal->fresh()->agreement->is($again))->toBeTrue()
        ->and($proposal->fresh()->sold_cents)->toBe(845000)
        ->and(Agreement::query()->count())->toBe(2);
});

test('a signed agreement is never deleted', function () {
    $agreement = signFor($this->estimate, $this->frontOnly->id, $this->sam);

    expect(fn () => $agreement->delete())->toThrow(LogicException::class);
});

test('the welcome call agenda uses this job’s signed choice and the promises Sales handed to Production', function () {
    $otherEstimate = estimateFor($this->lead->fresh(), $this->sam, ['Garage ceiling' => '900']);
    app(SaveHomeownerPresentation::class)->handle($this->estimate, ['preparation' => 'Protect the entry tiles.', 'exclusions' => 'Skip the upper balcony.'], $this->sam);
    $this->frontOnly->forceFill(['description' => 'Refinish the front entrance.'])->save();
    $this->wholeExterior->forceFill(['description' => 'Paint the entire garden wall.'])->save();
    $job = signFor($this->estimate, $this->frontOnly->id, $this->sam)->proposal->project;
    $other = presentEstimate($otherEstimate, $this->sam, [$this->appointment->id]);
    app(RecordProposalResult::class)->handle($this->lead->fresh(), $other, 'sold', ['optionId' => $otherEstimate->options->first()->id], $this->sam);
    completeHandoff($other->project, $this->sam, ['promises' => 'Only the garage uses the back gate.']);
    completeHandoff($job, $this->sam, ['includedScope' => HandoffDraft::for($job)['includedScope'], 'promises' => 'Leave the front door usable overnight.']);
    app(RecordPayments::class)->changeDeposit($job, '0', 'Deposit waived for this test.', $this->manager);
    $pm = User::factory()->withRoleAt(Role::ProductionManager, $this->lakeview)->create();
    app(TakeProject::class)->handle($job, $pm);

    $page = $this->actingAs($pm)->get(route('customers.journey', ['account' => $job->account_id, 'project' => $job, 'stage' => 'production']))->assertOk();
    $document = HTMLDocument::createFromString($page->getContent(), LIBXML_NOERROR);
    $brief = $document->querySelector('#project-step-welcome [data-test="welcome-call-brief"]');
    expect($brief->textContent)->toContain('Signed agreement', 'Front only', 'Refinish the front entrance.', 'Protect the entry tiles.',
        'Skip the upper balcony.', 'Leave the front door usable overnight.')
        ->not->toContain('Paint the entire garden wall.', 'Only the garage uses the back gate.');
});

test('Production reviews the signed choice and Sales additions, then its confirmed instructions reach the awarded crew', function () {
    $this->frontOnly->forceFill(['description' => 'Finish the entry door. The frame stays as it is.'])->save();
    $this->wholeExterior->forceFill(['description' => 'Paint every side.'])->save();
    app(SaveHomeownerPresentation::class)->handle($this->estimate, ['preparation' => 'Mask the hardware.', 'exclusions' => 'Leave the sidelights alone.'], $this->sam);
    EstimateArea::factory()->for($this->frontOnly, 'option')->create(['name' => 'Porch']);
    $job = signFor($this->estimate, $this->frontOnly->id, $this->sam)->proposal->project;
    $draft = HandoffDraft::for($job);
    completeHandoff($job, $this->sam, [
        ...$draft,
        'conditionPrep' => $draft['conditionPrep']."\nKeep the door usable each evening.",
        'exclusions' => $draft['exclusions']."\nLeave the frame unpainted.",
        'customerPriorities' => 'Finish before the weekend.',
        'otherNotes' => 'Private sales follow-up.',
    ]);
    $this->frontOnly->forceFill(['name' => 'Later option name'])->save();
    app(RecordPayments::class)->changeDeposit($job, '0', 'Deposit waived.', $this->manager);
    $pm = User::factory()->withRoleAt(Role::ProductionManager, $this->lakeview)->create();
    app(TakeProject::class)->handle($job, $pm);
    $job->forceFill(['welcome_call_on' => now(), 'timeframe_earliest' => now(), 'timeframe_latest' => now()])->save();

    $review = Livewire::actingAs($pm)->test('pages::projects.work', ['project' => $job])->call('openAdd')
        ->assertSet('package.name', 'Front only')->assertSet('package.workingDays', '')
        ->assertSee('The estimate has no labor hours.')
        ->assertSeeInOrder(['What the homeowner accepted', 'Front only', 'Finish the entry door.', 'Porch', 'Mask the hardware.', 'Leave the sidelights alone.', 'What Sales added', 'Keep the door usable each evening.', 'Private sales follow-up.', 'What Production needs to confirm'])
        ->assertDontSee('Paint every side.')->assertDontSee('Later option name');
    $document = HTMLDocument::createFromString($review->html(), LIBXML_NOERROR);
    $sales = $document->querySelector('[data-test="work-package-sales"]')->textContent;
    expect($sales)->toContain('Sales notes may repeat a signed term in different words.', 'Exclusions recorded by Sales', 'Leave the frame unpainted.', 'Prep recorded by Sales')
        ->not->toContain('Additional exclusions', 'Mask the hardware.', 'Leave the sidelights alone.', 'Finish the entry door.');
    expect($review->get('package.scope'))->toContain('The frame stays as it is.', 'Leave the frame unpainted.');
    $instructions = str_replace("\nLeave the frame unpainted.", '', $review->get('package.scope'))."\nUse the small scaffold.";
    $review->set('package.scope', $instructions)->set('package.workingDays', '1')->call('savePackage')->assertHasNoErrors();
    $package = $job->workPackages()->sole();
    $crew = Subcontractor::factory()->standing(SubcontractorStanding::Active)->at($this->lakeview)->create();
    foreach (ComplianceRequirement::query()->whereNotNull('base_key')->get() as $requirement) {
        app(RecordCompliance::class)->handle($crew, $requirement->id, '2026-10-01', $requirement->expires ? '2027-09-30' : null, false, null, $pm);
    }
    $packages = app(ChangeWorkPackages::class);
    $packages->setPayout($job, $package->id, '500', null, $pm);
    $window = $packages->proposeWindow($job, $package->id, '2026-10-12', '2026-10-12', $pm);
    app(AwardWorkPackage::class)->award($job, $package->id, $crew->id, $window->id, $crew->contact_name, 'phone', '2026-10-08', $pm);
    completeHandoff($job, $this->sam, ['exclusions' => 'Later change from Sales about the entry door.']);

    $order = $this->actingAs($pm)->get(route('projects.work-order', [$job, $package]))->assertOk();
    $article = HTMLDocument::createFromString($order->getContent(), LIBXML_NOERROR)->querySelector('[data-test="work-order"]');
    expect($article->textContent)->toContain('Front only', 'Finish the entry door.', 'Porch', 'Mask the hardware.', 'Keep the door usable each evening.', 'Use the small scaffold.')
        ->not->toContain('Private sales follow-up.', 'Paint every side.', 'Later option name', 'Later change from Sales about the entry door.', 'Leave the frame unpainted.')
        ->and($article->querySelector('[data-test="work-order-scope"] p')->textContent)->toBe($instructions)
        ->and(substr_count($article->textContent, 'Leave the sidelights alone.'))->toBe(1);
});

test('Production reads the signed prep once and keeps extra crew instructions in the handoff review', function (bool $released, ?string $separator, string $salesPrep) {
    $signedPrep = $separator === "\n" ? 'Cover all porch tiles' : 'Protect the porch tiles with drop cloths.';
    $signedExclusion = 'The side gate is outside the signed scope.';
    $signedWork = 'Refinish the street-facing entrance.';
    $salesNote = 'The homeowner will unlock the side entrance at eight.';
    app(SaveHomeownerPresentation::class)->handle($this->estimate, ['preparation' => $signedPrep, 'exclusions' => $signedExclusion], $this->sam);
    $this->frontOnly->forceFill(['description' => $signedWork])->save();
    $job = signFor($this->estimate, $this->frontOnly->id, $this->sam)->proposal->project;
    completeHandoff($job, $this->sam, [
        ...HandoffDraft::for($job),
        'conditionPrep' => $separator === null ? $salesPrep : $signedPrep.$separator.$salesPrep,
        'customerPriorities' => 'Leave a clear path through the entrance.',
        'otherNotes' => $salesNote,
    ]);
    if ($released) {
        app(RecordPayments::class)->changeDeposit($job, '0', 'No deposit required on this job.', $this->manager);
    }
    $production = User::factory()->withRoleAt(Role::ProductionManager, $this->lakeview)->create();

    $url = $released
        ? route('customers.journey', ['account' => $job->account_id, 'project' => $job, 'stage' => 'handoff'])
        : route('projects.handoff-review', $job);
    $review = $this->actingAs($production)->get($url);

    $review->assertDontSeeText('Whole exterior')->assertSeeTextInOrder([
        'Signed option', 'Front only', '$3,200', 'View signed scope', 'Crew prep', 'From the signed agreement', $signedPrep,
        ...($salesPrep === '' ? [] : ['From Sales', $salesPrep]),
        'Sales handoff notes', $salesNote,
    ]);
    $text = strip_tags($review->getContent());
    expect(substr_count($text, $signedPrep))->toBe(1)
        ->and(substr_count($text, $signedExclusion))->toBe(1)
        ->and(substr_count($text, $signedWork))->toBe(1);
})->with([
    'the held review with the same prep carried over' => [false, '', ''],
    'the customer timeline with rewritten crew prep' => [true, null, 'Use low-tack tape over the porch tiles.'],
    'a new sentence after the signed prep' => [false, ' ', 'Bring an extra drop cloth for the stairs.'],
    'a new line after the signed prep' => [true, "\n", 'Leave a walkway to the side door.'],
]);

test('the signature and emailed copy keep the promised work and omit the presentation reference and excluded closets', function () {
    $scope = ['recap' => 'Compare the entrance refresh and whole exterior.', 'preparation' => 'Mask the hardware.', 'exclusions' => 'The sidelights remain untouched.'];
    app(SaveHomeownerPresentation::class)->handle($this->estimate, [
        ...$scope,
        'reference_kind' => 'project',
        'reference_url' => 'https://example.com/public/example',
        'approved' => true,
    ], $this->sam);
    EstimateArea::factory()->for($this->frontOnly, 'option')->create(['name' => 'Hall closet', 'is_closet' => true]);
    EstimateArea::factory()->for($this->frontOnly, 'option')->create(['name' => 'Front porch']);
    $included = EstimateLineItem::factory()->for($this->frontOnly, 'option')->create(['name' => 'Front entry finish', 'description' => 'Two finish coats on the door.']);
    EstimateLineItem::factory()->for($this->frontOnly, 'option')->create(['name' => 'Closet finish', 'is_closet' => true]);
    $this->frontOnly->forceFill(['closets_out' => true, 'description' => 'Refresh the street-facing entrance.'])->save();
    app(EstimatePricing::class)->refreshTotals($this->estimate);

    $agreement = signFor($this->estimate, $this->frontOnly->id, $this->sam)->fresh();
    expect($agreement->details['scope'])->toMatchArray($scope);
    $included->forceFill(['name' => 'Renamed catalog work'])->save();
    $project = $agreement->proposal->project;
    $handoff = HandoffDraft::for($project);
    expect($handoff['conditionPrep'])->toBe($scope['preparation'])->and($handoff['exclusions'])->toBe($scope['exclusions'])
        ->and($handoff['includedScope'])->toContain('Front only', 'Refresh the street-facing entrance.', 'Front porch', 'Front entry finish', 'Two finish coats on the door.')
        ->not->toContain($scope['recap'], 'Hall closet', 'Closet finish', 'Renamed catalog work')
        ->and(WorkFromEstimate::for($project)->scope)->toContain($scope['exclusions'])->not->toContain('Closet finish');
    $this->blade('<x-project.signed-scope :project="$project" />', ['project' => $project])
        ->assertSeeInOrder(['Signed option', 'Front only', 'Front porch', 'Front entry finish', 'Two finish coats on the door.', 'Project overview shared by all options', $scope['recap'], $scope['preparation'], $scope['exclusions']])
        ->assertDontSee('Hall closet')->assertDontSee('Closet finish')->assertDontSee('Renamed catalog work');
    $this->actingAs($this->sam)->get(route('leads.agreement', [$this->lead, $agreement]))
        ->assertSee('Mask the hardware.')->assertDontSee('Hall closet')->assertDontSee('Closet finish')->assertDontSee('https://example.com/public/example');
    (new SignedAgreementCopy($agreement, $this->sam))->assertSeeInHtml('The sidelights remain untouched.')->assertSeeInText('The sidelights remain untouched.');
});

test('if the common scope changes during signing the homeowner can review it before accepting', function () {
    $this->actingAs($this->sam);
    $page = Livewire::test('pages::leads.estimate-sign', ['lead' => $this->lead, 'estimate' => $this->estimate, 'option' => $this->frontOnly]);
    app(SaveHomeownerPresentation::class)->handle($this->estimate, ['exclusions' => 'Garage doors are excluded.'], $this->manager);
    $page->set('signerName', 'Pat Customer')->set('agreed', true)->call('sign', drawnSignature())
        ->assertHasErrors(['signature'])->assertSee('Reload this agreement');
    expect(Agreement::query()->count())->toBe(0);
    Livewire::test('pages::leads.estimate-sign', ['lead' => $this->lead->fresh(), 'estimate' => $this->estimate->fresh(), 'option' => $this->frontOnly->fresh()])
        ->assertSee('Garage doors are excluded.')->set('signerName', 'Pat Customer')->set('agreed', true)
        ->call('sign', drawnSignature())->assertHasNoErrors();
    expect(Agreement::query()->sole()->details['scope'])->toBe(['exclusions' => 'Garage doors are excluded.']);
});

test('the audit log reads "Agreement signed"', function () {
    signFor($this->estimate, $this->frontOnly->id, $this->sam);
    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create();

    $this->actingAs($owner)->get(route('settings.audit_log', ['area' => 'leads']))->assertOk()
        ->assertSee('Lead · Agreement signed');
});
