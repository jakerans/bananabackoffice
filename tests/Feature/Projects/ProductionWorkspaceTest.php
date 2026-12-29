<?php

use App\Actions\Projects\CancelProjectForCorrectedSale;
use App\Actions\Projects\RecordPayments;
use App\Actions\Projects\TakeProject;
use App\Enums\ProjectProductionState;
use App\Enums\Role;
use App\Models\Location;
use App\Models\Project;
use App\Models\User;
use App\Support\Navigation\Navigation;
use App\Support\Projects\JobJourneyStep;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * Production > Workspace: sold jobs from the sale until a Production Manager
 * has them (docs/slice-8-projects-plan.md, step 8b; product-architecture.md,
 * 6.2).
 *
 * At Lakeview: "Oak St" is sold and waits for Sam's handoff; "Elm St" is
 * handed over and waits for a Production Manager; "Pine St" is Pat's.
 */

beforeEach(function () {
    $this->travelTo('2026-10-08 19:00:00');

    $this->lakeview = Location::factory()->create(['name' => 'Lakeview']);
    $this->harbor = Location::factory()->create(['name' => 'Harbor']);
    $this->owner = User::factory()->withRoleEverywhere(Role::Owner)->create(['name' => 'Olive Owner']);
    $this->manager = User::factory()->withRoleAt(Role::LocationManager, $this->lakeview)->create(['name' => 'Morgan Manager']);
    $this->sam = User::factory()->withRoleAt(Role::SalesConsultant, $this->lakeview)->create(['name' => 'Sam Sales']);
    $this->pat = User::factory()->withRoleAt(Role::ProductionManager, $this->lakeview)->create(['name' => 'Pat Production']);
    $this->pam = User::factory()->withRoleAt(Role::ProductionManager, $this->lakeview)->create(['name' => 'Pam Production']);

    $this->oak = soldProject($this->lakeview, $this->sam, ['title' => 'Exterior Painting — 1 Oak St']);
    $this->elm = soldProject($this->lakeview, $this->sam, ['title' => 'Exterior Painting — 2 Elm St']);
    $this->pine = soldProject($this->lakeview, $this->sam, ['title' => 'Exterior Painting — 3 Pine St']);

    completeHandoff($this->elm, $this->sam);
    completeHandoff($this->pine, $this->sam);
    app(TakeProject::class)->handle($this->pine, $this->pat);

    $this->travelTo('2026-10-10 19:00:00');
});

/**
 * The Workspace page, as a staff member opens it.
 */
function workspacePage(User $user, array $query = []): Testable
{
    return Livewire::actingAs($user)->withQueryParams($query)->test('pages::production.workspace');
}

function reviewForProduction(User $user, Project $project, array $queue = []): Testable
{
    return Livewire::actingAs($user)->test('pages::projects.handoff-review', [
        'project' => $project, 'accountId' => $project->account_id, 'queueContext' => $queue,
    ]);
}

/**
 * The text of one of the page's lists.
 */
function workspaceList(Testable $page, string $list): string
{
    return (string) str($page->html())->after('data-test="workspace-'.$list.'"')->before('class="flex flex-col gap-4 rounded-xl')->stripTags()->squish();
}

test('workspace is a live page in the production center', function () {
    $item = app(Navigation::class)->find('production.workspace');

    expect($item->isLive())->toBeTrue();
    expect($item->route)->toBe('production.workspace');

    foreach ([$this->owner, $this->manager, $this->pat] as $person) {
        $this->actingAs($person)->get(route('production.workspace'))->assertOk()->assertSee('data-test="production-workspace"', false);
    }
});

test('workspace is refused to people without production access, and a guest is sent to sign in', function (Role $role) {
    $person = User::factory()->withRoleEverywhere($role)->create();

    $this->actingAs($person)->get(route('production.workspace'))->assertForbidden();
    Livewire::actingAs($person)->test('pages::production.workspace')->assertForbidden();

    auth()->logout();

    $this->get(route('production.workspace'))->assertRedirect(route('login'));
})->with([Role::SalesConsultant, Role::CallCenterAgent, Role::Finance]);

test('each sold job is in the list for where it stands', function () {
    $page = workspacePage($this->pat)->assertSee('Sold jobs at Lakeview, from sales handoff through work completion and signoff.')
        ->assertSeeInOrder(['My work', $this->pine->account->display_name, 'Review new handoffs', 'Production jobs'])
        ->assertSee(route('production.schedule', ['location' => $this->lakeview->id]))
        ->assertSeeHtml('href="#jobs-new"')
        ->assertSeeHtml('id="jobs-new"')
        ->assertDontSeeHtml('href="#jobs-complete"');

    expect(workspaceList($page, 'new'))->toContain('2 Elm St')->not->toContain('1 Oak St')->not->toContain('3 Pine St');
    expect(workspaceList($page, 'awaiting-handoff'))->toContain('1 Oak St')->toContain('No handoff yet')->not->toContain('2 Elm St');
    expect(workspaceList($page, 'getting-ready'))->toContain('3 Pine St')->toContain('Yours &middot; since')->not->toContain('2 Elm St');

    // Each says what was sold, for how much, by whom and how long it has waited.
    expect(workspaceList($page, 'new'))->toContain('$8,450')->toContain('Sold by Sam Sales, 2 days ago');

    // Someone else sees whose it is by name.
    expect(workspaceList(workspacePage($this->pam), 'getting-ready'))->toContain('Pat Production &middot; since')->not->toContain('Yours &middot; since');
});

test('the queue opens the entire handoff before a production manager takes the job', function () {
    $queue = ['queue' => 'production', 'queue_location' => (string) $this->lakeview->id];
    $url = JobJourneyStep::reviewHandoffUrl($this->elm, $queue);
    $page = workspacePage($this->pam)->assertSeeHtml(e($url))
        ->assertDontSeeHtml('data-test="take-project"')->assertDontSeeHtml('data-test="assign-production-manager"');
    $this->actingAs($this->pam)->get($url)->assertOk()
        ->assertSeeTextInOrder(['Handoff from Sam Sales', 'Crew prep', 'Peeling on the south side.', 'Sales handoff notes', 'Done before the 24th.', 'The week of the 19th. Not the 21st.', 'Gate code 4411. Dog in the yard.', 'Take this job']);
    reviewForProduction($this->pam, $this->elm, $queue)->call('take')->assertHasNoErrors()
        ->assertRedirect(route('customers.journey', ['account' => $this->elm->account_id, 'project' => $this->elm, 'stage' => 'production', ...$queue]).'#project-step-welcome');
    expect($this->elm->fresh()->production_manager_id)->toBe($this->pam->id);
    expect($this->elm->fresh()->production_state)->toBe(ProjectProductionState::PreProduction);
    $page->call('$refresh');
    expect(workspaceList($page, 'new'))->toContain('Nothing is waiting for a Production Manager.');
    expect(workspaceList($page, 'getting-ready'))->toContain('2 Elm St');
});

test('a job still waiting for its handoff is seen and cannot be taken, whatever the browser sends', function () {
    reviewForProduction($this->pat, $this->oak)->assertNotFound();

    expect($this->oak->fresh()->production_manager_id)->toBeNull();
});

test('a local production manager can read a held handoff while Finance owns the outstanding deposit', function () {
    $job = $this->oak;
    $job->forceFill(['awaiting_deposit' => true])->save();
    completeHandoff($job, $this->manager);
    $url = JobJourneyStep::reviewHandoffUrl($job, ['queue' => 'home']);
    $this->actingAs($this->pat)->get($url)->assertOk()->assertSee(route('dashboard'))
        ->assertDontSee('Customer & property')
        ->assertSee('Handoff from Morgan Manager')->assertSee('Waiting for $4,225 deposit balance · Finance')
        ->assertSeeText('no signed agreement')->assertSeeText('All four sides, trim and both doors. Two coats.')
        ->assertSeeText('Crew prep')->assertSeeText('Peeling on the south side.')->assertDontSeeText('Signed option')
        ->assertSee('Gate code 4411. Dog in the yard.')->assertSee('Done before the 24th.')
        ->assertDontSee('Take this job')->assertDontSee('Change the answers');
    $this->get(route('projects.show', $job))->assertOk()->assertDontSeeHtml('data-test="take-project"');
    Livewire::actingAs($this->pat)->test('pages::projects.handoff-review', ['project' => $job])->call('take')->assertForbidden();
    expect($job->fresh()->production_manager_id)->toBeNull();

    $record = app(RecordPayments::class);
    $invoice = $record->recordInvoice($job, 'deposit', '1001', '4500', '2026-10-10', $this->manager);
    $payment = $record->recordPayment($job, $invoice->id, '500', 'card', '2026-10-10', 'ref-1', null, $this->manager);
    $record->approvePayment($job, $payment->id, User::factory()->withRoleAt(Role::Finance, $this->lakeview)->create());
    $this->actingAs($this->pat)->get($url)->assertOk()->assertSee('Waiting for $4,000 deposit balance · Finance')->assertDontSee('ref-1');

    Storage::fake('files');
    $check = $record->recordPayment($job, $invoice->id, '4000', 'check', '2026-10-10', null, UploadedFile::fake()->image('receipt.jpg'), $this->manager);
    $this->get($url)->assertOk()->assertSee('Waiting for $4,000 deposit approval · Finance')->assertDontSee('Take this job');
    $finance = User::factory()->withRoleAt(Role::Finance, $this->lakeview)->create();
    $record->approvePayment($job, $check->id, $finance);
    $this->get($url)->assertOk()->assertSeeInOrder(['Taking this job makes you its Production Manager.', 'make the welcome call.', 'Sales handoff notes', 'Take this job'])
        ->assertSeeHtml('href="#claim-project"')->assertSeeHtml('id="claim-project"')->assertDontSee('deposit balance');
    Livewire::actingAs($this->pat)->test('pages::projects.handoff-review', ['project' => $job->fresh()])->call('take')
        ->assertRedirect(route('customers.journey', ['account' => $job->account_id, 'project' => $job->id, 'stage' => 'production', 'queue' => 'home']).'#project-step-welcome');
    $this->get($url)->assertForbidden();
});

test('unclaimed scope review requires a completed current handoff and the production manager role at its own location', function () {
    $review = fn (Project $job): string => route('projects.handoff-review', $job);
    $outside = User::factory()->withRoleAt(Role::ProductionManager, $this->harbor)->create();
    foreach ([$this->sam, $this->manager, $outside] as $person) {
        $this->actingAs($person)->get($review($this->elm))->assertForbidden();
    }
    $this->actingAs($this->pat)->get($review($this->oak))->assertForbidden();
    $this->get($review($this->pine))->assertForbidden();
    $open = Livewire::actingAs($this->pat)->test('pages::projects.handoff-review', ['project' => $this->elm])->assertOk();
    $this->elm->forceFill(['cancelled_at' => now()])->save();
    $this->get($review($this->elm))->assertForbidden();
    $open->call('$refresh')->assertStatus(404);
});

test('a job someone else took a moment ago says who has it', function () {
    $page = reviewForProduction($this->pam, $this->elm);

    app(TakeProject::class)->handle($this->elm, $this->pat);

    $page->call('take')
        ->assertHasErrors('productionManagerId')
        ->assertSee('Pat Production already has this project.');

    expect($this->elm->fresh()->production_manager_id)->toBe($this->pat->id);
});

test('a manager assigns a production manager from the page, and changes one with a note', function () {
    $page = workspacePage($this->manager)
        // A manager assigns; they do not take a job themselves.
        ->assertDontSeeHtml('data-test="take-project"')
        ->assertSeeHtml('data-test="assign-production-manager"')
        ->call('openAssign', $this->elm->id)
        ->assertSee('Assign a Production Manager')
        ->assertSeeInOrder(['Choose a Production Manager', 'Pam Production', 'Pat Production'])
        ->call('assign')
        ->assertHasErrors('productionManagerId')
        ->set('productionManagerId', $this->pam->id)
        ->call('assign')
        ->assertHasNoErrors();

    expect($this->elm->fresh()->production_manager_name)->toBe('Pam Production');
    expect(workspaceList($page, 'getting-ready'))->toContain('2 Elm St')->toContain('Pam Production');

    $page->call('openAssign', $this->pine->id)
        ->assertSee('Change the Production Manager')
        ->assertSet('productionManagerId', $this->pat->id)
        ->set('productionManagerId', $this->pam->id)
        ->call('assign')
        ->assertHasErrors('assignmentNote')
        ->set('assignmentNote', 'Pat is on leave.')
        ->call('assign')
        ->assertHasNoErrors();

    expect($this->pine->fresh()->production_manager_name)->toBe('Pam Production');
});

test('the openers refuse people who may not assign', function () {
    workspacePage($this->pat)->call('openAssign', $this->elm->id)->assertForbidden();

    workspacePage($this->pat)
        ->set('productionManagerId', $this->pat->id)
        ->call('assign')
        ->assertStatus(409);

    expect($this->elm->fresh()->production_manager_id)->toBeNull();
});

test('only the location shown is listed, and a location that is not theirs is never shown', function () {
    $harborSales = User::factory()->withRoleAt(Role::SalesConsultant, $this->harbor)->create(['name' => 'Harper Harbor']);
    $harborManager = User::factory()->withRoleAt(Role::ProductionManager, $this->harbor)->create(['name' => 'Hal Harbor']);
    $dock = soldProject($this->harbor, $harborSales, ['title' => 'Exterior Painting — 9 Dock Rd']);
    completeHandoff($dock, $harborSales);

    // A Lakeview Production Manager asking for Harbor is shown Lakeview, and cannot act on a Harbor job.
    $page = workspacePage($this->pat, ['location' => $this->harbor->id])
        ->assertSee('Sold jobs at Lakeview')
        ->assertDontSee('9 Dock Rd')
        ->assertDontSeeHtml('data-test="workspace-location"');

    reviewForProduction($this->pat, $dock)->assertNotFound();

    workspacePage($harborManager)->assertSee('Sold jobs at Harbor')->assertSee('9 Dock Rd')->assertDontSee('2 Elm St');

    // Someone with both chooses.
    workspacePage($this->owner, ['location' => $this->harbor->id])
        ->assertSeeHtml('data-test="workspace-location"')
        ->assertSee('9 Dock Rd')
        ->assertDontSee('2 Elm St')
        ->set('locationId', $this->lakeview->id)
        ->assertSee('2 Elm St')
        ->assertDontSee('9 Dock Rd');
});

test('a cancelled project is in none of the lists', function () {
    app(CancelProjectForCorrectedSale::class)->apply($this->elm->proposal, 'Wrong lead.', $this->manager);
    app(CancelProjectForCorrectedSale::class)->apply($this->pine->proposal, 'Wrong lead.', $this->manager);

    workspacePage($this->manager)->assertDontSee('2 Elm St')->assertDontSee('3 Pine St')->assertSee('1 Oak St');
});

test('a manager assigns a released job from its project page', function () {
    Livewire::actingAs($this->manager)->test('pages::projects.show', ['project' => $this->elm])
        ->assertSee('Assign to job')
        ->set('productionManagerId', $this->pam->id)
        ->call('assignFirstManager')
        ->assertHasNoErrors()
        ->assertDontSee('Assign to job');

    expect($this->elm->fresh()->production_manager_id)->toBe($this->pam->id);
});

test('a project waiting for its deposit cannot be assigned from the project page', function () {
    $this->elm->forceFill(['awaiting_deposit' => true])->save();

    Livewire::actingAs($this->manager)->test('pages::projects.show', ['project' => $this->elm])
        ->assertDontSee('Assign to job')
        ->set('productionManagerId', $this->pat->id)
        ->call('assignFirstManager')
        ->assertHasErrors('productionManagerId');

    expect($this->elm->fresh()->production_manager_id)->toBeNull();
});

test('the job details panel opens the same read-only handoff and only a local PM can take it', function () {
    $url = JobJourneyStep::reviewHandoffUrl($this->elm);
    Livewire::actingAs($this->pam)->test('pages::projects.show', ['project' => $this->elm])
        ->assertSee('Production: New from Sales')->assertSeeHtml(e($url))->assertDontSeeHtml('data-test="project-workspace-link"')
        ->assertDontSeeHtml('data-test="take-project"');
    reviewForProduction($this->sam, $this->elm)->assertDontSeeHtml('data-test="take-project"')->call('take')->assertForbidden();
    reviewForProduction($this->pam, $this->elm)->call('take')->assertHasNoErrors();
    Livewire::actingAs($this->sam)->test('pages::projects.show', ['project' => $this->elm->fresh()])
        ->assertSee('Production: Pre-production')->assertSee('Production Manager: Pam Production')->assertSee('Project taken by its Production Manager')
        ->assertDontSeeHtml('data-test="project-workspace-link"')->assertDontSeeHtml('data-test="take-project"');
});
