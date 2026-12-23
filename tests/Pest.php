<?php

use App\Actions\Appointments\BookAppointment;
use App\Actions\Appointments\CancelAppointment;
use App\Actions\Appointments\CloseOutAppointment;
use App\Actions\Appointments\MarkAppointmentBookedInError;
use App\Actions\Estimates\SaveEstimateLineItem;
use App\Actions\Estimates\SaveEstimateOption;
use App\Actions\Estimates\StartEstimate;
use App\Actions\Leads\RecordManualContactAttempt;
use App\Actions\Projects\CompleteProjectHandoff;
use App\Actions\Projects\ManagePurchases;
use App\Actions\Proposals\AddProposal;
use App\Actions\Proposals\PresentEstimate;
use App\Actions\Proposals\RecordProposalResult;
use App\Actions\Queue\ClaimNextLead;
use App\Actions\Queue\EnterLeadCadence;
use App\Enums\AppointmentState;
use App\Enums\CallQueue;
use App\Enums\CancellationParty;
use App\Enums\ContactAttemptChannel;
use App\Enums\ContactAttemptDirection;
use App\Enums\ContactAttemptDisposition;
use App\Enums\EstimateType;
use App\Enums\LineItemPricing;
use App\Enums\Role;
use App\Models\Account;
use App\Models\Appointment;
use App\Models\AppointmentCancellationReason;
use App\Models\AttentionItem;
use App\Models\ContactAttempt;
use App\Models\ContactCenterSettings;
use App\Models\Estimate;
use App\Models\Lead;
use App\Models\LeadCadence;
use App\Models\LeadQueueEvent;
use App\Models\Location;
use App\Models\PriceBook;
use App\Models\ProductionRate;
use App\Models\Project;
use App\Models\ProjectHandoff;
use App\Models\ProjectSize;
use App\Models\Property;
use App\Models\Proposal;
use App\Models\Purchase;
use App\Models\QuickBooksConnection;
use App\Models\Service;
use App\Models\User;
use App\Support\Appointments\BookingResult;
use App\Support\Queue\CallingHours;
use App\Support\Queue\QueueClaim;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Component;
use Livewire\Drawer\Utils;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

/**
 * The ID of one of the three project sizes, for filling in a lead form.
 */
function projectSizeId(string $key = ProjectSize::SMALL): int
{
    return ProjectSize::forKey($key)->id;
}

function serviceNamed(string $name): Service
{
    return Service::query()->where('name', $name)->sole();
}

/**
 * A single service, as a lead form holds it: enough to satisfy "at least one service".
 *
 * @return list<string>
 */
function oneService(string $name = 'Interior Painting'): array
{
    return [(string) serviceNamed($name)->id];
}

/**
 * Make every outgoing email fail as it would when the mail server cannot be reached.
 */
function useFailingMailer(): void
{
    Mail::extend('failing', fn () => new class extends AbstractTransport
    {
        protected function doSend(SentMessage $message): void
        {
            throw new TransportException('Connection could not be established.');
        }

        public function __toString(): string
        {
            return 'failing://';
        }
    });

    config(['mail.default' => 'failing', 'mail.mailers.failing' => ['transport' => 'failing']]);
}

/**
 * Sign in as the Owner and start viewing Backoffice as a staff member, the way
 * the Owner does it: from the staff member's page in Settings.
 */
function impersonate(User $owner, User $staff): void
{
    Livewire::actingAs($owner)
        ->test('pages::settings.user', ['user' => $staff])
        ->call('impersonate')
        ->assertRedirect(route('dashboard'));
}

/**
 * The state of the Livewire page in a response, as the browser holds it.
 *
 * The page is the first component inside the layout's main area. The header
 * above it holds a component of its own, the notification bell, which is not
 * the page.
 *
 * @return array<string, mixed>
 */
function livewireSnapshot(TestResponse $response): array
{
    $html = (string) $response->getContent();
    $main = strpos($html, '<main');

    return Utils::extractAttributeDataFromHtml($main === false ? $html : substr($html, $main), 'wire:snapshot');
}

/**
 * Send a Livewire action the way a browser does: a real request through every
 * middleware. Livewire's own test helper skips middleware, and impersonation is
 * applied by middleware, so these tests must not use it once impersonating.
 *
 * @param  array<string, mixed>  $snapshot
 * @param  array<int, mixed>  $params
 * @param  array<string, mixed>  $updates
 */
function sendLivewireAction(array $snapshot, string $method, array $params = [], array $updates = []): TestResponse
{
    return test()->withHeaders(['X-Livewire' => 'true'])->postJson(app('livewire')->getUpdateUri(), [
        'components' => [[
            'snapshot' => json_encode($snapshot),
            'updates' => $updates,
            'calls' => [['method' => $method, 'params' => $params, 'path' => '']],
        ]],
    ]);
}

/**
 * Put a Lead in the call queue the way capture does, due now unless told otherwise.
 *
 * @param  array<string, mixed>  $overrides
 */
function enterQueue(Lead $lead, array $overrides = []): LeadCadence
{
    $cadence = app(EnterLeadCadence::class)->handle($lead);

    $cadence->forceFill(['due_at' => now(), ...$overrides])->save();

    return $cadence;
}

/**
 * Press "Next lead" as a staff member.
 */
function nextLead(User $user, CallQueue $queue = CallQueue::Main): QueueClaim
{
    return app(ClaimNextLead::class)->handle($user, $queue);
}

/**
 * Log a contact attempt through the slice 3 action: an outbound phone call
 * that nobody answered, made now, unless told otherwise.
 *
 * @param  array<string, mixed>  $facts
 */
function logAttempt(Lead $lead, User $by, array $facts = []): ContactAttempt
{
    $facts += [
        'submissionId' => Str::uuid()->toString(),
        'channel' => ContactAttemptChannel::Phone,
        'direction' => ContactAttemptDirection::Outbound,
        'occurredAt' => now(),
        'number' => '555-201-3344',
        'durationSeconds' => 20,
        'wasAnswered' => false,
        'wasConnected' => false,
        'disposition' => ContactAttemptDisposition::NoAnswer,
    ];

    if (is_string($facts['occurredAt'])) {
        $facts['occurredAt'] = CarbonImmutable::parse($facts['occurredAt'], 'UTC');
    }

    if (! $facts['channel']->supportsDuration()) {
        $facts['durationSeconds'] = null;
    }

    return app(RecordManualContactAttempt::class)->handle($lead, $by, ...$facts);
}

/**
 * A Lead's queue history as short words, oldest first: "hold_ended:moved".
 *
 * @return list<string>
 */
function queueHistory(Lead $lead): array
{
    return LeadQueueEvent::query()
        ->where('lead_id', $lead->id)
        ->orderBy('id')
        ->get()
        ->map(fn (LeadQueueEvent $event): string => $event->reason === null ? $event->type->value : "{$event->type->value}:{$event->reason}")
        ->all();
}

/**
 * Save a new version of the Contact Center settings, as the settings page does,
 * without going through its permission check.
 *
 * @param  array<string, mixed>  $changes
 */
function saveQueueSettings(array $changes): ContactCenterSettings
{
    $current = ContactCenterSettings::current();

    $next = new ContactCenterSettings;
    $next->forceFill([
        'version' => $current->version + 1,
        'cadence' => $current->cadence,
        'calling_opens_at' => $current->calling_opens_at,
        'calling_closes_at' => $current->calling_closes_at,
        'calling_days' => $current->calling_days,
        'hold_minutes' => $current->hold_minutes,
        'cancelled_release_days' => $current->cancelled_release_days,
        'proposal_valid_days' => $current->proposal_valid_days,
        ...$changes,
    ])->save();

    return $next;
}

/**
 * A Lead in the call queue, due now, at a location or unrouted.
 *
 * @param  array<string, mixed>  $cadence
 * @param  array<string, mixed>  $attributes
 */
function dueLead(?Location $location = null, array $cadence = [], array $attributes = []): Lead
{
    $factory = $location === null ? Lead::factory() : Lead::factory()->at($location);
    $lead = $factory->create($attributes);

    enterQueue($lead, $cadence);

    return $lead;
}

/**
 * A Lead an appointment can be booked for (rulebook, rule 1): Qualified, at a
 * Location, and linked to a customer with a property.
 *
 * @param  array<string, mixed>  $attributes
 */
function bookableLead(Location $location, ?User $assignee = null, array $attributes = []): Lead
{
    $account = Account::factory()->withPrimaryContact()->create();
    $property = Property::factory()->of($account)->create();

    $factory = Lead::factory()->at($location)->from($account, $account->primaryContact(), $property)->qualified();

    return ($assignee === null ? $factory : $factory->assignedTo($assignee))->create($attributes);
}

/**
 * Book an appointment through the action, tomorrow at 3:00 pm in the Lead's
 * Location's time for 90 minutes unless told otherwise.
 */
function bookAppointment(Lead $lead, User $salesperson, User $by, ?string $date = null, string $time = '15:00', int $minutes = Appointment::DEFAULT_MINUTES): BookingResult
{
    $timezone = CallingHours::timezoneFor($lead->location);

    return app(BookAppointment::class)->handle($lead, $salesperson, $date ?? now()->timezone($timezone)->addDay()->toDateString(), $time, $minutes, $by);
}

/**
 * The Appointment card of a Lead, as a staff member sees it on the Lead page.
 *
 * @return Testable<Component>
 */
function appointmentCard(User $user, Lead $lead): Testable
{
    return Livewire::actingAs($user)->test('pages::leads.appointment', ['lead' => $lead]);
}

/**
 * Record a cancellation of the Lead's appointment through the action, by the
 * customer for "No longer needed" unless told otherwise.
 *
 * @param  array<string, mixed>  $with  Any of: party, reason, note, disqualifies, disqualifyFor, neverShouldHaveBeenBooked.
 */
function cancelAppointment(Lead $lead, User $by, array $with = []): void
{
    app(CancelAppointment::class)->handle(
        $lead,
        $lead->standingAppointment() ?? Appointment::query()->where('lead_id', $lead->id)->orderByDesc('id')->firstOrFail(),
        array_key_exists('party', $with) ? $with['party'] : CancellationParty::Customer->value,
        array_key_exists('reason', $with) ? $with['reason'] : AppointmentCancellationReason::query()->where('name', 'No longer needed')->sole(),
        $with['note'] ?? null,
        $by,
        null,
        $with['disqualifies'] ?? null,
        $with['disqualifyFor'] ?? null,
        $with['neverShouldHaveBeenBooked'] ?? false,
    );
}

/**
 * Mark the Lead's standing appointment as run through the action, and give it
 * back as it then is. Its start time must have come.
 */
function runAppointment(Lead $lead, User $by): Appointment
{
    $appointment = $lead->standingAppointment() ?? throw new LogicException('The lead has no standing appointment to run.');

    app(CloseOutAppointment::class)->handle($lead, $appointment, AppointmentState::Run->value, null, $by);

    return $appointment->refresh();
}

/**
 * Add a proposal through the action: "Whole exterior" for $8,450, presented at
 * the Lead's latest run appointment, unless told otherwise.
 *
 * @param  array<string, mixed>  $with  Any of: name, price, appointments (a list of appointment IDs), property (a property ID).
 */
function addProposal(Lead $lead, User $by, array $with = []): Proposal
{
    return app(AddProposal::class)->handle(
        $lead,
        array_key_exists('name', $with) ? $with['name'] : 'Whole exterior',
        array_key_exists('price', $with) ? $with['price'] : '8450',
        $with['appointments'] ?? Appointment::query()->where('lead_id', $lead->id)->wereRun()->pluck('id')->take(-1)->all(),
        $by,
        propertyId: $with['property'] ?? null,
    );
}

/**
 * Build an estimate on the Lead through the actions, an Exterior one with one
 * option for each name given, each priced by a single line item at the
 * dollars given: "Whole exterior" at $8,450 unless told otherwise. A made-up
 * default price book is set up first when there is none (step 31e).
 *
 * @param  array<string, string>  $options  Each option's name and price in dollars.
 */
function estimateFor(Lead $lead, User $by, array $options = ['Whole exterior' => '8450']): Estimate
{
    if (PriceBook::companyDefault() === null) {
        $book = PriceBook::factory()->create(['hourly_rate_cents' => 5000]);
        ProductionRate::factory()->create(['price_book_id' => $book->id, 'name' => 'Sample Walls Roll', 'source_key' => 'sample-walls-roll']);
    }

    $estimate = app(StartEstimate::class)->handle($lead, EstimateType::ResidentialExterior->value, $by);
    $option = $estimate->options()->sole();

    foreach ($options as $name => $price) {
        $option ??= app(SaveEstimateOption::class)->copy($estimate, $estimate->options()->first(), $by);
        app(SaveEstimateOption::class)->handle($estimate, $option, ['name' => $name, 'description' => ''], $by);
        $option->lineItems()->delete();
        app(SaveEstimateLineItem::class)->handle($estimate, $option, null, ['name' => 'The work', 'pricing' => LineItemPricing::Price->value, 'price' => $price], $by);
        $option = null;
    }

    return $estimate->fresh('options');
}

/**
 * Present the estimate through the action, at the Lead's latest run
 * appointment unless told otherwise.
 *
 * @param  list<int>|null  $appointmentIds
 */
function presentEstimate(Estimate $estimate, User $by, ?array $appointmentIds = null): Proposal
{
    $lead = $estimate->lead()->firstOrFail();

    return app(PresentEstimate::class)->handle(
        $lead,
        $estimate,
        $appointmentIds ?? Appointment::query()->where('lead_id', $lead->id)->wereRun()->pluck('id')->take(-1)->all(),
        $by,
    );
}

/**
 * The Estimates card of a Lead (it took over the Proposals card in step
 * 31e), as a staff member sees it on the Lead page.
 *
 * @return Testable<Component>
 */
function proposalsCard(User $user, Lead $lead): Testable
{
    return Livewire::actingAs($user)->test('pages::leads.proposals', ['lead' => $lead]);
}

/**
 * A worked month of Sales at one Location, October 2026, in that Location's
 * time (10:00 am is 14:00 UTC at an Eastern Location):
 *
 *   a: issued Oct 5 to the first salesperson, run Oct 6, "Whole exterior" $8,450, sold that day for $8,200
 *   b: issued Oct 5 to the first, run Oct 7, nothing presented
 *   c: issued Oct 6 to the first, for Oct 8, cancelled by the customer
 *   d: issued Oct 6 to the first, for Oct 9, a no-show
 *   e: issued Oct 7 to the second, run Oct 12, "Cabinets only" $3,000, still pending
 *   f: issued Oct 7 to the first, for Oct 13, then marked "booked in error"
 *
 * It ends at 10:00 am on Oct 12.
 *
 * @return array<string, Lead>
 */
function octoberOfSales(Location $location, User $first, User $second, User $manager): array
{
    $leads = [];

    foreach (['a', 'b', 'c', 'd', 'e', 'f'] as $key) {
        $leads[$key] = bookableLead($location);
    }

    test()->travelTo('2026-10-05 14:00:00');
    bookAppointment($leads['a'], $first, $manager, '2026-10-06', '10:00');
    bookAppointment($leads['b'], $first, $manager, '2026-10-07', '10:00');

    test()->travelTo('2026-10-06 14:00:00');
    runAppointment($leads['a']->fresh(), $first);
    app(RecordProposalResult::class)->handle($leads['a']->fresh(), addProposal($leads['a']->fresh(), $first), 'sold', ['soldAmount' => '8200'], $first);
    bookAppointment($leads['c'], $first, $manager, '2026-10-08', '10:00');
    bookAppointment($leads['d'], $first, $manager, '2026-10-09', '10:00');

    test()->travelTo('2026-10-07 14:00:00');
    runAppointment($leads['b']->fresh(), $first);
    bookAppointment($leads['e'], $second, $manager, '2026-10-12', '10:00');
    $mistake = bookAppointment($leads['f'], $first, $manager, '2026-10-13', '10:00')->appointment;
    app(MarkAppointmentBookedInError::class)->handle($leads['f']->fresh(), $mistake, 'Wrong customer.', $manager);
    cancelAppointment($leads['c']->fresh(), $manager);

    test()->travelTo('2026-10-09 14:00:00');
    app(CloseOutAppointment::class)->handle($leads['d']->fresh(), $leads['d']->fresh()->standingAppointment(), AppointmentState::NoShow->value, null, $first);

    test()->travelTo('2026-10-12 14:00:00');
    runAppointment($leads['e']->fresh(), $second);
    addProposal($leads['e']->fresh(), $second, ['name' => 'Cabinets only', 'price' => '3000']);

    return array_map(fn (Lead $lead): Lead => $lead->fresh(), $leads);
}

/**
 * A sold job at a Location, made from bare records: a Lead with the
 * salesperson, a sold proposal and its Project. For tests about what happens
 * to a Project after the sale, where how it was sold does not matter.
 *
 * @param  array<string, mixed>  $attributes  Anything about the Project to set.
 */
function soldProject(Location $location, User $salesperson, array $attributes = []): Project
{
    $lead = bookableLead($location, $salesperson);
    $proposal = Proposal::factory()->forLead($lead)->create(['result' => 'sold', 'sold_cents' => 845000, 'result_at' => now()]);

    return Project::factory()->forProposal($proposal)->create([
        'sold_cents' => 845000,
        'sold_at' => now(),
        'salesperson_id' => $salesperson->id,
        'salesperson_name' => $salesperson->name,
        ...$attributes,
    ]);
}

/**
 * Expand two factory-built sales in batches. Each project needs its own
 * proposal and invoice, but the accounts can come back for more work.
 *
 * @param  list<Project>  $examples
 */
function addInvoicedProjects(array $examples, int $count, int $open = 0): void
{
    $proposalId = (int) DB::table('proposals')->max('id');
    $jobId = (int) DB::table('projects')->max('id');
    $invoiceId = (int) DB::table('project_invoices')->max('id');
    $proposals = array_map(fn (Project $project): array => $project->proposal->getAttributes(), $examples);
    $projects = array_map(fn (Project $project): array => $project->getAttributes(), $examples);
    foreach (array_chunk(range(1, $count), 50) as $batch) {
        $sales = $jobs = $invoices = $payments = [];
        foreach ($batch as $index) {
            $sample = ($index - 1) % count($examples);
            $sales[] = [...$proposals[$sample], 'id' => ++$proposalId];
            $jobs[] = [...$projects[$sample], 'id' => ++$jobId, 'proposal_id' => $proposalId, 'title' => 'Repaint '.$index];
            $invoices[] = ['id' => ++$invoiceId, 'project_id' => $jobId, 'kind' => 'final', 'number' => 'INV-'.$invoiceId, 'amount_cents' => 10000, 'sent_on' => '2026-11-01'];
            $payments[] = ['project_invoice_id' => $invoiceId, 'project_id' => $jobId, 'amount_cents' => $index <= $open ? 6000 : 10000, 'method' => 'card', 'received_on' => '2026-11-01'];
        }
        DB::table('proposals')->insert($sales);
        DB::table('projects')->insert($jobs);
        DB::table('project_invoices')->insert($invoices);
        DB::table('project_payments')->insert($payments);
    }
}

/**
 * Answers to every handoff question, for the tests that are not about them.
 *
 * @param  array<string, mixed>  $with  Any answer to replace.
 * @return array<string, mixed>
 */
function handoffAnswers(array $with = []): array
{
    return [
        'includedScope' => 'All four sides, trim and both doors. Two coats.',
        'exclusions' => 'None',
        'promises' => 'Done before the 24th.',
        'timing' => 'The week of the 19th. Not the 21st.',
        'access' => 'Gate code 4411. Dog in the yard.',
        'colorsStatus' => 'customer_will_choose',
        'colorsDetails' => '',
        'conditionPrep' => 'Peeling on the south side.',
        'customerPriorities' => 'A tidy site each evening matters most to them.',
        'otherNotes' => '',
        'companyCamUrl' => 'https://app.companycam.com/projects/4411',
        ...$with,
    ];
}

/**
 * Complete a Project's handoff through the action.
 *
 * @param  array<string, mixed>  $with  Any answer to replace.
 */
function completeHandoff(Project $project, User $by, array $with = []): ProjectHandoff
{
    return app(CompleteProjectHandoff::class)->handle($project, handoffAnswers($with), $by);
}

/**
 * An item of Needs Attention as the sweep keeps it, for the tests that are
 * not about the rules: open since now, at Attention, unless told otherwise.
 *
 * @param  array<string, mixed>  $attributes
 */
function attentionItem(User $user, ?Location $location, array $attributes): AttentionItem
{
    return tap((new AttentionItem)->forceFill([
        'user_id' => $user->id,
        'location_id' => $location?->id,
        'severity' => AttentionItem::ATTENTION,
        'title' => 'Something needs attention',
        'url' => '/projects',
        'opened_at' => now(),
        'last_seen_at' => now(),
        ...$attributes,
    ]))->save();
}

/**
 * A Location connected to its QuickBooks company, with keys good for an
 * hour, for the tests that are not about connecting.
 */
function connectQuickBooksFor(Location $location, string $realmId): QuickBooksConnection
{
    config(['services.quickbooks' => ['client_id' => 'test-client', 'client_secret' => 'test-secret', 'environment' => 'sandbox']]);

    return tap((new QuickBooksConnection)->forceFill([
        'location_id' => $location->id,
        'realm_id' => $realmId,
        'company_name' => 'Banana Painting '.$location->name,
        'access_token' => 'access-'.$realmId,
        'refresh_token' => 'refresh-'.$realmId,
        'access_token_expires_at' => now()->addHour(),
        'refresh_token_expires_at' => now()->addDays(100),
        'connected_at' => now(),
    ]))->save();
}

/**
 * QuickBooks' Profit and Loss report as it sends it, with the totals given in dollars.
 *
 * @return array<string, mixed>
 */
function quickBooksProfitAndLoss(string $income, string $costOfGoods, string $expenses, string $net): array
{
    $section = fn (string $group, string $title, string $total): array => ['type' => 'Section', 'group' => $group, 'Header' => ['ColData' => [['value' => $title], ['value' => '']]], 'Rows' => ['Row' => [['type' => 'Data', 'ColData' => [['value' => 'An account', 'id' => '1'], ['value' => $total]]]]], 'Summary' => ['ColData' => [['value' => 'Total '.$title], ['value' => $total]]]];
    $netOperating = number_format((float) $income - (float) $costOfGoods - (float) $expenses, 2, '.', '');

    return [
        'Header' => ['ReportName' => 'ProfitAndLoss', 'ReportBasis' => 'Accrual', 'Currency' => 'USD'],
        'Columns' => ['Column' => [['ColTitle' => '', 'ColType' => 'Account'], ['ColTitle' => 'Total', 'ColType' => 'Money']]],
        'Rows' => ['Row' => [
            $section('Income', 'Income', $income),
            $section('COGS', 'Cost of Goods Sold', $costOfGoods),
            ['type' => 'Section', 'group' => 'GrossProfit', 'Summary' => ['ColData' => [['value' => 'Gross Profit'], ['value' => number_format((float) $income - (float) $costOfGoods, 2, '.', '')]]]],
            $section('Expenses', 'Expenses', $expenses),
            ['type' => 'Section', 'group' => 'NetOperatingIncome', 'Summary' => ['ColData' => [['value' => 'Net Operating Income'], ['value' => $netOperating]]]],
            ['type' => 'Section', 'group' => 'NetIncome', 'Summary' => ['ColData' => [['value' => 'Net Income'], ['value' => $net]]]],
        ]],
    ];
}

/** Include a real independent GM decision in financial close fixtures above budget. */
function approveMaterialOverrun(Project $job): void
{
    $manager = User::factory()->withRoleAt(Role::LocationManager, $job->location)->create();
    $purchase = Purchase::query()->where('project_id', $job->id)->where('state', 'overrun')->sole();
    app(ManagePurchases::class)->decide($purchase->id, 'approve', $manager, 'overrun');
}
