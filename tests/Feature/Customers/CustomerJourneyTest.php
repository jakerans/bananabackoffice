<?php

use App\Actions\Agreements\SignAgreement;
use App\Actions\Projects\ManageWarrantyCases;
use App\Actions\Projects\RecordPayments;
use App\Enums\LeadStatus;
use App\Enums\ProjectProductionState;
use App\Enums\Role;
use App\Models\Account;
use App\Models\AgreementWording;
use App\Models\Contact;
use App\Models\Lead;
use App\Models\Location;
use App\Models\Note;
use App\Models\Project;
use App\Models\ProjectJobCostingStep;
use App\Models\Property;
use App\Models\Proposal;
use App\Models\User;
use Dom\HTMLDocument;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

function journeyLead(Account $account, Location $location, array $attributes = []): Lead
{
    return Lead::factory()->at($location)->from($account, property: Property::factory()->of($account)->create())->create($attributes);
}

function journeyJob(Lead $lead, array $attributes = []): Project
{
    return Project::factory()->forProposal(Proposal::factory()->forLead($lead)->create())->create($attributes);
}

test('payments open under one stage bar for the exact job and keep the receivables filters', function () {
    $this->travelTo('2026-12-02 14:00:00');
    $location = Location::factory()->create();
    $finance = User::factory()->withRoleAt(Role::Finance, $location)->create();
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $first = soldProject($location, $rep);
    $second = soldProject($location, $rep, ['account_id' => $first->account_id, 'awaiting_deposit' => true]);
    $record = app(RecordPayments::class);
    $record->recordInvoice($first, 'deposit', 'D-OTHER', '2,500', '2026-12-02', $finance);
    $invoice = $record->recordInvoice($second, 'deposit', 'D-SELECTED', '2,500', '2026-12-02', $finance);
    $selection = ['account' => $second->account_id, 'project' => $second, 'panel' => 'payments'];
    $queue = ['queue' => 'receivables', 'queue_location' => $location->id];
    $url = route('customers.journey', [...$selection, ...$queue]).'#invoice-'.$invoice->id;
    $this->actingAs($finance)->get(route('finance.receivables', ['location' => $location->id]))->assertOk()->assertSee($url);

    $this->get(route('customers.journey', [...$selection, ...$queue, 'queue_not_duePage' => 2]))->assertOk()
        ->assertSee(route('finance.receivables', ['location' => $location->id, 'not_duePage' => 2]))
        ->assertSeeInOrder(['Job #'.$second->id, 'Job stages', 'id="invoice-'.$invoice->id.'"', 'D-SELECTED'], false)
        ->assertDontSee('D-OTHER')->assertDontSee('Where this job is')->assertDontSee('Ready to schedule?');
    $this->get(route('customers.journey', ['account' => $first->account_id, 'panel' => 'payments']))->assertNotFound();
    $this->actingAs($rep)->get($url)->assertOk()->assertDontSeeHtml('data-test="record-payment"');
    $pm = User::factory()->withRoleAt(Role::ProductionManager, $location)->create();
    $this->actingAs($pm)->get($url)->assertNotFound();
});

test('job tools keep the selected customer, stage and authorized list while mounting only the requested panel', function () {
    $location = Location::factory()->create();
    $finance = User::factory()->withRoleAt(Role::Finance, $location)->create();
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $job = soldProject($location, $rep);
    $context = ['account' => $job->account_id, 'project' => $job];
    $queue = ['queue' => 'job-costing', 'queue_location' => $location->id];
    $this->actingAs($finance);
    foreach (['costing' => 'job-costing', 'adjustments' => 'adjustments', 'changes' => 'change-orders', 'ambassador' => 'ambassador', 'warranty' => 'warranty'] as $panel => $component) {
        $page = $this->get(route('customers.journey', [...$context, 'panel' => $panel, 'stage' => 'handoff', ...$queue]))
            ->assertOk()->assertSeeLivewire('pages::projects.'.$component)->assertDontSeeLivewire('pages::projects.show')
            ->assertSee(route('finance.job-costing', ['location' => $location->id]))
            ->assertSee(route('customers.journey', [...$context, 'panel' => 'payments', 'stage' => 'handoff', ...$queue]).'#project-step-payments')
            ->assertSee('Return to Sales handoff')->assertDontSee('Where this job is');
        $document = HTMLDocument::createFromString($page->getContent(), LIBXML_NOERROR);
        expect($document->querySelectorAll('nav[aria-label="Job stages"]'))->toHaveCount(1)
            ->and($document->querySelector('[data-test="selected-work-number"]')->textContent)->toContain('Job #'.$job->id);
    }

    $this->get(route('customers.journey', [...$context, 'panel' => 'unknown']))->assertNotFound();
    $this->actingAs($rep)->get(route('customers.journey', [...$context, 'panel' => 'costing']))->assertForbidden();
    $this->get(route('customers.journey', [...$context, 'panel' => 'details', ...$queue]))
        ->assertOk()->assertDontSee('panel=costing')->assertDontSee(route('finance.job-costing', ['location' => $location->id]));
});

test('a job tool rechecks its locked account on a later request', function () {
    $location = Location::factory()->create();
    $finance = User::factory()->withRoleAt(Role::Finance, $location)->create();
    $job = soldProject($location, User::factory()->withRoleAt(Role::SalesConsultant, $location)->create());
    $panel = Livewire::actingAs($finance)->test('pages::projects.job-costing', ['project' => $job, 'journeyAccountId' => $job->account_id]);
    $job->forceFill(['account_id' => Account::factory()->create()->id])->save();
    $panel->call('$refresh')->assertForbidden();
});

test('an open payment form cannot save an invoice after the job moves to another account', function () {
    $location = Location::factory()->create();
    $finance = User::factory()->withRoleAt(Role::Finance, $location)->create();
    $job = soldProject($location, User::factory()->withRoleAt(Role::SalesConsultant, $location)->create());
    $card = Livewire::actingAs($finance)->test('pages::projects.payments', ['project' => $job, 'journeyAccountId' => $job->account_id])
        ->call('openInvoice', 'deposit')->set('invoiceNumber', 'D-STALE')->set('invoiceAmount', '2500');

    $job->forceFill(['account_id' => Account::factory()->create()->id])->save();
    $card->call('saveInvoice')->assertForbidden();
    expect($job->invoices()->exists())->toBeFalse();
});

test('the estimate visit keeps its appointment and only shows visible staff notes for this inquiry', function () {
    $branch = Location::factory()->create();
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $branch)->create();
    $lead = bookableLead($branch);
    $visit = bookAppointment($lead, $rep, User::factory()->withRoleAt(Role::LocationManager, $branch)->create())->appointment;
    Note::factory()->about($lead)->removed()->create(['body' => 'Removed note']);
    Note::factory()->about(journeyLead($lead->account, $branch))->create(['body' => 'Other inquiry']);

    $page = Livewire::actingAs($rep)->withQueryParams(['lead' => $lead->id, 'stage' => 'appointment'])
        ->test('pages::customers.journey', ['account' => $lead->account])
        ->assertSee('Project brief')->assertSee('Visit checklist')
        ->assertSee(route('customers.journey', ['account' => $lead->account_id, 'lead' => $lead->id, 'appointment' => $visit->id, 'stage' => 'estimate']).'#estimates')
        ->assertDontSee('Removed note')->assertDontSee('Other inquiry')
        ->call('addVisitNote', $visit->id)->assertHasErrors(['noteBody' => 'required'])
        ->set('noteBody', 'Protect the entry tile')->call('addVisitNote', $visit->id)->assertHasNoErrors()
        ->assertSet('noteBody', '')->assertSee('Protect the entry tile');

    $page->set('noteBody', 'Stale visit')->call('addVisitNote', $visit->id + 1)->assertNotFound();
    expect($lead->notes()->visible()->sole())->body->toBe('Protect the entry tile')->author_id->toBe($rep->id);
});

test('the estimate visit checks note permission again when saving', function () {
    $branch = Location::factory()->create();
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $branch)->create();
    $lead = bookableLead($branch);
    $visit = bookAppointment($lead, $rep, User::factory()->withRoleAt(Role::LocationManager, $branch)->create())->appointment;
    $page = Livewire::actingAs($rep)->withQueryParams(['lead' => $lead->id, 'appointment' => $visit->id, 'stage' => 'appointment'])
        ->test('pages::customers.journey', ['account' => $lead->account])->set('noteBody', 'Permission changed');

    Gate::before(fn (User $user, string $ability, array $arguments): ?bool => $ability === 'create' && ($arguments[0] ?? null) === Note::class ? false : null);

    $page->call('addVisitNote', $visit->id)->assertForbidden();
    expect($lead->notes()->exists())->toBeFalse();
});

test('the handoff preview names the booked salesperson and explains each role before a job exists', function () {
    $branch = Location::factory()->create(['name' => 'Northside']);
    $manager = User::factory()->withRoleAt(Role::LocationManager, $branch)->create();
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $branch)->create(['name' => 'Sam Sales']);
    $lead = bookableLead($branch);
    bookAppointment($lead, $rep, $manager);
    $this->actingAs($rep)->get(route('customers.journey', ['account' => $lead->account_id, 'lead' => $lead, 'stage' => 'handoff']))
        ->assertOk()->assertSeeInOrder(['If the homeowner buys', 'Visit report and sales handoff', 'Sam Sales', 'Finance checks any required deposit while Sales prepares the handoff.', 'Production at Northside', 'Welcome call'])
        ->assertDontSee('Open Production assignment')->assertDontSee('View payments');
});

test('handoff ownership distinguishes the deposit hold, an unclaimed released job, and the actual manager who welcomes the homeowner', function () {
    $branch = Location::factory()->create(['name' => 'Northside']);
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $branch)->create(['name' => 'Sam Sales']);
    $pm = User::factory()->withRoleAt(Role::ProductionManager, $branch)->create(['name' => 'Pat Production']);
    $other = User::factory()->withRoleAt(Role::ProductionManager, $branch)->create(['name' => 'Unassigned Manager']);
    $finance = User::factory()->withRoleAt(Role::Finance, $branch)->create();
    $job = soldProject($branch, $rep, ['awaiting_deposit' => true]);
    $url = route('customers.journey', ['account' => $job->account_id, 'project' => $job, 'stage' => 'handoff']);
    $this->actingAs($rep)->get($url)->assertOk()->assertSee('Waiting for the required deposit to be collected or waived.')->assertSee('Sales can complete the handoff in the meantime.')
        ->assertDontSee('View payments')->assertDontSee($pm->name)->assertDontSee($other->name);
    $this->actingAs($finance)->get($url)->assertOk()->assertSee('View payments')->assertDontSee('Open visit report')
        ->assertSee(route('customers.journey', ['account' => $job->account_id, 'project' => $job, 'panel' => 'payments', 'stage' => 'handoff']).'#project-step-payments')
        ->assertDontSee(route('projects.show', $job).'#project-step-payments');
    $record = app(RecordPayments::class);
    $invoice = $record->recordInvoice($job, 'deposit', 'D100', '2,500', '2026-11-02', $finance);
    $record->recordPayment($job, $invoice->id, '2,500', 'check', '2026-11-02', 'check100', UploadedFile::fake()->image('Receipt.jpg'), $finance);
    $this->actingAs($rep)->get($url)->assertOk()->assertSee('Payment recorded. Finance must verify it against the bank before it counts toward the deposit.')->assertDontSee('check100');
    completeHandoff($job, $rep);
    $this->actingAs($rep)->get($url)->assertOk()->assertSee('Handoff completed by Sam Sales.')->assertDontSee('Sales can complete the handoff in the meantime.');
    $job->forceFill(['awaiting_deposit' => false])->save();
    $this->actingAs($rep)->get($url)->assertOk()->assertSee('Handoff completed by Sam Sales.')->assertSee('No deposit hold on this job.')->assertSee('Unassigned.')->assertDontSee('Open Production assignment');
    $this->actingAs($pm)->get($url)->assertOk()->assertSeeTextInOrder(['Next step', 'Owner', 'Production at Northside', 'Review handoff', 'Take this job']);
    $job->forceFill(['production_manager_id' => $pm->id, 'production_manager_name' => $pm->name, 'production_state' => ProjectProductionState::PreProduction, 'welcome_call_on' => '2026-11-02'])->save();
    $this->actingAs($rep)->get($url)->assertOk()->assertSee('Pat Production is the Production Manager for this job.')->assertSee('Recorded for Nov 2, 2026.')->assertDontSee($other->name);
});

test('the only inquiry opens on its current stage and the appointment and estimate cards are reachable from the same contact', function () {
    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create();
    $location = Location::factory()->create();
    $contact = Contact::factory()->named('Jordan', 'Brooks')->create(['email' => 'jordan@example.test']);
    $account = Account::factory()->commercial('Brooks Property')->withPrimaryContact($contact)->create();
    $lead = journeyLead($account, $location, ['status' => LeadStatus::Qualified]);
    $url = fn (array $query) => route('customers.journey', ['account' => $account, ...$query]);

    $this->actingAs($owner)->get($url([]))->assertOk()->assertSee('Brooks Property')->assertSee('Jordan Brooks')
        ->assertSee('mailto:jordan@example.test', false)->assertSee('data-test="book-appointment"', false)
        ->assertSeeInOrder(['Current stage', 'Estimate', 'Sales handoff', 'Production', 'Completion']);
    $this->get($url(['lead' => $lead->id, 'stage' => 'estimate']))->assertOk()
        ->assertSee('data-test="estimates"', false)->assertSee('aria-current="page"', false);
    $this->get($url(['stage' => 'completion']))->assertOk()->assertSee('This stage begins when a sale creates a job.');
});

test('multiple inquiries and jobs stay separate and selections are bound to the customer and each other', function () {
    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create();
    $location = Location::factory()->create();
    $account = Account::factory()->commercial('Repeat customer')->create();
    $old = journeyLead($account, $location, ['status' => LeadStatus::Lost, 'inquiry_message' => 'Old interior scope']);
    $new = journeyLead($account, $location, ['status' => LeadStatus::Sold]);
    $otherAccount = Account::factory()->create();
    $unrelated = journeyLead($otherAccount, $location);
    $job = journeyJob($new, ['title' => 'Exterior renewal']);
    $second = journeyJob($new, ['title' => 'Separate deck']);
    $cancelled = journeyJob($new, ['title' => 'Old option', 'cancelled_at' => now()]);
    $url = fn (array $query) => route('customers.journey', ['account' => $account, ...$query]);

    $this->actingAs($owner)->get($url([]))->assertOk()->assertSee('Choose an inquiry or job')
        ->assertSee('Lost')->assertSee('Exterior renewal')->assertSee('Separate deck')->assertSee('Cancelled sale')
        ->assertDontSee('Old interior scope')->assertDontSeeHtml('data-test="selected-customer-work"');
    $this->get($url(['lead' => $new->id, 'stage' => 'handoff']))->assertOk()->assertSee('Choose the job for this stage')
        ->assertSee(route('customers.journey', ['account' => $account, 'project' => $second->id, 'stage' => 'handoff']));
    $this->get($url(['project' => $job->id, 'stage' => 'handoff']))->assertOk()->assertSee('data-test="project-handoff-form"', false);
    $this->get($url(['project' => $cancelled->id]))->assertOk()->assertSee('View cancelled job')->assertDontSee('Complete handoff');
    $this->get($url(['lead' => $old->id, 'project' => $job->id]))->assertNotFound();
    $this->get($url(['lead' => $unrelated->id]))->assertNotFound();
    $this->get($url(['lead' => 'invalid']))->assertNotFound();
    $this->get($url(['stage' => 'unknown']))->assertNotFound();
});

test('one active job opens directly among previous jobs and inquiries and explicit history stays selected', function () {
    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create();
    $location = Location::factory()->create(['name' => 'Northside']);
    $account = Account::factory()->create();
    $active = journeyJob(journeyLead($account, $location), ['title' => 'Porch repaint']);
    $finished = journeyJob(journeyLead($account, $location), ['title' => 'Garage repaint', 'production_state' => ProjectProductionState::SignedOff]);
    $figures = ['payouts_cents' => 0, 'costs_cents' => 0, 'revenue_cents' => 0, 'margin_cents' => 0];
    $finished->jobCostingSteps()->forceCreate(['kind' => ProjectJobCostingStep::KIND_CLOSED, ...$figures]);
    journeyLead($account, $location, ['status' => LeadStatus::Disqualified]);
    $lost = journeyLead($account, $location, ['status' => LeadStatus::Lost]);
    $url = fn (array $context = []): string => route('customers.journey', ['account' => $account, ...$context]);

    $page = $this->actingAs($owner)->get($url())->assertOk()
        ->assertSeeTextInOrder(['Active work', 'Porch repaint', 'Selected', 'Previous work'])
        ->assertSee($active->property->summary())->assertSee('Northside')->assertSeeHtml('data-test="journey-next-step"')
        ->assertSee($url(['project' => $finished]))->assertSee($url(['lead' => $lost]));
    expect((string) str($page->getContent())->after('data-test="work-project-'.$active->id.'"')->before('>'))->toContain('aria-current="true"');

    $history = $this->get($url(['project' => $finished]))->assertOk()
        ->assertSeeTextInOrder(['Garage repaint', 'Selected', 'Financially closed', 'No next step'])
        ->assertDontSeeHtml('data-test="journey-next-step"');
    expect((string) str($history->getContent())->before('Previous work')->afterLast('<details')->before('>'))->toContain('open');
    $this->get($url(['lead' => $lost, 'stage' => 'lead']))->assertSee('No next step')->assertSee('Lead details');

    $finished->jobCostingSteps()->forceCreate(['kind' => ProjectJobCostingStep::KIND_REOPENED, ...$figures]);
    $this->get($url())->assertOk()->assertSee('Choose an inquiry or job')->assertDontSeeHtml('data-test="selected-customer-work"');
    $finished->jobCostingSteps()->forceCreate(['kind' => ProjectJobCostingStep::KIND_CLOSED, ...$figures]);
    app(ManageWarrantyCases::class)->open($finished, 'Inspect the blistering paint.', 'Customer called.', $owner);
    $this->get($url())->assertOk()->assertSee('Choose an inquiry or job')->assertDontSeeHtml('data-test="selected-customer-work"');
});

test('a reopened inquiry opens alongside its cancelled sale and a sole historical inquiry keeps its outcome', function () {
    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create();
    $location = Location::factory()->create();
    $account = Account::factory()->create();
    $lead = journeyLead($account, $location, ['status' => LeadStatus::Disqualified]);
    $url = route('customers.journey', $account);

    $this->actingAs($owner)->get($url)->assertOk()->assertSee('Disqualified')->assertSee('No next step')
        ->assertDontSeeHtml('data-test="customer-work-switcher"');
    $lead->forceFill(['status' => LeadStatus::Working])->save();
    $cancelled = journeyJob($lead, ['title' => 'Retracted sale', 'cancelled_at' => now()]);
    $page = $this->get($url)->assertOk()->assertSeeHtml('data-test="journey-next-step"')
        ->assertSee('Finish qualification')->assertSee('Cancelled sale')
        ->assertSee(route('customers.journey', ['account' => $account, 'project' => $cancelled]));
    expect((string) str($page->getContent())->after('data-test="work-lead-'.$lead->id.'"')->before('>'))->toContain('aria-current="true"');
});

test('opening an earlier visit never substitutes the job signed during a different visit on that inquiry', function () {
    $location = Location::factory()->create();
    $manager = User::factory()->withRoleAt(Role::LocationManager, $location)->create();
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $lead = bookableLead($location);
    $first = bookAppointment($lead, $rep, $manager)->appointment;
    $this->travelTo($first->starts_at->copy()->addMinutes(15));
    $estimate = estimateFor($lead->fresh(), $rep);
    runAppointment($lead->fresh(), $rep);
    presentEstimate($estimate, $rep, [$first->id]);
    $return = bookAppointment($lead->fresh(), $rep, $rep)->appointment;
    $url = fn (array $context): string => route('customers.journey', ['account' => $lead->account_id, ...$context]);
    $visitUrl = $url(['lead' => $lead->id, 'appointment' => $return->id, 'stage' => 'appointment']);
    $presentation = route('leads.estimate.present', ['lead' => $lead, 'estimate' => $estimate, 'appointment' => $return->id]);
    $this->travelTo($return->starts_at->copy()->addMinutes(15));
    $this->actingAs($rep)->get($visitUrl)->assertOk()->assertSeeTextInOrder(['Next step', 'Owner', $rep->name, 'Present the estimate'])->assertSee($presentation);
    $this->travelTo($return->ends_at->copy()->addMinutes(5));
    $this->get($visitUrl)->assertOk()->assertSeeTextInOrder(['Next step', 'Owner', $rep->name, 'Resume visit'])->assertSee($presentation);
    AgreementWording::factory()->create();
    $signature = [array_map(fn (int $point): array => [$point / 10, 0.5], range(0, 9))];
    $sale = app(SignAgreement::class)->handle($lead->fresh(), $estimate, $estimate->options->sole(), 'Pat Customer', true, $signature, $rep, appointmentId: $return->id);
    $job = $sale->proposal->project;

    $this->actingAs($rep)->get($url(['appointment' => $first->id, 'stage' => 'handoff']))->assertOk()
        ->assertSee('No job is linked to this visit.')->assertSee('No next step')
        ->assertDontSeeHtml('data-test="journey-next-step"')->assertDontSeeHtml('data-test="project-handoff-form"')
        ->assertDontSeeHtml('data-test="handoff-prompt"');
    $signingVisit = $this->get($url(['lead' => $lead->id, 'appointment' => $return->id, 'stage' => 'handoff']))->assertOk()
        ->assertSee($job->title)->assertSeeHtml('data-test="project-handoff-form"')->assertSee(route('leads.report', [$lead, $return]));
    $reminder = HTMLDocument::createFromString($signingVisit->getContent(), LIBXML_NOERROR)->querySelector('[data-test="handoff-prompt"]');
    expect($reminder?->querySelector('a')?->getAttribute('href'))->toBe(route('leads.report', [$lead, $return]));
    $this->get($url(['project' => $job->id, 'appointment' => $first->id]))->assertNotFound();

    completeHandoff($job, $manager);
    $return->forceFill(['salesperson_name' => ''])->save();
    $this->get($visitUrl)->assertOk()->assertSeeTextInOrder(['Next step', 'Owner', $rep->name, 'Finish the visit report'])
        ->assertSee(route('leads.report', [$lead, $return]));
    $this->get($url(['project' => $job->id]))->assertOk()->assertSeeTextInOrder(['Next step', 'Waiting for the deposit', 'Owner', 'Finance']);
});

test('project-only staff can follow released work without exposing other locations, held jobs, customer details, or sales notes', function () {
    $here = Location::factory()->create();
    $elsewhere = Location::factory()->create();
    $pm = User::factory()->withRoleAt(Role::ProductionManager, $here)->create();
    $account = Account::factory()->commercial('Shared customer')->create();
    $lead = journeyLead($account, $here, ['inquiry_message' => 'Private sales inquiry']);
    $visible = journeyJob($lead, ['title' => 'Released job', 'production_manager_id' => $pm->id, 'production_state' => ProjectProductionState::WorkComplete]);
    $held = journeyJob($lead, ['title' => 'Held job', 'awaiting_deposit' => true]);
    journeyJob(journeyLead($account, $elsewhere), ['title' => 'Other branch job']);
    $url = fn (array $query) => route('customers.journey', ['account' => $account, ...$query]);

    $this->actingAs($pm)->get($url([]))->assertOk()->assertSee('Released job')->assertSee('data-test="record-inspection"', false)
        ->assertDontSee('Private sales inquiry')->assertDontSee('Other branch job')->assertDontSee('Held job')
        ->assertDontSee('Customer details')->assertDontSee('Activity &amp; notes', false);
    $this->get($url(['project' => $visible->id, 'stage' => 'lead']))->assertOk()->assertDontSee('Private sales inquiry');
    $this->get($url(['lead' => $lead->id]))->assertNotFound();
    $this->get($url(['project' => $held->id]))->assertNotFound();
    $elsewhereManager = User::factory()->withRoleAt(Role::ProductionManager, Location::factory()->create())->create();
    $this->actingAs($elsewhereManager)->get($url([]))->assertForbidden();
});

test('a customer with no records has a scoped empty state and a guest cannot open the journey', function () {
    $account = Account::factory()->create();
    $url = route('customers.journey', $account);
    $this->get($url)->assertRedirect(route('login'));
    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create();
    $this->actingAs($owner)->get($url)->assertOk()->assertSee('No inquiries or jobs are available for this customer yet.');
});

test('a started estimate reopens on the estimate stage while its appointment is still booked', function () {
    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create();
    $location = Location::factory()->create();
    $salesperson = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $lead = bookableLead($location);
    bookAppointment($lead, $salesperson, $owner);
    $estimate = estimateFor($lead->fresh(), $salesperson);

    expect($lead->fresh()->status)->toBe(LeadStatus::AppointmentBooked);
    $this->actingAs($salesperson)->get(route('customers.journey', ['account' => $lead->account_id, 'lead' => $lead->id]))
        ->assertOk()->assertSee('data-test="estimates"', false)->assertSee(route('leads.estimate', [$lead, $estimate]))
        ->assertDontSee('data-test="appointment-card"', false);
});

test('production opens the existing job controls inside the selected journey once the deposit and handoff allow it', function () {
    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create();
    $location = Location::factory()->create();
    $pm = User::factory()->withRoleAt(Role::ProductionManager, $location)->create();
    $account = Account::factory()->commercial('Birch Retail')->create();
    $lead = journeyLead($account, $location);
    $job = journeyJob($lead, ['awaiting_deposit' => true, 'production_manager_id' => $pm->id]);
    $url = route('customers.journey', ['account' => $account, 'project' => $job->id, 'stage' => 'production']);

    $this->actingAs($owner)->get($url)->assertOk()->assertSee('Check the outstanding deposit')
        ->assertSee('Review the outstanding sales handoff')->assertDontSee('data-test="project-page"', false);
    completeHandoff($job, $owner, ['includedScope' => 'Two shop fronts']);
    $job->forceFill(['awaiting_deposit' => false, 'production_state' => ProjectProductionState::PreProduction])->save();

    $this->actingAs($pm)->get($url)->assertOk()->assertSee('data-test="project-readiness"', false)
        ->assertSee('data-test="set-timeframe"', false)->assertDontSee('data-test="project-title"', false);
    $this->get(route('customers.journey', ['account' => $account, 'project' => $job->id, 'stage' => 'handoff']))
        ->assertOk()->assertSee('Two shop fronts')->assertDontSee('data-test="project-handoff-form"', false);
    $this->get(route('customers.journey', ['account' => $account, 'project' => $job->id, 'stage' => 'completion']))
        ->assertOk()->assertSee('Go to production')->assertDontSee('data-test="project-completion"', false);
});

test('independent stage cards recheck the lead on later requests after it moves to a different customer', function (string $page) {
    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create();
    $account = Account::factory()->create();
    $lead = journeyLead($account, Location::factory()->create());
    $card = Livewire::actingAs($owner)->test($page, ['lead' => $lead, 'journeyAccountId' => $account->id]);

    $lead->forceFill(['account_id' => Account::factory()->create()->id])->save();
    $card->call('$refresh')->assertNotFound();
})->with(['pages::leads.appointment', 'pages::leads.discovery', 'pages::leads.proposals']);
