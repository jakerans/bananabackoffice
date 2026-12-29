<?php

use App\Actions\Attachments\RemoveAttachment;
use App\Actions\Projects\AddPhotos;
use App\Actions\Projects\AwardWorkPackage;
use App\Actions\Projects\ChangeColorSpecification;
use App\Actions\Projects\ChangeInsuranceDeduction;
use App\Actions\Projects\ChangeWorkPackages;
use App\Actions\Projects\LogDailyWorkUpdate;
use App\Actions\Projects\RecordColorApproval;
use App\Actions\Projects\RecordWelcomeCall;
use App\Actions\Projects\RecordWork;
use App\Actions\Projects\SendWorkOrder;
use App\Actions\Projects\SetCrewArrival;
use App\Actions\Projects\SetProjectTimeframe;
use App\Actions\Projects\TakeProject;
use App\Actions\Subcontractors\ChangeSubcontractor;
use App\Actions\Subcontractors\RecordCompliance;
use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\AuditEvent;
use App\Models\ComplianceRequirement;
use App\Models\InsuranceDeductionRate;
use App\Models\Location;
use App\Models\Project;
use App\Models\Subcontractor;
use App\Models\User;
use App\Models\WorkOrderSent;
use App\Models\WorkPackage;
use App\Support\Customers\CustomerActivity;
use App\Support\Projects\JobJourneyStep;
use App\Support\Projects\WorkOrder;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * The work order, step 13c (docs/slice-13-giving-work-plan.md;
 * product-architecture.md, 6.6 and 7.2; decision 151, questions 7 to 9).
 *
 * It is Wednesday 14 October 2026 at Lakeview. "Oak St" is ready; its whole
 * exterior pays $4,250 and is given to Sandia Brush Co. for 16 to 20
 * November. The customer has not approved the colors yet.
 */

beforeEach(function () {
    $this->travelTo('2026-10-14 15:00:00');

    $this->lakeview = Location::factory()->create(['name' => 'Lakeview']);
    $this->owner = User::factory()->withRoleEverywhere(Role::Owner)->create(['name' => 'Olive Owner']);
    $this->manager = User::factory()->withRoleAt(Role::LocationManager, $this->lakeview)->create(['name' => 'Morgan Manager']);
    $this->sam = User::factory()->withRoleAt(Role::SalesConsultant, $this->lakeview)->create(['name' => 'Sam Sales']);
    $this->pat = User::factory()->withRoleAt(Role::ProductionManager, $this->lakeview)->create(['name' => 'Pat Production']);
    $this->finance = User::factory()->withRoleEverywhere(Role::Finance)->create(['name' => 'Fran Finance']);

    $this->project = soldProject($this->lakeview, $this->sam, ['title' => 'Whole exterior — 1 Oak St']);
    completeHandoff($this->project, $this->sam);
    app(TakeProject::class)->handle($this->project, $this->pat);
    app(RecordWelcomeCall::class)->handle($this->project, '2026-10-14', null, $this->pat);
    app(SetProjectTimeframe::class)->handle($this->project, '2026-11-16', '2026-11-27', null, null, $this->pat);
    $this->package = app(ChangeWorkPackages::class)->addPackage($this->project, ['name' => 'Whole exterior', 'scope' => 'All four sides, two coats.', 'workingDays' => '5', 'minimumCrew' => '3'], $this->pat);
    app(ChangeWorkPackages::class)->setPayout($this->project, $this->package->id, '4250', null, $this->pat);
    $this->first = app(ChangeWorkPackages::class)->proposeWindow($this->project, $this->package->id, '2026-11-16', '2026-11-20', $this->pat);
    $this->later = app(ChangeWorkPackages::class)->proposeWindow($this->project, $this->package->id, '2026-11-23', '2026-11-27', $this->pat);
    $this->project = $this->project->fresh();
});

/**
 * An Active subcontractor at Lakeview with every base item on file, or with
 * workers' compensation covered by Banana.
 */
function workOrderSubcontractor($test, bool $usesBananaCoverage = false): Subcontractor
{
    $subcontractor = app(ChangeSubcontractor::class)->add(['businessName' => 'Sandia Brush Co.', 'contactName' => 'Rosa Alvarez', 'phone' => '505-555-0142', 'locationIds' => [(string) $test->lakeview->id]], $test->pat);
    app(ChangeSubcontractor::class)->moveTo($subcontractor, 'active', null, $test->pat);

    foreach (ComplianceRequirement::query()->whereNotNull('base_key')->get() as $requirement) {
        $covered = $usesBananaCoverage && $requirement->base_key === 'workers_comp';
        app(RecordCompliance::class)->handle($subcontractor, $requirement->id, $covered ? null : '2026-10-01', $requirement->expires && ! $covered ? '2027-09-30' : null, $covered, null, $test->pat);
    }

    return $subcontractor->fresh();
}

function workOrderAwarded($test, bool $usesBananaCoverage = false, ?int $windowId = null): Subcontractor
{
    $subcontractor = workOrderSubcontractor($test, $usesBananaCoverage);
    app(AwardWorkPackage::class)->award($test->project, $test->package->id, $subcontractor->id, $windowId ?? $test->first->id, 'Rosa Alvarez', 'phone', '2026-10-14', $test->pat);

    return $subcontractor;
}

function workOrderColorsApproved($test): void
{
    app(ChangeColorSpecification::class)->addLine($test->project, [
        'area' => 'Exterior', 'surface' => 'Siding', 'manufacturer' => 'Sherwin-Williams', 'colorName' => 'Repose Gray',
        'colorCode' => 'SW 7015', 'sheen' => 'satin', 'product' => 'Duration', 'note' => '',
    ], $test->pat);
    app(RecordColorApproval::class)->handle($test->project, 'Pat Customer', 'phone', '2026-10-14', $test->pat);
}

function workOrderOf($test): ?WorkOrder
{
    $project = Project::query()->with(['colorSpecifications.lines'])->findOrFail($test->project->id);
    $package = WorkPackage::query()->with(['currentAward.subcontractor.locations', 'currentAward.subcontractor.complianceRecords'])->findOrFail($test->package->id);

    return WorkOrder::for($project, $package);
}

function workOrderSent($test, ?User $by = null): WorkOrderSent
{
    return app(SendWorkOrder::class)->handle($test->project, $test->package->id, 'email', '2026-10-14', $by ?? $test->pat);
}

test('dispatch warns before overlapping an accepted window and only drafts a dropped booking', function () {
    $crew = workOrderAwarded($this);
    $packages = app(ChangeWorkPackages::class);
    $second = $packages->addPackage($this->project, ['name' => 'Fence', 'scope' => 'Stain the fence.', 'workingDays' => '1', 'minimumCrew' => '2'], $this->pat);
    $packages->setPayout($this->project, $second->id, '400', null, $this->pat);
    $window = $packages->proposeWindow($this->project, $second->id, '2026-11-20', '2026-11-20', $this->pat);

    Livewire::actingAs($this->pat)->test('pages::projects.work', ['project' => $this->project])
        ->call('openAward', $second->id)->set('awardSubcontractorId', (string) $crew->id)
        ->assertSeeHtml('data-test="award-overlap"');
    app(AwardWorkPackage::class)->award($this->project, $second->id, $crew->id, $window->id, 'Rosa Alvarez', 'phone', '2026-10-14', $this->pat);
    $packages->confirmWindow($this->project, $this->first->id, 'Pat Customer', 'phone', '2026-10-14', $this->pat);
    $packages->confirmWindow($this->project, $window->id, 'Pat Customer', 'phone', '2026-10-14', $this->pat);

    $filters = ['view' => 'week', 'from' => '2026-11-16', 'crew' => $crew->id];
    Livewire::actingAs($this->pat)->withQueryParams($filters)->test('pages::production.schedule')
        ->assertSee('Crew overlap')->assertSee('Fence')->assertSeeHtml('draggable="true"')
        ->set('status', 'unassigned')->assertDontSee('Fence')
        ->set('status', 'waiting')->assertSee('Fence')
        ->set('crewId', 999999)->assertDontSee('Fence')
        ->set('crewId', null)->set('show', 'month')->assertSee('November 2026')->assertSee('Crew overlap')
        ->call('move', 1)->assertSee('December 2026')->assertDontSee('Fence');

    $this->get(route('customers.journey', [
        'account' => $this->project->account_id, 'project' => $this->project, 'stage' => 'production',
        'queue' => 'schedule', 'queue_location' => $this->lakeview->id, 'queue_week' => '2026-11-16',
        'queue_view' => 'week', 'queue_crew' => $crew->id, 'reschedule_package' => $second->id, 'new_start' => '2026-11-24',
    ]))->assertOk()->assertSeeHtml('wire:init="openReschedule('.$second->id.", '2026-11-24')")
        ->assertSee(route('production.schedule', ['location' => $this->lakeview->id, 'from' => '2026-11-16', 'view' => 'week', 'crew' => $crew->id]));
    Livewire::actingAs($this->pat)->test('pages::projects.work', ['project' => $this->project])
        ->call('openReschedule', $second->id, '2026-11-19')->assertSeeHtml('data-test="reschedule-overlap"')
        ->set('scheduleFirstDay', '2026-11-24')->assertSet('scheduleLastDay', '2026-11-24')
        ->assertDontSeeHtml('data-test="reschedule-overlap"')
        ->call('reschedule')->assertHasErrors('rescheduleReason')
        ->set('rescheduleReason', 'Rain forecast.')->call('reschedule')->assertHasErrors('confirmationMethod');
    expect($second->fresh()->scheduled_first_day->toDateString())->toBe('2026-11-20');
});

test('my jobs today opens only assigned field work with the correct package links and no payout', function () {
    workOrderAwarded($this);
    app(ChangeWorkPackages::class)->confirmWindow($this->project, $this->first->id, 'Pat Customer', 'phone', '2026-10-14', $this->pat);
    workOrderColorsApproved($this);
    $this->travelTo('2026-11-16 16:00:00');
    app(RecordWork::class)->start($this->project, $this->package->id, '2026-11-16', $this->pat);

    $day = Livewire::actingAs($this->pat)->test('pages::production.schedule')
        ->call('today')->assertSee('All four sides, two coats.')->assertSee('Directions in Google Maps')
        ->assertSee('daily_update='.$this->package->id)->assertSee('#work-photos-'.$this->package->id)
        ->assertSee(route('projects.work-order', [$this->project, $this->package]))
        ->assertDontSee('Reschedule')->assertDontSee('$4,250');
    app(LogDailyWorkUpdate::class)->handle($this->project, $this->package->id, 'Trim done.', 'Need paint.', null, $this->pat);
    $day->set('status', 'active')->assertSee('1 open blocker')->assertDontSee('Need paint.')->assertDontSee('Log daily update')
        ->set('status', 'finished')->assertDontSee('All four sides, two coats.');

    Livewire::actingAs($this->manager)->test('pages::production.schedule')->call('today')
        ->assertDontSee('All four sides, two coats.')->set('mine', false)->assertSee('All four sides, two coats.');
});

test('Home links to the ready crew order until its current delivery is recorded', function () {
    workOrderAwarded($this);
    $this->actingAs($this->pat);
    $home = fn () => $this->get(route('dashboard'))->assertOk();
    $workOrder = route('projects.work-order', [$this->project, $this->package, 'via' => 'journey', 'queue' => 'home']);
    app(ChangeWorkPackages::class)->confirmWindow($this->project, $this->first->id, 'Pat Customer', 'phone', '2026-10-14', $this->pat);

    $home()->assertSee('Crew starts Mon, Nov 16')->assertDontSee($workOrder);
    workOrderColorsApproved($this);
    $home()->assertSee('Review and send crew work order')->assertSee($workOrder)->assertDontSee('Confirm crew started');
    $this->get($workOrder)->assertOk()->assertSee('All four sides, two coats.')->assertSee('Not sent yet.')
        ->assertSee(route('customers.journey', ['account' => $this->project->account_id, 'project' => $this->project->id, 'stage' => 'production', 'queue' => 'home']).'#work-package-'.$this->package->id);

    workOrderSent($this);
    $home()->assertDontSee($workOrder)->assertSee('Crew starts Mon, Nov 16');
    app(ChangeWorkPackages::class)->changePackage($this->project, $this->package->id, [
        'name' => 'Whole exterior', 'scope' => 'All four sides, including railings.', 'workingDays' => '5', 'minimumCrew' => '3', 'revisionReason' => 'The railings were added.',
    ], $this->pat);
    $acceptance = route('customers.journey', ['account' => $this->project->account_id, 'project' => $this->project->id, 'stage' => 'production', 'queue' => 'home']).'#crew-acceptance-'.$this->package->id;
    $home()->assertSee('Get crew acceptance for revised scope')->assertSee($acceptance)->assertDontSee($workOrder)->assertDontSee('Confirm crew started');
    $this->get($acceptance)->assertOk()->assertSeeHtml('id="crew-acceptance-'.$this->package->id.'"')
        ->assertSee('They accepted the revised work')->assertSee('The railings were added.');
    app(AwardWorkPackage::class)->acceptAgain($this->project, $this->package->id, 'Rosa Alvarez', 'phone', '2026-10-14', $this->pat);
    $home()->assertSee('Send revised work order')->assertSee($workOrder)->assertDontSee($acceptance)->assertDontSee('Confirm crew started');
    $this->get($workOrder)->assertOk()->assertSee('Revision 1')->assertSee('All four sides, including railings.');
    workOrderSent($this);
    $home()->assertDontSee($workOrder)->assertSee('Crew starts Mon, Nov 16');
});

test('Home selects the unsent package even when an earlier package was sent and still allows actual field start', function () {
    $crew = workOrderAwarded($this);
    $packages = app(ChangeWorkPackages::class);
    $second = $packages->addPackage($this->project, ['name' => 'Fence', 'scope' => 'Stain the fence.', 'workingDays' => '1', 'minimumCrew' => '2'], $this->pat);
    $packages->setPayout($this->project, $second->id, '400', null, $this->pat);
    $window = $packages->proposeWindow($this->project, $second->id, '2026-11-23', '2026-11-23', $this->pat);
    app(AwardWorkPackage::class)->award($this->project, $second->id, $crew->id, $window->id, 'Rosa Alvarez', 'phone', '2026-10-14', $this->pat);
    $packages->confirmWindow($this->project, $this->first->id, 'Pat Customer', 'phone', '2026-10-14', $this->pat);
    $packages->confirmWindow($this->project, $window->id, 'Pat Customer', 'phone', '2026-10-14', $this->pat);
    workOrderColorsApproved($this);
    workOrderSent($this);

    $orderUrl = fn (WorkPackage $package): string => route('projects.work-order', [$this->project, $package, 'via' => 'journey', 'queue' => 'home']);
    $this->actingAs($this->pat)->get(route('dashboard'))->assertOk()->assertSee($orderUrl($second))->assertDontSee($orderUrl($this->package));
    $this->get(route('customers.journey', ['account' => $this->project->account_id, 'project' => $this->project, 'stage' => 'production', 'queue' => 'home']))
        ->assertOk()->assertSeeHtmlInOrder([
            'href="#project-step-work"', 'id="project-step-work"',
            'href="#work-package-'.$this->package->id.'"', 'Package 1 · Whole exterior', 'href="#work-progress-'.$this->package->id.'"', 'href="'.e($orderUrl($this->package)).'"',
            'href="#work-package-'.$second->id.'"', 'Package 2 · Fence', 'href="#work-progress-'.$second->id.'"', 'href="'.e($orderUrl($second)).'"',
            'id="work-progress-'.$this->package->id.'"', 'id="work-progress-'.$second->id.'"',
        ]);
    app(RecordWork::class)->start($this->project, $second->id, '2026-10-14', $this->pat);
    $this->get(route('dashboard'))->assertOk()->assertSee('Log daily update')->assertDontSee('Review and send crew work order');

    $packages->changePackage($this->project, $second->id, [
        'name' => 'Fence', 'scope' => 'Stain both sides of the fence.', 'workingDays' => '1', 'minimumCrew' => '2', 'revisionReason' => 'The back face was added.',
    ], $this->pat);
    $this->get(route('dashboard'))->assertSee('Get crew acceptance for revised scope')->assertSee('#crew-acceptance-'.$second->id)
        ->assertDontSee('#crew-acceptance-'.$this->package->id)->assertDontSee('Log daily update');
    app(AwardWorkPackage::class)->acceptAgain($this->project, $second->id, 'Rosa Alvarez', 'phone', '2026-10-14', $this->pat);
    $this->get(route('dashboard'))->assertSee('Send revised work order')->assertSee($orderUrl($second))->assertDontSee($orderUrl($this->package));
    app(SendWorkOrder::class)->handle($this->project, $second->id, 'email', '2026-10-14', $this->pat);
    $this->get(route('dashboard'))->assertSee('Log daily update')->assertDontSee('Send revised work order');
});

test('a scheduled crew becomes due at local midnight and stays due until its actual start is recorded', function () {
    $this->lakeview->update(['timezone' => 'America/Los_Angeles']);
    workOrderAwarded($this);
    $work = app(ChangeWorkPackages::class);
    $work->confirmWindow($this->project, $this->first->id, 'Pat Customer', 'phone', '2026-10-14', $this->pat);
    $work->reschedule($this->project, $this->package->id, '2026-11-23', '2026-11-27', 'The homeowner requested the later week.', 'Pat Customer', 'phone', '2026-10-14', $this->pat);
    workOrderColorsApproved($this);
    workOrderSent($this);
    $this->actingAs($this->pat);
    $home = fn () => $this->get(route('dashboard'));
    $journey = route('customers.journey', ['account' => $this->project->account_id, 'project' => $this->project->id, 'stage' => 'production', 'queue' => 'home']);

    $this->travelTo(CarbonImmutable::parse('2026-11-23 07:59:59', 'UTC'));
    $home()->assertSee('Crew starts Mon, Nov 23')->assertSee($journey.'#work-schedule-'.$this->package->id)->assertDontSee('Confirm crew started');
    $this->travel(1)->second();
    $home()->assertSee('Confirm crew started')->assertSee($journey.'#crew-start-'.$this->package->id)->assertDontSee('Crew starts Mon, Nov 23');
    $this->get($journey)->assertSeeHtml('id="crew-start-'.$this->package->id.'"');

    $this->travel(1)->day();
    $home()->assertSee('Confirm crew started');
    app(RecordWork::class)->start($this->project, $this->package->id, '2026-11-23', $this->pat);
    $daily = route('customers.journey', ['account' => $this->project->account_id, 'project' => $this->project->id, 'stage' => 'production', 'daily_update' => $this->package->id, 'queue' => 'home']);
    $home()->assertSee('Log daily update')->assertSee($daily.'#work-progress-'.$this->package->id)->assertDontSee('Confirm crew started');
});

test('a due crew is confirmed before routine progress or a future crew order, after its own order is sent', function () {
    $crew = workOrderAwarded($this);
    $work = app(ChangeWorkPackages::class);
    $fence = $work->addPackage($this->project, ['name' => 'Fence', 'scope' => 'Stain the fence.', 'workingDays' => '1', 'minimumCrew' => '2'], $this->pat);
    $work->setPayout($this->project, $fence->id, '400', null, $this->pat);
    $window = $work->proposeWindow($this->project, $fence->id, '2026-11-23', '2026-11-23', $this->pat);
    app(AwardWorkPackage::class)->award($this->project, $fence->id, $crew->id, $window->id, 'Rosa Alvarez', 'phone', '2026-10-14', $this->pat);
    $work->confirmWindow($this->project, $this->first->id, 'Pat Customer', 'phone', '2026-10-14', $this->pat);
    $work->confirmWindow($this->project, $window->id, 'Pat Customer', 'phone', '2026-10-14', $this->pat);
    workOrderColorsApproved($this);
    workOrderSent($this);
    $step = fn () => JobJourneyStep::for($this->project->fresh(), $this->pat);

    $this->travelTo('2026-11-16 15:00:00');
    expect($step()['url'])->toEndWith('#crew-start-'.$this->package->id);
    app(RecordWork::class)->start($this->project, $this->package->id, '2026-11-16', $this->pat);
    expect($step()['url'])->toEndWith('#work-progress-'.$this->package->id);
    $this->travelTo('2026-11-23 15:00:00');
    expect($step()['action'])->toBe('Review and send crew work order');
    app(SendWorkOrder::class)->handle($this->project, $fence->id, 'email', '2026-11-23', $this->pat);
    expect($step()['url'])->toEndWith('#crew-start-'.$fence->id);
});

test('Home resolves outstanding revision acceptance and color approval before offering delivery', function () {
    workOrderAwarded($this);
    app(ChangeWorkPackages::class)->setPayout($this->project, $this->package->id, '4300', 'Extra setup time.', $this->pat);
    $this->actingAs($this->pat)->get(route('dashboard'))->assertSee('Get crew acceptance for revised payout');
    app(AwardWorkPackage::class)->acceptAgain($this->project, $this->package->id, 'Rosa Alvarez', 'phone', '2026-10-14', $this->pat);

    $colors = route('customers.journey', ['account' => $this->project->account_id, 'project' => $this->project->id, 'stage' => 'production', 'work_order' => $this->package->id, 'queue' => 'home']).'#project-step-colors';
    $this->get(route('dashboard'))->assertSee('Review colors for revised work order')->assertSee($colors)->assertDontSee('Send revised work order');
    workOrderColorsApproved($this);
    $this->get(route('dashboard'))->assertSee('Send revised work order');
});

/*
|--------------------------------------------------------------------------
| What it says
|--------------------------------------------------------------------------
*/

test('work not given out has no work order; given out, it has the days, the payout and no deduction', function () {
    expect(workOrderOf($this))->toBeNull();

    workOrderAwarded($this);
    $order = workOrderOf($this);

    expect([$order->firstDay->toDateString(), $order->lastDay->toDateString(), $order->payoutCents, $order->deductionCents])->toBe(['2026-11-16', '2026-11-20', 425000, 0]);
    expect($order->hasDeduction())->toBeFalse();
    expect($order->lastSent)->toBeNull();
});

test('it cannot be sent until the customer approves the colors', function () {
    workOrderAwarded($this);

    expect(workOrderOf($this)->missing())->toBe(['the customer\'s approval of the colors']);
    expect(fn () => workOrderSent($this))->toThrow(ValidationException::class, 'It cannot be sent yet. It still needs the customer\'s approval of the colors.');

    workOrderColorsApproved($this);

    expect(workOrderOf($this)->canBeSent())->toBeTrue();
});

test('a subcontractor using Banana\'s coverage has the rate in force on the work\'s first day taken off', function () {
    workOrderAwarded($this, usesBananaCoverage: true);
    $order = workOrderOf($this);

    expect($order->rate->percent())->toBe('10%');
    expect([$order->deductionCents, $order->payoutAfterDeduction()])->toBe([42500, 382500]);

    // A new rate from 20 November does not reach work that starts on the 16th.
    app(ChangeInsuranceDeduction::class)->handle('7.5', '2026-11-20', $this->owner);

    expect(workOrderOf($this)->rate->percent())->toBe('10%');
    expect(InsuranceDeductionRate::inForceOn(CarbonImmutable::parse('2026-11-23'))->percent())->toBe('7.5%');
});

test('the dates are the confirmed ones once the customer confirms', function () {
    workOrderAwarded($this);
    app(ChangeWorkPackages::class)->confirmWindow($this->project, $this->first->id, 'Pat Customer', 'phone', '2026-10-14', $this->pat);
    app(ChangeWorkPackages::class)->reschedule($this->project, $this->package->id, '2026-11-30', '2026-12-04', 'Rain.', 'Pat Customer', 'phone', '2026-10-14', $this->pat);

    $order = workOrderOf($this);

    expect([$order->firstDay->toDateString(), $order->lastDay->toDateString()])->toBe(['2026-11-30', '2026-12-04']);
});

test('Production names the arrival window and crew contact on the awarded first-day copy', function () {
    workOrderAwarded($this);
    $page = Livewire::actingAs($this->pat)->test('pages::projects.work-order', ['project' => $this->project, 'workPackage' => $this->package])
        ->assertSee('Time not confirmed')->assertSee('Contact not confirmed')->call('openArrival')
        ->set('arrivalFrom', '08:15')->set('arrivalUntil', '09:00')
        ->set('arrivalName', 'Pat Field Coordinator')->set('arrivalPhone', '5055550114 ext 2')
        ->call('saveArrival')->assertHasNoErrors()
        ->assertSee('8:15 AM – 9:00 AM (site local time)')->assertSee('Call Pat Field Coordinator at (505) 555-0114 ext. 2.')
        ->assertDontSee('Contact not confirmed');
    expect($this->package->fresh()->arrival_until)->toBe('09:00');
    $event = AuditEvent::query()->where('action', AuditAction::ProjectCrewArrivalChanged)->sole();
    expect($event->actor_id)->toBe($this->pat->id)
        ->and($event->values_after['package_id'])->toBe($this->package->id);
    $page->call('openArrival')->assertSet('arrivalFrom', '08:15')->assertSet('arrivalPhone', '(505) 555-0114 ext. 2')
        ->set('arrivalFrom', '')->set('arrivalUntil', '')->call('saveArrival')
        ->assertHasNoErrors()->assertSee('Time not confirmed')->assertSee('Call Pat Field Coordinator');
});

test('invalid or incomplete arrival instructions do not change the work order', function () {
    workOrderAwarded($this);
    $page = Livewire::actingAs($this->pat)->test('pages::projects.work-order', ['project' => $this->project, 'workPackage' => $this->package]);
    $page->set('arrivalFrom', '11:00')->set('arrivalUntil', '08:00')->set('arrivalPhone', '5055550114')
        ->call('saveArrival')->assertHasErrors(['arrivalUntil', 'arrivalName']);
    $page->set('arrivalUntil', '')->set('arrivalName', 'Crew contact')->set('arrivalPhone', 'not a phone')
        ->call('saveArrival')->assertHasErrors('arrivalUntil');
    $page->set('arrivalUntil', '11:30')->call('saveArrival')->assertHasErrors('arrivalPhone');
    expect($this->package->fresh()->arrival_from)->toBeNull();
    expect(AuditEvent::query()->where('action', AuditAction::ProjectCrewArrivalChanged)->exists())->toBeFalse();
});

test('arrival changes require an award on the selected job and Production authority', function () {
    $set = fn (Project $project, User $actor) => app(SetCrewArrival::class)->handle($project, $this->package->id, '08:00', '09:00', 'Desk', '5055550140', $actor);
    expect(fn () => $set($this->project, $this->pat))->toThrow(ValidationException::class);
    workOrderAwarded($this);
    expect(fn () => $set($this->project, $this->finance))->toThrow(AuthorizationException::class);
    $other = soldProject($this->lakeview, $this->sam);
    completeHandoff($other, $this->sam);
    app(TakeProject::class)->handle($other, $this->pat);
    expect(fn () => $set($other, $this->pat))->toThrow(ModelNotFoundException::class);
    app(ChangeWorkPackages::class)->confirmWindow($this->project, $this->first->id, 'Pat Customer', 'phone', '2026-10-14', $this->pat);
    $this->travelTo('2026-11-20 15:00:00');
    app(RecordWork::class)->start($this->project, $this->package->id, '2026-11-16', $this->pat);
    app(RecordWork::class)->finish($this->project, $this->package->id, '2026-11-20', $this->pat);
    expect(fn () => $set($this->project, $this->pat))->toThrow(ValidationException::class);
    expect($this->package->fresh()->arrival_contact_phone)->toBeNull();
});

/*
|--------------------------------------------------------------------------
| Sending it
|--------------------------------------------------------------------------
*/

test('sending it keeps what it said, and is in the customer\'s Activity without the payout', function () {
    workOrderAwarded($this, usesBananaCoverage: true);
    workOrderColorsApproved($this);

    $sent = workOrderSent($this);

    expect($sent->only(['payout_cents', 'deduction_cents', 'deduction_basis_points', 'sent_by', 'sent_by_name']))->toBe([
        'payout_cents' => 425000, 'deduction_cents' => 42500, 'deduction_basis_points' => 1000, 'sent_by' => $this->pat->id, 'sent_by_name' => 'Pat Production',
    ]);
    expect([$sent->sent_on->toDateString(), $sent->first_day->toDateString(), $sent->last_day->toDateString()])->toBe(['2026-10-14', '2026-11-16', '2026-11-20']);

    $event = AuditEvent::query()->where('action', AuditAction::ProjectWorkOrderSent)->sole();

    expect($event->values_after)->toEqual(['package' => 'Whole exterior', 'subcontractor' => 'Sandia Brush Co.', 'crew_copy_number' => 1, 'first_day' => '2026-11-16', 'last_day' => '2026-11-20', 'method' => 'email', 'sent_on' => '2026-10-14']);
    expect(CustomerActivity::label(AuditAction::ProjectWorkOrderSent))->toBe('Work order sent');

    // What was sent is kept as it was.
    expect(fn () => $sent->forceFill(['payout_cents' => 1])->save())->toThrow(LogicException::class);
    expect(fn () => $sent->delete())->toThrow(LogicException::class);
});

test('a changed payout must be accepted again before it is sent, and marks the sent one as changed', function () {
    workOrderAwarded($this);
    workOrderColorsApproved($this);
    workOrderSent($this);

    expect(workOrderOf($this)->changedSinceSent())->toBeFalse();

    app(ChangeWorkPackages::class)->setPayout($this->project, $this->package->id, '4600', 'Extra trim.', $this->pat);

    expect(workOrderOf($this)->changedSinceSent())->toBeTrue();
    expect(workOrderOf($this)->missing())->toBe(['their acceptance of the payout it has now']);

    app(AwardWorkPackage::class)->acceptAgain($this->project, $this->package->id, 'Rosa Alvarez', 'text', '2026-10-14', $this->pat);
    workOrderSent($this);

    expect(workOrderOf($this)->changedSinceSent())->toBeFalse();
    expect(WorkOrderSent::query()->count())->toBe(2);
});

test('an open delivery form cannot mark a scope-only revision sent until the subcontractor accepts it', function () {
    workOrderAwarded($this);
    workOrderColorsApproved($this);
    $original = workOrderSent($this);
    $stale = Livewire::actingAs($this->pat)->test('pages::projects.work-order', ['project' => $this->project, 'workPackage' => $this->package])
        ->assertSee('Original')->call('openSent')->set('workOrderMethod', 'phone');

    $scope = 'All four sides and the railings, two coats.';
    app(ChangeWorkPackages::class)->changePackage($this->project, $this->package->id, [
        'name' => 'Whole exterior', 'scope' => $scope, 'workingDays' => '5', 'minimumCrew' => '3', 'revisionReason' => 'Added the railings.',
    ], $this->pat);

    $stale->call('saveSent')->assertHasErrors(['workOrder'])
        ->assertSee('Revision 1')
        ->assertSee('the subcontractor’s acceptance of the revised scope')
        ->assertSee('Go to package to record acceptance');
    expect(WorkOrderSent::query()->sole()->is($original))->toBeTrue()
        ->and(AuditEvent::query()->where('action', AuditAction::ProjectWorkOrderSent)->count())->toBe(1);

    $accepted = app(AwardWorkPackage::class)->acceptAgain($this->project, $this->package->id, 'Rosa Alvarez', 'phone', '2026-10-14', $this->pat);
    $stale->call('openSent')->set('workOrderMethod', 'phone')->call('saveSent')->assertHasNoErrors()
        ->assertSee('Revision 1')->assertDontSee('Go to package to record acceptance');
    $resent = WorkOrderSent::query()->whereKeyNot($original->id)->sole();
    expect([$resent->work_package_award_id, $resent->scope, $resent->payout_cents])->toBe([$accepted->id, $scope, $original->payout_cents])
        ->and(AuditEvent::query()->where('action', AuditAction::ProjectWorkOrderSent)->count())->toBe(2);
});

test('what cannot be recorded as sent is refused', function () {
    expect(fn () => workOrderSent($this))->toThrow(ValidationException::class, 'This work is not given to a subcontractor.');

    workOrderAwarded($this);
    workOrderColorsApproved($this);

    expect(fn () => app(SendWorkOrder::class)->handle($this->project, $this->package->id, '', '2026-10-14', $this->pat))->toThrow(ValidationException::class, 'Choose how it was sent.');
    expect(fn () => app(SendWorkOrder::class)->handle($this->project, $this->package->id, 'email', '2026-10-15', $this->pat))->toThrow(ValidationException::class, 'The day it was sent cannot be in the future.');
    expect(WorkOrderSent::query()->count())->toBe(0);
});

test('who may record a work order as sent', function (Closure $person, bool $may) {
    workOrderAwarded($this);
    workOrderColorsApproved($this);
    $person = $person($this);

    if ($may) {
        expect(workOrderSent($this, $person)->exists)->toBeTrue();

        return;
    }

    expect(fn () => workOrderSent($this, $person))->toThrow(AuthorizationException::class);
})->with([
    'its Production Manager' => [fn ($test) => $test->pat, true],
    'a Location Manager there' => [fn ($test) => $test->manager, true],
    'Finance' => [fn ($test) => $test->finance, false],
    'the salesperson' => [fn ($test) => $test->sam, false],
]);

/*
|--------------------------------------------------------------------------
| The deduction rate
|--------------------------------------------------------------------------
*/

test('the deduction rate starts at 10% and is changed from a day on, on Settings > Subcontractor Insurance, by whoever manages Locations', function () {
    expect(InsuranceDeductionRate::inForceOn(now())->percent())->toBe('10%');

    $rate = app(ChangeInsuranceDeduction::class)->handle('12', '2026-11-01', $this->owner);

    expect($rate->only(['basis_points', 'set_by']))->toBe(['basis_points' => 1200, 'set_by' => $this->owner->id]);
    expect(AuditEvent::query()->where('action', AuditAction::InsuranceDeductionChanged)->sole()->values_after)->toEqual(['basis_points' => 1200, 'effective_on' => '2026-11-01']);

    expect(fn () => app(ChangeInsuranceDeduction::class)->handle('8', '2026-10-13', $this->owner))->toThrow(ValidationException::class, 'A new rate cannot take effect in the past.');
    expect(fn () => app(ChangeInsuranceDeduction::class)->handle('60', '2026-11-01', $this->owner))->toThrow(ValidationException::class, 'Give the rate as a percent from 0 to 50, like 10 or 7.5.');
    expect(fn () => app(ChangeInsuranceDeduction::class)->handle('8', '2026-11-01', $this->manager))->toThrow(AuthorizationException::class);
    expect(fn () => $rate->forceFill(['basis_points' => 1])->save())->toThrow(LogicException::class);

    $this->actingAs($this->owner)->get(route('settings.subcontractor_insurance'))->assertOk()->assertSee('Now 10% of payout.');
    $this->actingAs($this->owner)->get(route('settings.locations'))->assertOk()->assertDontSeeHtml('data-test="insurance-deduction"');
    $this->actingAs($this->manager)->get(route('settings.subcontractor_insurance'))->assertForbidden();

    Livewire::actingAs($this->owner)->test('pages::settings.subcontractor-insurance')
        ->assertSee('Now 10% of payout.')
        ->assertSee('12% from Nov 1, 2026')
        ->set('deductionPercent', '9')
        ->set('deductionEffectiveOn', '2027-01-01')
        ->call('saveDeduction')
        ->assertHasNoErrors()
        ->assertSee('9% from Jan 1, 2027');
});

/*
|--------------------------------------------------------------------------
| The page
|--------------------------------------------------------------------------
*/

test('the work order page shows where, when, the work, the colors and the pay, and records it as sent', function () {
    workOrderAwarded($this, usesBananaCoverage: true);

    $page = Livewire::actingAs($this->pat)->test('pages::projects.work-order', ['project' => $this->project, 'workPackage' => $this->package])
        ->assertSee('Whole exterior')
        ->assertSee('Sandia Brush Co.')
        ->assertSee($this->project->property->address)
        ->assertSee('Access: Gate code 4411. Dog in the yard.')
        ->assertSee('Mon, Nov 16 – Fri, Nov 20, 2026')
        ->assertSee('All four sides, two coats.')
        ->assertSee('The colors are not approved by the customer yet.')
        ->assertSee(route('customers.journey', ['account' => $this->project->account_id, 'project' => $this->project, 'stage' => 'production', 'work_order' => $this->package->id]).'#project-step-colors')
        ->assertSee('$4,250')
        ->assertSee('Insurance deduction: Banana\'s coverage, 10%')
        ->assertSee('$3,825')
        ->assertSee('Not sent yet.')
        ->assertSeeHtml('data-test="work-order-missing"');

    workOrderColorsApproved($this);

    Livewire::actingAs($this->pat)->test('pages::projects.work-order', ['project' => $this->project->fresh(), 'workPackage' => $this->package])
        ->assertSeeHtml('Exterior &middot; Siding</strong>')
        ->assertSee('Repose Gray (SW 7015)')
        ->assertSee('View approved colors')
        ->assertSee(route('customers.journey', ['account' => $this->project->account_id, 'project' => $this->project, 'stage' => 'production', 'work_order' => $this->package->id]).'#project-step-colors')
        ->call('openSent')
        ->call('saveSent')
        ->assertHasErrors(['workOrderMethod'])
        ->set('workOrderMethod', 'email')
        ->call('saveSent')
        ->assertHasNoErrors()
        ->assertSee('Sent by email on Oct 14, 2026 by Pat Production.');
});

test('color approval returns to the originating crew order on the selected customer job', function () {
    workOrderAwarded($this);
    $queue = ['queue' => 'home'];
    $source = ['project' => $this->project, 'workPackage' => $this->package, 'via' => 'journey', ...$queue];
    $colors = ['account' => $this->project->account_id, 'project' => $this->project->id, 'stage' => 'production', ...$queue, 'work_order' => $this->package->id];
    $this->actingAs($this->pat)->get(route('projects.work-order', $source))
        ->assertOk()->assertSee(route('customers.journey', $colors).'#project-step-colors');
    $this->get(route('customers.journey', $colors))->assertOk()->assertSee('Return to crew work order')->assertSee(route('projects.work-order', $source));

    app(ChangeColorSpecification::class)->addLine($this->project, [
        'area' => 'Exterior', 'surface' => 'Siding', 'manufacturer' => 'Sherwin-Williams', 'colorName' => 'Repose Gray',
        'colorCode' => 'SW 7015', 'sheen' => 'satin', 'product' => 'Duration', 'note' => '',
    ], $this->pat);
    $page = Livewire::actingAs($this->pat)->withQueryParams($colors)->test('pages::projects.colors', ['project' => $this->project, 'journeyAccountId' => $this->project->account_id])
        ->call('openApproval')->set('approvedBy', 'Pat Customer')->set('approvalMethod', 'phone')->call('saveApproval')
        ->assertHasNoErrors()->assertSee('Return to crew work order')->assertSee(route('projects.work-order', $source));
    app(AwardWorkPackage::class)->takeBack($this->project, $this->package->id, 'customer_or_banana', 'Scheduling changed.', $this->pat);
    $page->call('$refresh')->assertDontSee('Return to crew work order');
    $this->get(route('customers.journey', $colors))->assertOk()->assertDontSeeHtml('data-test="open-work-order"');
});

test('the Colors page only offers a return for an authorized work order on this job', function () {
    workOrderAwarded($this);
    $context = ['work_order' => $this->package->id];
    $this->actingAs($this->pat)->get(route('projects.show', $this->project))->assertOk()->assertDontSee('Return to crew work order');
    $this->get(route('projects.show', ['project' => $this->project, ...$context]))->assertOk()->assertSee('Return to crew work order')
        ->assertSee(route('projects.work-order', [$this->project, $this->package]));
    $this->actingAs($this->sam)->get(route('projects.show', ['project' => $this->project, ...$context]))->assertOk()->assertDontSee('Return to crew work order');

    $other = soldProject($this->lakeview, $this->sam);
    completeHandoff($other, $this->sam);
    app(TakeProject::class)->handle($other, $this->pat);
    Livewire::actingAs($this->pat)->withQueryParams($context)->test('pages::projects.colors', ['project' => $other])
        ->assertDontSee('Return to crew work order');
});

test('the page needs payouts: finance reads it, the salesperson cannot open it', function () {
    workOrderAwarded($this);

    $production = route('customers.journey', ['account' => $this->project->account_id, 'project' => $this->project, 'stage' => 'production']);
    $this->actingAs($this->pat)->get($production)->assertOk()->assertSeeHtml('data-test="open-work-order"')
        ->assertDontSeeHtml('href="#work-progress-'.$this->package->id.'"');
    $this->actingAs($this->sam)->get($production)->assertOk()->assertSee('Crew assignment')->assertDontSeeHtml('data-test="open-work-order"');

    $this->actingAs($this->finance)->get(route('projects.work-order', [$this->project, $this->package]))->assertOk()->assertSee('$4,250');
    Livewire::actingAs($this->finance)->test('pages::projects.work-order', ['project' => $this->project, 'workPackage' => $this->package])
        ->assertDontSeeHtml('data-test="record-work-order-sent"')
        ->call('openSent')
        ->assertForbidden();

    $this->actingAs($this->sam)->get(route('projects.work-order', [$this->project, $this->package]))->assertForbidden();

    // A package of another job is not found under this one.
    $other = soldProject($this->lakeview, $this->sam);
    $this->actingAs($this->pat)->get(route('projects.work-order', [$other, $this->package]))->assertNotFound();
});

test('download is a private branded PDF of the awarded crew order and never records delivery', function () {
    workOrderAwarded($this);
    workOrderColorsApproved($this);

    $response = $this->actingAs($this->pat)->get(route('projects.work-order.pdf', [$this->project, $this->package]));

    $response->assertOk()->assertHeader('Content-Type', 'application/pdf')
        ->assertDownload('banana-work-order-'.$this->project->id.'-'.$this->package->id.'-copy-1-original.pdf');
    expect($response->headers->hasCacheControlDirective('private'))->toBeTrue()
        ->and($response->headers->hasCacheControlDirective('no-store'))->toBeTrue()
        ->and($response->getContent())->toStartWith('%PDF-')->toContain('/Subtype /Image');
    $this->assertDatabaseCount('work_orders_sent', 0);
});

test('the issued number and local time survive reprints and resending until the work dates change', function () {
    $this->lakeview->update(['timezone' => 'America/Los_Angeles']);
    workOrderAwarded($this);
    workOrderColorsApproved($this);
    $work = app(ChangeWorkPackages::class);
    $work->confirmWindow($this->project, $this->first->id, 'Pat Customer', 'phone', '2026-10-14', $this->pat);
    $this->travelTo(CarbonImmutable::parse('2026-10-14 15:00:00', 'UTC'));
    $page = route('projects.work-order', [$this->project, $this->package]);
    $pdf = route('projects.work-order.pdf', [$this->project, $this->package]);
    $name = 'banana-work-order-'.$this->project->id.'-'.$this->package->id;

    $this->actingAs($this->pat)->get($page)->assertOk()
        ->assertSeeInOrder(['Staff workspace', 'Crew copy', 'Phone view', 'Delivery history', 'Site & crew', 'Scope & colors', 'Crew payout'])
        ->assertSee('No deliveries recorded for this package.')
        ->assertSee('Crew copy 1')->assertSee('Issued Oct 14, 2026 · 8:00 AM PDT');
    $this->travel(40)->minutes();
    expect(workOrderSent($this)->crew_copy_number)->toBe(1);
    $this->get($pdf)->assertDownload($name.'-copy-1-original.pdf');
    $this->get($page)->assertSee('Delivered crew copy 1')->assertSee('Issued Oct 14, 2026 · 8:00 AM PDT')
        ->assertSeeInOrder(['data-test="work-order-history"', 'Crew copy 1', 'Oct 14, 2026', 'Pat Production'], false);
    $work->reschedule($this->project, $this->package->id, '2026-11-23', '2026-11-27', 'Homeowner moved the week.', 'Pat Customer', 'phone', '2026-10-14', $this->pat);

    $this->get($pdf)->assertDownload($name.'-copy-2-original.pdf');
    $this->get($page)->assertSee('Crew copy 2')->assertSee('Issued Oct 14, 2026 · 8:40 AM PDT')->assertSee('Delivered crew copy 1')
        ->assertSee('Send the updated copy')->assertDontSee('acceptance of the revised scope');
    expect(workOrderSent($this)->crew_copy_number)->toBe(2);
});

test('changing a started crew’s arrival details requires delivery of the new copy without new scope acceptance', function () {
    workOrderAwarded($this);
    workOrderColorsApproved($this);
    app(ChangeWorkPackages::class)->confirmWindow($this->project, $this->first->id, 'Pat Customer', 'phone', '2026-10-14', $this->pat);
    workOrderSent($this);
    app(RecordWork::class)->start($this->project, $this->package->id, '2026-10-14', $this->pat);
    $page = Livewire::actingAs($this->pat)->test('pages::projects.work-order', ['project' => $this->project, 'workPackage' => $this->package])
        ->call('openSent')->set('workOrderMethod', 'phone');
    app(SetCrewArrival::class)->handle($this->project, $this->package->id, '08:00', '08:30', 'Pat Production', '202-555-0100', $this->pat);

    $page->call('saveSent')->assertHasErrors(['workOrder'])->assertSee('Crew copy 2');
    $this->assertDatabaseCount('work_orders_sent', 1);
    $home = fn () => $this->actingAs($this->pat)->get(route('dashboard'));
    $home()->assertSee('Send revised work order')->assertDontSee('Get crew acceptance');
    $page->call('openSent')->set('workOrderMethod', 'phone')->call('saveSent')->assertHasNoErrors()->assertSee('Delivered crew copy 2');
    $home()->assertDontSee('Send revised work order');
    Storage::fake('files');
    app(AddPhotos::class)->handle($this->package, 'progress', [UploadedFile::fake()->image('First coat.jpg')], $this->pat);
    $this->get(route('projects.work-order', [$this->project, $this->package]))->assertSee('Delivered crew copy 2')
        ->assertSee('Current crew copy 3 has no recorded delivery.');
    $home()->assertSee('Log daily update')->assertDontSee('Send revised work order');
});

test('the crew gets offline photos from this package only, with removed photos excluded', function () {
    Storage::fake('files');
    workOrderAwarded($this);
    $photos = app(AddPhotos::class);
    [$kept, $removed] = $photos->handle($this->package, 'before', [
        UploadedFile::fake()->image('Entry wall.jpg', 1400, 940),
        UploadedFile::fake()->image('Removed corner.png'),
    ], $this->pat);
    app(RemoveAttachment::class)->handle($removed, 'Wrong room.', 'managePhotos', $this->pat);
    $other = app(ChangeWorkPackages::class)->addPackage($this->project, [
        'name' => 'Fence', 'scope' => 'Stain the fence.', 'workingDays' => '1', 'minimumCrew' => '2',
    ], $this->pat);
    [$otherPhoto] = $photos->handle($other, 'before', [UploadedFile::fake()->image('Private fence.jpg')], $this->pat);

    $orderUrl = route('projects.work-order', [$this->project, $this->package]);
    $photoUrl = fn ($photo) => route('projects.work-order.photo', [$this->project, $this->package, $photo]);
    $this->actingAs($this->pat)->get($orderUrl)->assertOk()->assertSee('Add or remove work order photos')
        ->assertSee($kept->original_name)->assertSee($photoUrl($kept))->assertDontSee($removed->original_name)->assertDontSee('Private fence.jpg');
    $this->get($photoUrl($otherPhoto))->assertNotFound();
    $this->get($photoUrl($removed))->assertNotFound();
    $image = $this->get($photoUrl($kept))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    expect($image->headers->hasCacheControlDirective('no-store'))->toBeTrue();
    $embeddedPhoto = $image->getContent();
    expect(getimagesizefromstring($embeddedPhoto)[0])->toBeLessThan(1400);
    Storage::disk('files')->put($kept->path, 'not a readable image');
    $pdf = $this->get(route('projects.work-order.pdf', [$this->project, $this->package]))->assertOk()->getContent();
    expect($pdf)->toContain($embeddedPhoto)->not->toContain(route('attachments.open', $kept));
    $this->actingAs($this->finance)->get($orderUrl)->assertOk()->assertSee($kept->original_name)->assertDontSee('Add or remove work order photos');
    $this->actingAs($this->sam)->get($photoUrl($kept))->assertForbidden();
    $this->actingAs($this->pat);
    $this->travel(11)->minutes();
    $this->get($photoUrl($kept))->assertUnprocessable();
    $this->get($orderUrl)->assertOk()->assertSee('Image unavailable. Ask Production for a copy.');
    app(RemoveAttachment::class)->handle($kept, 'No longer applies.', 'managePhotos', $this->pat);
    $this->get($photoUrl($kept))->assertNotFound();
});

test('the crew work order includes the finished Sales handoff walkthrough on paper and as a digital link', function () {
    workOrderAwarded($this);
    $link = 'https://share.example.test/walkthrough/morgan?clip=2&view=crew';
    completeHandoff($this->project, $this->sam, ['companyCamUrl' => $link]);
    $this->actingAs($this->pat);
    $orderUrl = route('projects.work-order', [$this->project, $this->package]);

    $this->get($orderUrl)->assertOk()
        ->assertSee('src="data:image/svg+xml;base64,', false)
        ->assertSee('href="'.e($link).'"', false);
    $pdf = $this->get(route('projects.work-order.pdf', [$this->project, $this->package]))->assertOk();
    expect($pdf->getContent())->toContain('/URI ('.$link.')');

    completeHandoff($this->project, $this->sam, ['companyCamUrl' => '']);
    $this->get($orderUrl)->assertOk()->assertDontSee('data-test="work-order-walkthrough"', false)->assertDontSee($link)
        ->assertSee('Ask Sam Sales to add a shareable video or project link');
    $this->assertDatabaseCount('work_orders_sent', 0);
});

test('the subcontractor PDF identifies a revised scope as a draft until it is accepted', function () {
    workOrderAwarded($this);
    workOrderColorsApproved($this);
    app(ChangeWorkPackages::class)->changePackage($this->project, $this->package->id, [
        'name' => 'Whole exterior', 'scope' => 'Revised preparation for the same payout.', 'workingDays' => '5', 'minimumCrew' => '3',
        'revisionReason' => 'New crew instructions.',
    ], $this->pat);
    $url = route('projects.work-order.pdf', [$this->project, $this->package]);
    $name = 'banana-work-order-'.$this->project->id.'-'.$this->package->id;

    $this->actingAs($this->pat)->get($url)->assertDownload($name.'-copy-1-revision-1-draft.pdf');
    app(AwardWorkPackage::class)->acceptAgain($this->project, $this->package->id, 'Rosa Alvarez', 'phone', '2026-10-14', $this->pat);
    $this->get($url)->assertDownload($name.'-copy-2-revision-1.pdf');
    $this->assertDatabaseCount('work_orders_sent', 0);
});

test('only a viewer of payouts can download an awarded package belonging to this project', function () {
    workOrderAwarded($this);
    $url = route('projects.work-order.pdf', [$this->project, $this->package]);
    $other = soldProject($this->lakeview, $this->sam);

    $this->get($url)->assertRedirect(route('login'));
    $this->actingAs($this->sam)->get($url)->assertForbidden();
    $this->actingAs($this->finance)->get($url)->assertDownload();
    $this->actingAs($this->pat)->get(route('projects.work-order.pdf', [$other, $this->package]))->assertNotFound();

    app(AwardWorkPackage::class)->takeBack($this->project, $this->package->id, 'customer_or_banana', 'Scheduling changed.', $this->pat);
    $this->get($url)->assertNotFound();
});
