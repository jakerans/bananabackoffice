<?php

use App\Actions\Projects\RecordPayments;
use App\Enums\LeadStatus;
use App\Enums\ProjectProductionState;
use App\Enums\Role;
use App\Models\Account;
use App\Models\Contact;
use App\Models\Lead;
use App\Models\Location;
use App\Models\Project;
use App\Models\Property;
use App\Models\Proposal;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;

function journeyLead(Account $account, Location $location, array $attributes = []): Lead
{
    return Lead::factory()->at($location)->from($account, property: Property::factory()->of($account)->create())->create($attributes);
}

function journeyJob(Lead $lead, array $attributes = []): Project
{
    return Project::factory()->forProposal(Proposal::factory()->forLead($lead)->create())->create($attributes);
}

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
    $this->actingAs($finance)->get($url)->assertOk()->assertSee('View payments')->assertDontSee('Open visit report');
    $record = app(RecordPayments::class);
    $invoice = $record->recordInvoice($job, 'deposit', 'D100', '2,500', '2026-11-02', $finance);
    $record->recordPayment($job, $invoice->id, '2,500', 'check', '2026-11-02', 'check100', UploadedFile::fake()->image('Receipt.jpg'), $finance);
    $this->actingAs($rep)->get($url)->assertOk()->assertSee('Payment recorded. Finance must verify it against the bank before it counts toward the deposit.')->assertDontSee('check100');
    completeHandoff($job, $rep);
    $this->actingAs($rep)->get($url)->assertOk()->assertSee('Handoff completed by Sam Sales.')->assertDontSee('Sales can complete the handoff in the meantime.');
    $job->forceFill(['awaiting_deposit' => false])->save();
    $this->actingAs($rep)->get($url)->assertOk()->assertSee('Handoff completed by Sam Sales.')->assertSee('No deposit hold on this job.')->assertSee('Unassigned.')->assertDontSee('Open Production assignment');
    $this->actingAs($pm)->get($url)->assertOk()->assertSee('Open Production assignment');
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
        ->assertDontSee('Old interior scope');
    $this->get($url(['lead' => $new->id, 'stage' => 'handoff']))->assertOk()->assertSee('Choose the job for this stage')
        ->assertSee(route('customers.journey', ['account' => $account, 'project' => $second->id, 'stage' => 'handoff']));
    $this->get($url(['project' => $job->id, 'stage' => 'handoff']))->assertOk()->assertSee('data-test="project-handoff-form"', false);
    $this->get($url(['project' => $cancelled->id]))->assertOk()->assertSee('View cancelled job')->assertDontSee('Complete handoff');
    $this->get($url(['lead' => $old->id, 'project' => $job->id]))->assertNotFound();
    $this->get($url(['lead' => $unrelated->id]))->assertNotFound();
    $this->get($url(['lead' => 'invalid']))->assertNotFound();
    $this->get($url(['stage' => 'unknown']))->assertNotFound();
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
