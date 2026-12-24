<?php

use App\Actions\Projects\ChangeWorkPackages;
use App\Actions\Projects\CompleteProject;
use App\Actions\Projects\ManageWarrantyCases;
use App\Actions\Projects\ReconcileJobCosts;
use App\Actions\Projects\RecordJobCosts;
use App\Actions\Projects\RecordPayments;
use App\Actions\Projects\TakeProject;
use App\Enums\ProjectProductionState;
use App\Enums\Role;
use App\Models\Location;
use App\Models\ProjectPayment;
use App\Models\User;
use App\Support\Access\CurrentLocation;
use App\Support\Projects\JobJourneyStep;
use App\Support\Projects\Payments;
use App\Support\Projects\ProductionPath;
use App\Support\Projects\ProjectQueueReturn;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    $this->branch = Location::factory()->create(['name' => 'Northside']);
    $this->rep = User::factory()->withRoleAt(Role::SalesConsultant, $this->branch)->create();
    $this->pm = User::factory()->withRoleAt(Role::ProductionManager, $this->branch)->create();
    $this->finance = User::factory()->withRoleAt(Role::Finance, $this->branch)->create();
    $this->job = soldProject($this->branch, $this->rep);
});

test('sales and finance can work in parallel while a deposit is outstanding', function () {
    $this->job->forceFill(['awaiting_deposit' => true])->save();
    expect(JobJourneyStep::for($this->job, $this->rep))->toMatchArray(['stage' => 'handoff', 'action' => 'Complete the sales handoff', 'owner' => $this->rep->name])
        ->and(JobJourneyStep::for($this->job, $this->finance)['url'])->toBe(route('customers.journey', ['account' => $this->job->account_id, 'project' => $this->job, 'panel' => 'payments']).'#project-step-payments')
        ->and(fn () => JobJourneyStep::for($this->job, $this->pm))->toThrow(AuthorizationException::class);
});

test('a new job gives its next person the matching control and everyone else a waiting state', function () {
    completeHandoff($this->job, $this->rep);
    expect(JobJourneyStep::for($this->job->fresh(), $this->pm))->toMatchArray(['action' => 'Review handoff', 'stage' => 'production', 'url' => JobJourneyStep::reviewHandoffUrl($this->job)])
        ->and(JobJourneyStep::for($this->job->fresh(), $this->rep)['url'])->toBeNull();
    $this->job->forceFill(['production_manager_id' => $this->pm->id, 'production_manager_name' => $this->pm->name, 'production_manager_assigned_at' => now(), 'production_state' => ProjectProductionState::PreProduction])->save();
    expect(JobJourneyStep::for($this->job->fresh(), $this->pm)['url'])->toEndWith('#project-step-welcome');
    $this->job->forceFill(['welcome_call_on' => today()])->save();
    expect(JobJourneyStep::for($this->job->fresh(), $this->pm)['url'])->toEndWith('#project-step-timeframe');
});

test('a deposit awaiting bank approval directs a different finance user to the specific payment', function () {
    $this->travelTo('2026-11-02 17:00:00');
    $this->job->forceFill(['awaiting_deposit' => true])->save();
    completeHandoff($this->job, $this->rep);
    $record = app(RecordPayments::class);
    $invoice = $record->recordInvoice($this->job, 'deposit', 'D100', '2,500', '2026-11-02', $this->finance);
    $payment = $record->recordPayment($this->job, $invoice->id, '1,000', 'check', '2026-11-02', 'check100', UploadedFile::fake()->image('Receipt.jpg'), $this->finance);
    $reviewer = User::factory()->withRoleAt(Role::Finance, $this->branch)->create();
    expect(JobJourneyStep::for($this->job->fresh(), $this->finance)['url'])->toBeNull()
        ->and(JobJourneyStep::for($this->job->fresh(), $reviewer)['url'])->toEndWith('#payment-'.$payment->id);

    $later = $record->recordPayment($this->job, $invoice->id, '1,500', 'check', '2026-11-02', 'check101', UploadedFile::fake()->image('Receipt.jpg'), $reviewer);
    expect(JobJourneyStep::for($this->job->fresh(), $this->finance)['url'])->toEndWith('#payment-'.$later->id);
});

test('a receipt follows its eligible approver to the production handoff, with a waiting state for its recorder', function () {
    $this->travelTo('2026-11-02 17:00:00');
    $this->job->forceFill(['awaiting_deposit' => true])->save();
    completeHandoff($this->job, $this->rep);
    $record = app(RecordPayments::class);
    $invoice = $record->recordInvoice($this->job, 'deposit', 'D201', '2,500', '2026-11-02', $this->finance);
    $payment = $record->recordPayment($this->job, $invoice->id, '2,500', 'check', '2026-11-02', 'check201', UploadedFile::fake()->image('Receipt.jpg'), $this->finance);

    Livewire::actingAs($this->finance)->test('pages::projects.payments', ['project' => $this->job])
        ->assertSee('Another Finance approver or the Owner must verify it.')
        ->assertDontSeeHtml('data-test="approve-payment"');
    $this->get(route('finance.receivables'))->assertSee('Waiting for another approver')->assertDontSee('Review payment');

    $reviewer = User::factory()->withRoleAt(Role::Finance, $this->branch)->create();
    $this->actingAs($reviewer)->get(route('finance.receivables'))->assertSee('Review payment');
    Livewire::test('pages::projects.payments', ['project' => $this->job])
        ->assertSeeHtml('data-test="approve-payment"')
        ->call('openApprove', $payment->id)->call('approvePayment')->assertHasNoErrors()
        ->assertSeeInOrder(['$2,500 deposit verified', 'Next for Production at Northside', 'Waiting for Production to take the job', 'Invoice balance'])
        ->assertDontSee('Assign a Production Manager');
    expect($this->job->refresh()->awaiting_deposit)->toBeFalse();
    $queue = ['queue' => 'home'];
    Livewire::actingAs($this->pm)->test('pages::projects.payments', ['project' => $this->job, 'queueContext' => $queue])
        ->assertSee('Review handoff')->assertSee(JobJourneyStep::reviewHandoffUrl($this->job, $queue));
});

test('deposit guidance distinguishes verification from unavailable approvals', function (string $outcome, string $action) {
    $this->travelTo('2026-11-02 17:00:00');
    $this->job->forceFill(['awaiting_deposit' => true])->save();
    completeHandoff($this->job, $this->rep);
    $manager = User::factory()->withRoleAt(Role::LocationManager, $this->branch)->create();
    $record = app(RecordPayments::class);
    $invoice = $record->recordInvoice($this->job, 'deposit', 'D202', '2,500', '2026-11-02', $this->finance);
    $payment = $record->recordPayment($this->job, $invoice->id, '2,500', 'card', '2026-11-02', 'card202', null, $manager);
    $payment->forceFill($outcome === 'missing' ? ['posting_missing_at' => now()] : ['outcome' => $outcome])->save();

    $step = JobJourneyStep::for($this->job->fresh(), $this->finance);
    expect($step['action'])->toBe($action);
    expect($step['url'])->toBe($outcome === ProjectPayment::PENDING ? null : route('customers.journey', ['account' => $this->job->account_id, 'project' => $this->job, 'panel' => 'payments']).'#payment-'.$payment->id);
    expect(ProjectPayment::query()->readyForApproval()->whereKey($payment)->exists())->toBeFalse();
    expect(Payments::for($this->job)->depositHoldLabel())->toBe('Waiting for $2,500 deposit verification · Finance');
    Livewire::actingAs($this->finance)->test('pages::projects.payments', ['project' => $this->job])
        ->assertDontSeeHtml('data-test="approve-payment"')->assertDontSeeHtml('data-test="record-payment"');
    $this->get(route('finance.receivables'))->assertOk()->assertSee($action)->assertDontSee('Review payment');
})->with([
    [ProjectPayment::PENDING, 'Waiting for Square'],
    [ProjectPayment::CONFLICT, 'Resolve payment mismatch'],
    ['missing', 'Verify missing QuickBooks payment'],
]);

test('Finance checks an oversized QuickBooks receipt against the balance without an impossible approval', function () {
    $this->travelTo('2026-11-02 17:00:00');
    $this->job->forceFill(['awaiting_deposit' => true])->save();
    completeHandoff($this->job, $this->rep);
    $record = app(RecordPayments::class);
    $invoice = $record->recordInvoice($this->job, 'deposit', 'D204', '2,500', '2026-11-02', $this->finance);
    $record->recordPayment($this->job, $invoice->id, '2,000', 'card', '2026-11-02', 'paid204', null, $this->finance);
    $payment = ProjectPayment::forceCreate([
        'project_id' => $this->job->id, 'project_invoice_id' => $invoice->id, 'amount_cents' => 60000,
        'method' => 'card', 'received_on' => '2026-11-02', 'needs_approval' => true, 'outcome' => ProjectPayment::REVIEW,
        'from_quickbooks' => true, 'provider' => 'quickbooks', 'quickbooks_payment_id' => '204', 'recorded_by_name' => 'QuickBooks',
    ]);

    expect(JobJourneyStep::for($this->job->fresh(), $this->finance)['action'])->toBe('Check the invoice balance');
    Livewire::actingAs($this->finance)->test('pages::projects.payments', ['project' => $this->job])
        ->assertSee('Check the allocation in QuickBooks')->assertDontSeeHtml('data-test="approve-payment"')
        ->call('openApprove', $payment->id)->call('approvePayment')->assertHasErrors('payment');
    expect($payment->fresh()->counts())->toBeFalse();
});

test('a returned deposit stays with Finance while the assigned manager continues the welcome call', function () {
    $this->travelTo('2026-11-02 17:00:00');
    $this->job->forceFill(['awaiting_deposit' => true])->save();
    completeHandoff($this->job, $this->rep);
    $record = app(RecordPayments::class);
    $invoice = $record->recordInvoice($this->job, 'deposit', 'D203', '2,500', '2026-11-02', $this->finance);
    $payment = $record->recordPayment($this->job, $invoice->id, '2,500', 'ach', '2026-11-02', 'ach203', null, $this->finance);
    app(TakeProject::class)->handle($this->job->refresh(), $this->pm);

    Livewire::actingAs($this->finance)->test('pages::projects.payments', ['project' => $this->job])
        ->call('openTransfer', $payment->id, 'return')->call('confirmTransfer')->assertHasNoErrors()->assertSee('ACH returned');
    expect(Payments::for($this->job->refresh())->balanceCents())->toBe(250000);
    expect(ProductionPath::for($this->job)->next()['anchor'])->toBe('project-step-welcome');
    expect(JobJourneyStep::for($this->job, $this->pm)['url'])->toEndWith('#project-step-welcome');
});

test('the Owner is offered the deposit payment they recorded for bank verification', function () {
    $this->travelTo('2026-11-02 17:00:00');
    $this->job->forceFill(['awaiting_deposit' => true])->save();
    completeHandoff($this->job, $this->rep);
    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create();
    $record = app(RecordPayments::class);
    $invoice = $record->recordInvoice($this->job, 'deposit', 'D101', '2,500', '2026-11-02', $owner);
    $payment = $record->recordPayment($this->job, $invoice->id, '2,500', 'check', '2026-11-02', 'check102', UploadedFile::fake()->image('Receipt.jpg'), $owner);

    expect(JobJourneyStep::for($this->job->fresh(), $owner))->toMatchArray([
        'action' => 'Review the deposit payment',
        'detail' => 'Verify the payment against the bank before approving it.',
        'url' => route('customers.journey', ['account' => $this->job->account_id, 'project' => $this->job, 'panel' => 'payments']).'#payment-'.$payment->id,
    ]);
});

test('a historic finished job goes to inspection then final billing despite missing old preparation data', function () {
    $this->job->forceFill(['production_manager_id' => $this->pm->id, 'production_manager_name' => $this->pm->name, 'production_state' => ProjectProductionState::WorkComplete])->save();
    expect(JobJourneyStep::for($this->job, $this->pm)['url'])->toEndWith('#completion-inspection');
    $this->job->forceFill(['production_state' => ProjectProductionState::SignedOff])->save();
    expect(JobJourneyStep::for($this->job, $this->finance))->toMatchArray(['action' => 'Review final billing', 'url' => route('customers.journey', ['account' => $this->job->account_id, 'project' => $this->job, 'panel' => 'payments']).'#project-step-payments']);
    Livewire::actingAs($this->pm)->test('pages::projects.completion', ['project' => $this->job])->assertSee('View or report a warranty concern');
});

test('a work package with expired proposed dates never sends its manager to give the crew an expired offer', function () {
    $this->travelTo('2026-11-02 17:00:00');
    completeHandoff($this->job, $this->rep);
    $this->job->forceFill(['production_manager_id' => $this->pm->id, 'production_manager_name' => $this->pm->name, 'welcome_call_on' => '2026-11-02', 'timeframe_earliest' => '2026-11-09', 'timeframe_latest' => '2026-11-13', 'production_state' => ProjectProductionState::PreProduction])->save();
    $work = app(ChangeWorkPackages::class);
    $package = $work->addPackage($this->job, ['name' => 'Kitchen', 'scope' => 'Walls', 'workingDays' => '2', 'minimumCrew' => '2'], $this->pm);
    $queue = ['queue' => 'schedule', 'queue_location' => (string) $this->branch->id, 'queue_week' => '2026-11-02'];
    Livewire::actingAs($this->pm)->withQueryParams(['via' => 'journey', ...$queue])->test('pages::projects.work-order', ['project' => $this->job, 'workPackage' => $package])
        ->assertSet('returnUrl', route('customers.journey', ['account' => $this->job->account_id, 'project' => $this->job->id, 'stage' => 'production', ...$queue]).'#work-package-'.$package->id);
    expect(JobJourneyStep::for($this->job->fresh(), $this->pm)['action'])->toBe('Record dates offered to the homeowner');
    $work->proposeWindow($this->job, $package->id, '2026-11-09', '2026-11-10', $this->pm);
    expect(JobJourneyStep::for($this->job->fresh(), $this->pm)['action'])->toBe('Set crew payout');
    $work->setPayout($this->job, $package->id, '800', null, $this->pm);
    expect(JobJourneyStep::for($this->job->fresh(), $this->pm)['action'])->toBe('Arrange the crew');
    $this->travelTo('2026-11-10 17:00:00');
    expect(JobJourneyStep::for($this->job->fresh(), $this->pm)['action'])->toBe('Record dates offered to the homeowner');
});

test('the next closeout action follows the walkthrough and unresolved punch items into signoff', function () {
    $this->travelTo('2026-11-02 17:00:00');
    completeHandoff($this->job, $this->rep);
    $this->job->forceFill(['production_manager_id' => $this->pm->id, 'production_manager_name' => $this->pm->name, 'production_state' => ProjectProductionState::WorkComplete])->save();
    $complete = app(CompleteProject::class);
    $complete->inspect($this->job, '2026-11-02', $this->pm->name, null, $this->pm);
    expect(JobJourneyStep::for($this->job->fresh(), $this->pm)['url'])->toEndWith('#completion-walkthrough');
    $complete->walkthrough($this->job, '2026-11-02', $this->pm->name, null, null, $this->pm);
    $touchup = $complete->addPunchItem($this->job, 'Bedroom trim', 'banana', $this->pm);
    expect(JobJourneyStep::for($this->job->fresh(), $this->pm)['action'])->toBe('Finish the open punch list');
    $url = route('customers.journey', ['account' => $this->job->account_id, 'project' => $this->job, 'stage' => 'completion', 'queue' => 'home']);
    $this->actingAs($this->pm)->get(route('dashboard'))->assertSee($url.'#punch-item-'.$touchup->id);
    $this->get($url)->assertOk()->assertSeeHtml('id="punch-item-'.$touchup->id.'"')->assertSee('Bedroom trim')->assertSee('Mark repair verified');
    $complete->finishPunchItem($this->job, $touchup->id, '2026-11-02', $this->pm);
    expect(JobJourneyStep::for($this->job->fresh(), $this->pm)['url'])->toEndWith('#completion-signoff');
});

test('a payment awaiting approval does not hide a separate pending margin review for the same job', function () {
    $this->travelTo('2026-12-11 17:00:00');
    $this->job->forceFill(['production_manager_id' => $this->pm->id, 'production_state' => ProjectProductionState::SignedOff])->save();
    app(RecordJobCosts::class)->submit($this->job, $this->pm);
    $record = app(RecordPayments::class);
    $invoice = $record->recordInvoice($this->job, 'final', 'F100', '500', '2026-12-11', $this->finance);
    $payment = $record->recordPayment($this->job, $invoice->id, '500', 'check', '2026-12-11', 'check100', UploadedFile::fake()->image('Receipt.jpg'), $this->finance);
    $reviewer = User::factory()->withRoleAt(Role::Finance, $this->branch)->create();

    $base = route('customers.journey', ['account' => $this->job->account_id, 'project' => $this->job, 'panel' => 'costing', 'queue' => 'home']);
    $paymentUrl = route('customers.journey', ['account' => $this->job->account_id, 'project' => $this->job, 'panel' => 'payments', 'queue' => 'home']).'#payment-'.$payment->id;
    $this->actingAs($reviewer)->get(route('dashboard'))->assertOk()
        ->assertSee($paymentUrl)->assertSee('Review the payment')
        ->assertSee($base.'#project-step-costing')->assertSee('Approve final gross margin');
    $this->actingAs($this->finance)->get(route('dashboard'))->assertDontSee($paymentUrl)->assertSee($base.'#project-step-costing');
});

test('after signoff payment and an open warranty case keep their own owners', function () {
    $this->travelTo('2026-11-02 17:00:00');
    $this->job->forceFill(['production_manager_id' => $this->pm->id, 'production_manager_name' => $this->pm->name, 'production_state' => ProjectProductionState::SignedOff])->save();
    $billing = app(RecordPayments::class);
    expect(JobJourneyStep::for($this->job->fresh(), $this->pm))->toMatchArray(['action' => 'Enter job costs', 'owner' => $this->pm->name]);
    app(RecordJobCosts::class)->submit($this->job, $this->pm);
    $final = $billing->recordInvoice($this->job, 'final', '1100', '500', '2026-11-02', $this->finance);
    expect(JobJourneyStep::for($this->job->fresh(), $this->pm))->toMatchArray(['action' => 'Check final payment status', 'owner' => $this->pm->name]);
    $billing->recordPayment($this->job, $final->id, '500', 'card', '2026-11-02', 'ref_500', null, $this->finance);
    expect(JobJourneyStep::for($this->job->fresh(), $this->pm))->toMatchArray(['action' => 'Approve final gross margin', 'owner' => 'Finance at Northside', 'url' => null]);
    $receipt = Livewire::actingAs($this->finance)->test('pages::projects.payments', ['project' => $this->job])
        ->assertSee('Approve final gross margin')->assertSee(JobJourneyStep::panelUrl($this->job, 'costing'));
    $finance = app(ReconcileJobCosts::class);
    $finance->approve($this->job, $this->finance);
    $receipt->dispatch('project-job-costing-changed')->assertSee('Close job financially');
    expect(JobJourneyStep::for($this->job->fresh(), $this->finance))->toMatchArray(['action' => 'Close job financially', 'url' => JobJourneyStep::panelUrl($this->job, 'costing')]);
    $finance->close($this->job, $this->finance);
    expect(JobJourneyStep::for($this->job->fresh(), $this->pm)['action'])->toBe('Financially closed');
    $case = app(ManageWarrantyCases::class)->open($this->job, 'Front door paint', 'Homeowner by phone', $this->pm);
    expect(JobJourneyStep::for($this->job->fresh(), $this->pm)['url'])->toBe(route('projects.warranty-case', [$this->job, $case]));
});

test('submitted costs and a missing final invoice share one Finance handoff for the selected job', function () {
    $this->travelTo('2026-12-11 17:00:00');
    $this->job->forceFill(['production_manager_id' => $this->pm->id, 'production_manager_name' => $this->pm->name, 'production_state' => ProjectProductionState::SignedOff])->save();
    app(RecordJobCosts::class)->submit($this->job, $this->pm);
    $job = $this->job->fresh();
    $url = route('customers.journey', ['account' => $job->account_id, 'project' => $job, 'stage' => 'completion']).'#project-step-finance';

    expect(JobJourneyStep::for($job, $this->pm))->toMatchArray(['action' => 'With Finance', 'owner' => 'Finance at Northside', 'url' => $url]);
    $this->actingAs($this->pm)->get($url)->assertOk()
        ->assertSee('With Finance')->assertSee('Owner · Finance at Northside')->assertDontSee('Review costs for margin approval');
    Livewire::actingAs($this->pm)->test('pages::projects.completion', ['project' => $job, 'journeyAccountId' => $job->account_id])
        ->assertSee('With Finance')->assertSee('Either can be done first.');
    $home = $this->actingAs($this->finance)->withSession([CurrentLocation::SESSION_KEY => $this->branch->id])->get(route('dashboard'))->assertOk()
        ->assertSee($job->customerAndJobNumber())->assertSee('Review invoice and margin')->assertSee(ProjectQueueReturn::carry($url, ['queue' => 'home']))->assertDontSee('Review final billing');
    expect(substr_count($home->getContent(), e($job->customerAndJobNumber())))->toBe(1);
    $this->get(ProjectQueueReturn::carry($url, ['queue' => 'home']))->assertOk()
        ->assertSeeHtml('id="project-step-finance"')->assertSee('Review costs for margin approval')
        ->assertSee(route('customers.journey', ['account' => $job->account_id, 'project' => $job, 'panel' => 'payments', 'queue' => 'home']).'#project-step-payments')
        ->assertDontSee('Where this job is');
    $this->get($url)->assertOk()->assertSee('Review final invoice')->assertSee('Review costs for margin approval')
        ->assertDontSee('Next: Final invoice');

    app(ReconcileJobCosts::class)->approve($job, $this->finance);
    $older = [];
    foreach ([2, 1] as $daysAgo) {
        $older[] = soldProject($this->branch, $this->rep, ['account_id' => $job->account_id, 'production_state' => ProjectProductionState::SignedOff, 'sold_at' => now()->subDays($daysAgo)]);
    }
    $paymentUrl = route('customers.journey', ['account' => $job->account_id, 'project' => $job, 'panel' => 'payments', 'queue' => 'home']).'#project-step-payments';
    $this->get(route('dashboard'))->assertSeeInOrder([$older[0]->customerAndJobNumber(), $older[1]->customerAndJobNumber(), $job->customerAndJobNumber(), $paymentUrl, 'Review final billing'])
        ->assertDontSee('Review invoice and margin');
    expect(JobJourneyStep::for($job->fresh(), $this->finance)['action'])->toBe('Review final billing');

    app(RecordPayments::class)->recordInvoice($job, 'final', 'F-13', '500', '2026-12-11', $this->finance);
    $this->get(route('dashboard'))->assertDontSee($paymentUrl)->assertSee($older[0]->customerAndJobNumber())->assertSee($older[1]->customerAndJobNumber());
});

test('a job can return only to an authorized queue and carries the selected calendar week through a task', function () {
    $context = ['queue' => 'schedule', 'queue_location' => (string) $this->branch->id, 'queue_week' => '2026-12-07'];
    expect(ProjectQueueReturn::parameters($context, $this->pm))->toBe($context)
        ->and(ProjectQueueReturn::parameters($context, $this->finance))->toBe([])
        ->and(ProjectQueueReturn::parameters([...$context, 'queue_location' => '999999'], $this->pm))->toBe([])
        ->and(ProjectQueueReturn::parameters([...$context, 'queue' => 'https://example.com/'], $this->pm))->toBe([])
        ->and(ProjectQueueReturn::link($context)['url'])->toBe(route('production.schedule', ['location' => $this->branch->id, 'from' => '2026-12-07']))
        ->and(ProjectQueueReturn::carry(route('customers.journey', ['account' => $this->job->account_id, 'stage' => 'production']).'#project-step-work', $context))
        ->toBe(route('customers.journey', ['account' => $this->job->account_id, 'stage' => 'production', ...$context]).'#project-step-work');
    $page = $this->actingAs($this->pm)->get(route('projects.show', ['project' => $this->job, ...$context]))->assertOk()->assertSee('Production schedule');
    $trail = Str::between($page->getContent(), 'data-test="page-orientation">', '</nav>');
    expect($trail)->toContain('Production Center', e(route('production.schedule', ['location' => $this->branch->id, 'from' => '2026-12-07'])));
});

test('receivables starts in the working location and remembers an explicit all-location view', function () {
    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create();
    $other = Location::factory()->create(['name' => 'Harborview']);
    $this->actingAs($owner)->withSession([CurrentLocation::SESSION_KEY => $other->id]);
    Livewire::test('pages::finance.receivables')->assertSet('locationId', (string) $other->id)->assertSee('Balances for Harborview.');
    Livewire::withQueryParams(['location' => 'all'])->test('pages::finance.receivables')->assertSet('locationId', 'all')->assertSee('Balances across your finance locations.');
});
