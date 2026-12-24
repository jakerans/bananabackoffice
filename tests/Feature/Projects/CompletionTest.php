<?php

use App\Actions\Projects\AwardWorkPackage;
use App\Actions\Projects\ChangeWorkPackages;
use App\Actions\Projects\CompleteProject;
use App\Actions\Projects\RecordWelcomeCall;
use App\Actions\Projects\RecordWork;
use App\Actions\Projects\SetProjectTimeframe;
use App\Actions\Projects\TakeProject;
use App\Actions\Subcontractors\ChangeSubcontractor;
use App\Actions\Subcontractors\RecordCompliance;
use App\Enums\AuditAction;
use App\Enums\ProjectProductionState;
use App\Enums\Role;
use App\Models\Attachment;
use App\Models\AuditEvent;
use App\Models\ComplianceRequirement;
use App\Models\Location;
use App\Models\ProjectCompletionStep;
use App\Models\PunchItem;
use App\Models\Subcontractor;
use App\Models\User;
use App\Support\Customers\CustomerActivity;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * The walkthrough and signoff, step 14b (docs/slice-14-work-and-closeout-plan.md;
 * product-architecture.md, 6.8; decision 155, questions 5 to 8).
 *
 * At Lakeview, Sandia Brush Co. painted the whole exterior of "Oak St" from
 * 16 to 20 November 2026. It is Monday 23 November; the work is complete.
 */

beforeEach(function () {
    $this->travelTo('2026-10-14 15:00:00');

    Storage::fake('files');

    $this->lakeview = Location::factory()->create(['name' => 'Lakeview']);
    $this->manager = User::factory()->withRoleAt(Role::LocationManager, $this->lakeview)->create(['name' => 'Morgan Manager']);
    $this->sam = User::factory()->withRoleAt(Role::SalesConsultant, $this->lakeview)->create(['name' => 'Sam Sales']);
    $this->pat = User::factory()->withRoleAt(Role::ProductionManager, $this->lakeview)->create(['name' => 'Pat Production']);
    $this->hal = User::factory()->withRoleAt(Role::ProductionManager, Location::factory()->create(['name' => 'Harbor']))->create(['name' => 'Hal Harbor']);

    $this->project = soldProject($this->lakeview, $this->sam, ['title' => 'Whole exterior — 1 Oak St']);
    completeHandoff($this->project, $this->sam);
    app(TakeProject::class)->handle($this->project, $this->pat);
    app(RecordWelcomeCall::class)->handle($this->project, '2026-10-14', null, $this->pat);
    app(SetProjectTimeframe::class)->handle($this->project, '2026-11-16', '2026-11-27', null, null, $this->pat);
    $this->package = app(ChangeWorkPackages::class)->addPackage($this->project, ['name' => 'Whole exterior', 'scope' => 'All four sides.', 'workingDays' => '5', 'minimumCrew' => '3'], $this->pat);
    app(ChangeWorkPackages::class)->setPayout($this->project, $this->package->id, '4250', null, $this->pat);
    $window = app(ChangeWorkPackages::class)->proposeWindow($this->project, $this->package->id, '2026-11-16', '2026-11-20', $this->pat);

    $this->sandia = app(ChangeSubcontractor::class)->add(['businessName' => 'Sandia Brush Co.', 'contactName' => 'Rosa Alvarez', 'phone' => '505-555-0142', 'locationIds' => [(string) $this->lakeview->id]], $this->pat);
    app(ChangeSubcontractor::class)->moveTo($this->sandia, 'active', null, $this->pat);
    foreach (ComplianceRequirement::query()->whereNotNull('base_key')->get() as $requirement) {
        app(RecordCompliance::class)->handle($this->sandia, $requirement->id, '2026-10-01', $requirement->expires ? '2027-09-30' : null, false, null, $this->pat);
    }

    app(AwardWorkPackage::class)->award($this->project, $this->package->id, $this->sandia->id, $window->id, 'Rosa Alvarez', 'phone', '2026-10-14', $this->pat);
    app(ChangeWorkPackages::class)->confirmWindow($this->project, $window->id, 'Pat Customer', 'phone', '2026-10-14', $this->pat);

    $this->travelTo('2026-11-16 14:00:00');
    app(RecordWork::class)->start($this->project, $this->package->id, '2026-11-16', $this->pat);
    $this->travelTo('2026-11-23 14:00:00');
    app(RecordWork::class)->finish($this->project, $this->package->id, '2026-11-20', $this->pat);
    $this->project = $this->project->fresh();
});

function inspected($test): ProjectCompletionStep
{
    return app(CompleteProject::class)->inspect($test->project, '2026-11-23', 'Pat Production', null, $test->pat);
}

function walkedThrough($test, ?int $subcontractorId = null): ProjectCompletionStep
{
    return app(CompleteProject::class)->walkthrough($test->project, '2026-11-23', $subcontractorId === null ? 'Pat Production' : 'Rosa Alvarez', $subcontractorId, null, $test->pat);
}

function signedSheet(string $name = 'Signed sheet.jpg'): UploadedFile
{
    return UploadedFile::fake()->image($name, 40, 30);
}

test('inspection, walkthrough, punch list and signoff, in that order, and the job is Signed off', function () {
    expect(fn () => walkedThrough($this))->toThrow(ValidationException::class, 'Record the internal inspection first.');

    $inspection = inspected($this);

    expect($inspection->only(['kind', 'person', 'recorded_by']))->toBe(['kind' => 'inspection', 'person' => 'Pat Production', 'recorded_by' => $this->pat->id]);
    expect(fn () => app(CompleteProject::class)->addPunchItem($this->project, 'Trim', 'banana', $this->pat))->toThrow(ValidationException::class, 'Record the customer walkthrough first.');

    walkedThrough($this, $this->sandia->id);

    $item = app(CompleteProject::class)->addPunchItem($this->project, '  Touch up the garage door trim.  ', 'subcontractor', $this->pat);

    expect($item->only(['description', 'fixer', 'subcontractor_id', 'done_on']))->toBe(['description' => 'Touch up the garage door trim.', 'fixer' => 'subcontractor', 'subcontractor_id' => $this->sandia->id, 'done_on' => null]);
    expect(fn () => app(CompleteProject::class)->signOff($this->project, 'Pat Customer', 'phone', '2026-11-23', true, null, $this->pat))
        ->toThrow(ValidationException::class, 'Verify the 1 open repair before the customer signs off.');

    app(CompleteProject::class)->finishPunchItem($this->project, $item->id, '2026-11-23', $this->pat);

    expect($item->fresh()->isDone())->toBeTrue();

    app(CompleteProject::class)->signOff($this->project, 'Pat Customer', 'in_person', '2026-11-23', true, null, $this->pat, signedSheet());

    expect($this->project->fresh()->production_state)->toBe(ProjectProductionState::SignedOff);
    expect(fn () => inspected($this))->toThrow(ValidationException::class, 'The customer has signed off this job.');

    expect(CustomerActivity::actions())->toContain(AuditAction::ProjectSignedOff)->not->toContain(AuditAction::ProjectPunchItemAdded);
    expect(AuditEvent::query()->where('action', AuditAction::ProjectSignedOff)->sole()->values_after)->toEqual(['day' => '2026-11-23', 'person' => 'Pat Customer']);
});

test('a customer not fully satisfied is recorded with what is wrong, and the job waits', function () {
    inspected($this);
    walkedThrough($this);

    expect(fn () => app(CompleteProject::class)->signOff($this->project, 'Pat Customer', 'phone', '2026-11-23', false, ' ', $this->pat))
        ->toThrow(ValidationException::class, 'Say what they are not satisfied with.');

    app(CompleteProject::class)->signOff($this->project, 'Pat Customer', 'phone', '2026-11-23', false, 'A drip on the porch railing.', $this->pat);

    expect($this->project->fresh()->production_state)->toBe(ProjectProductionState::WorkComplete);
    expect(ProjectCompletionStep::query()->where('kind', 'not_satisfied')->sole()->note)->toBe('A drip on the porch railing.');
});

test('a signoff in person needs the signed walkthrough sheet, kept with it and in the job\'s history', function () {
    inspected($this);
    walkedThrough($this);

    expect(fn () => app(CompleteProject::class)->signOff($this->project, 'Pat Customer', 'in_person', '2026-11-23', true, null, $this->pat))
        ->toThrow(ValidationException::class, 'Add a photo or PDF of the walkthrough sheet they signed.');
    expect($this->project->fresh()->production_state)->toBe(ProjectProductionState::WorkComplete);

    $step = app(CompleteProject::class)->signOff($this->project, 'Pat Customer', 'in_person', '2026-11-23', true, null, $this->pat, UploadedFile::fake()->create('Signed sheet.pdf', 40, 'application/pdf'));

    $sheet = $step->signedSheets()->sole();
    expect($sheet->only(['original_name', 'uploaded_by']))->toBe(['original_name' => 'Signed sheet.pdf', 'uploaded_by' => $this->pat->id]);
    Storage::disk('files')->assertExists($sheet->path);

    $event = AuditEvent::query()->where('action', AuditAction::AttachmentAdded)->sole();
    expect($event->only(['subject_type', 'subject_id', 'location_id']))->toBe(['subject_type' => 'project', 'subject_id' => $this->project->id, 'location_id' => $this->lakeview->id]);
    expect($event->values_after)->toMatchArray(['for' => 'Signed walkthrough sheet', 'name' => 'Signed sheet.pdf']);

    $this->actingAs($this->sam)->get(route('attachments.open', $sheet))->assertRedirectContains($sheet->path);
    $this->actingAs($this->hal)->get(route('attachments.open', $sheet))->assertForbidden();
});

test('a signoff by phone, text or email is recorded with or without the signed sheet', function (string $method, bool $withSheet) {
    inspected($this);
    walkedThrough($this);

    $step = app(CompleteProject::class)->signOff($this->project, 'Pat Customer', $method, '2026-11-23', true, null, $this->pat, $withSheet ? signedSheet() : null);

    expect($this->project->fresh()->production_state)->toBe(ProjectProductionState::SignedOff);
    expect($step->signedSheets()->count())->toBe($withSheet ? 1 : 0);
})->with([
    'phone, without' => ['phone', false],
    'text, without' => ['text', false],
    'email, without' => ['email', false],
    'email, with' => ['email', true],
]);

test('a signed sheet that is not a PDF or photo is refused, and nothing is recorded', function () {
    inspected($this);
    walkedThrough($this);

    expect(fn () => app(CompleteProject::class)->signOff($this->project, 'Pat Customer', 'in_person', '2026-11-23', true, null, $this->pat, UploadedFile::fake()->create('Sheet.docx', 40)))
        ->toThrow(ValidationException::class, 'Attach a PDF, or a JPEG, PNG or HEIC photo.');

    expect(ProjectCompletionStep::query()->where('kind', 'signoff')->count())->toBe(0);
    expect(Storage::disk('files')->allFiles())->toBe([]);
});

test('someone who may not record a signoff stores no signed sheet', function () {
    inspected($this);
    walkedThrough($this);

    expect(fn () => app(CompleteProject::class)->signOff($this->project, 'Pat Customer', 'in_person', '2026-11-23', true, null, $this->sam, signedSheet()))->toThrow(AuthorizationException::class);

    expect(Attachment::query()->count())->toBe(0);
    expect(Storage::disk('files')->allFiles())->toBe([]);
});

test('a customer not fully satisfied in person needs no signed sheet', function () {
    inspected($this);
    walkedThrough($this);

    app(CompleteProject::class)->signOff($this->project, 'Pat Customer', 'in_person', '2026-11-23', false, 'A drip on the porch railing.', $this->pat);

    expect(ProjectCompletionStep::query()->where('kind', 'not_satisfied')->count())->toBe(1);
});

test('nothing is recorded before the work is complete, nor in the future, nor by those who may not', function () {
    $other = soldProject($this->lakeview, $this->sam);
    completeHandoff($other, $this->sam);
    app(TakeProject::class)->handle($other, $this->pat);

    expect(fn () => app(CompleteProject::class)->inspect($other, '2026-11-23', 'Pat', null, $this->pat))->toThrow(ValidationException::class, 'Record that all the work has finished first.');
    expect(fn () => app(CompleteProject::class)->inspect($this->project, '2026-11-24', 'Pat', null, $this->pat))->toThrow(ValidationException::class, 'The day cannot be in the future.');
    expect(fn () => app(CompleteProject::class)->inspect($this->project, '2026-11-23', 'Pat', null, $this->sam))->toThrow(AuthorizationException::class);
    expect(fn () => walkedThrough($this, Subcontractor::factory()->create()->id))->toThrow(ValidationException::class);

    // A step and a punch item are kept as they were.
    $step = inspected($this);
    walkedThrough($this);
    $item = app(CompleteProject::class)->addPunchItem($this->project, 'Trim', 'banana', $this->pat);
    app(CompleteProject::class)->finishPunchItem($this->project, $item->id, '2026-11-23', $this->pat);

    expect(fn () => $step->forceFill(['person' => 'Someone'])->save())->toThrow(LogicException::class);
    expect(fn () => $item->fresh()->forceFill(['done_on' => '2026-11-22'])->save())->toThrow(LogicException::class);
    expect(fn () => PunchItem::query()->first()->delete())->toThrow(LogicException::class);
});

test('the page takes the job from inspection to signoff, and the project shows Signed off', function () {
    // The clock is in November, so Livewire would clear today's uploads as more than a day old.
    config(['livewire.temporary_file_upload.cleanup' => false]);

    $this->actingAs($this->pat)->get(route('customers.journey', ['account' => $this->project->account_id, 'project' => $this->project, 'stage' => 'completion']))
        ->assertOk()->assertSeeHtml('data-test="project-completion"');

    $part = Livewire::actingAs($this->pat)->test('pages::projects.completion', ['project' => $this->project])
        ->assertSee('Not done yet.')
        ->call('openStep', 'inspection')
        ->assertSet('completionPerson', 'Pat Production')
        ->call('saveStep')
        ->assertHasNoErrors()
        ->assertSee('Done on Nov 23, 2026 by Pat Production.')
        ->call('openStep', 'walkthrough')
        ->set('walkthroughSubcontractorId', (string) $this->sandia->id)
        ->assertSet('completionPerson', 'Rosa Alvarez')
        ->call('saveStep')
        ->assertHasNoErrors()
        ->assertSee('conducted by Rosa Alvarez (Sandia Brush Co.)')
        ->call('openPunch')
        ->assertSet('punchFixer', (string) $this->sandia->id)
        ->set('punchDescription', 'Garage door trim.')
        ->call('savePunch')
        ->assertHasNoErrors()
        ->assertSeeInOrder(['Garage door trim.', 'Sandia Brush Co. fixes it', 'Pat Production verifies it', 'Mark repair verified'])
        ->assertSee('1 punch item is still open.');

    $item = PunchItem::query()->sole();

    $part->call('openPunchDone', $item->id)
        ->call('savePunchDone')
        ->assertHasNoErrors()
        ->assertSee('Verified by Pat Production on Nov 23, 2026')
        ->call('openStep', 'signoff')
        ->assertSet('signoffResponse', '')
        ->call('saveStep')
        ->assertHasErrors(['signoffResponse'])
        ->set('signoffResponse', 'concerns')
        ->assertSee('What they are not satisfied with (required)')
        ->set('signoffResponse', 'satisfied')
        ->call('saveStep')
        ->assertHasErrors(['signoffMethod'])
        ->assertSee('The walkthrough sheet they signed, if there is one')
        ->set('signoffMethod', 'in_person')
        ->assertSee('The walkthrough sheet they signed (required)')
        ->call('saveStep')
        ->assertHasErrors(['signedSheet'])
        ->set('signedSheet', signedSheet())
        ->call('saveStep')
        ->assertHasNoErrors()
        ->assertSee('Signed walkthrough sheet: Signed sheet.jpg')
        ->assertSeeHtml('data-test="completion-signed-off"')
        ->assertDontSeeHtml('data-test="add-punch-item"');

    Livewire::actingAs($this->sam)->test('pages::projects.show', ['project' => $this->project->fresh()])
        ->assertSee('Production: Signed off')
        ->assertSee('Customer signed off, 100% satisfied');
});

test('the first phone signoff submission records the current answers together without a sheet', function () {
    inspected($this);
    walkedThrough($this);

    Livewire::actingAs($this->pat)->test('pages::projects.completion', ['project' => $this->project])
        ->call('openStep', 'signoff')
        ->assertSeeHtml('wire:model="signoffMethod"')
        ->assertSeeHtml('wire:model="signoffResponse"')
        ->assertSeeHtml('data-test="signed-sheet-file"')
        ->update(
            calls: [['method' => 'saveStep', 'params' => [], 'path' => '']],
            updates: ['signoffMethod' => 'phone', 'signoffResponse' => 'satisfied', 'completionNote' => 'Homeowner accepted the hallway repair.'],
        )
        ->assertHasNoErrors()
        ->assertSee('signed off by phone')
        ->assertSee('After signoff');

    $signoff = ProjectCompletionStep::query()->where('project_id', $this->project->id)->where('kind', ProjectCompletionStep::KIND_SIGNOFF)->sole();
    expect($signoff->recorded_by)->toBe($this->pat->id)
        ->and($signoff->note)->toBe('Homeowner accepted the hallway repair.')
        ->and($signoff->signedSheets()->exists())->toBeFalse();
});

test('each repair on a multi-crew job belongs to the chosen awarded crew or Banana and records the person who verifies it', function () {
    inspected($this);
    walkedThrough($this);
    $trimCrew = Subcontractor::factory()->at($this->lakeview)->create(['business_name' => 'Trim Team']);
    $unrelated = Subcontractor::factory()->at($this->lakeview)->create();
    $trimPackage = $this->package->replicate()->forceFill(['name' => 'Trim', 'position' => 2]);
    $trimPackage->save();
    $this->package->currentAward->replicate()->forceFill(['work_package_id' => $trimPackage->id, 'work_package_window_id' => null, 'subcontractor_id' => $trimCrew->id])->save();

    $part = Livewire::actingAs($this->manager)->test('pages::projects.completion', ['project' => $this->project])
        ->call('openPunch')
        ->assertSet('punchFixer', '')
        ->set('punchDescription', 'Second coat on trim')
        ->call('savePunch')
        ->assertHasErrors(['punchFixer'])
        ->set('punchFixer', (string) $unrelated->id)
        ->call('savePunch')
        ->assertHasErrors(['punchFixer'])
        ->set('punchFixer', (string) $trimCrew->id)
        ->call('savePunch')
        ->assertHasNoErrors()
        ->assertSeeInOrder(['Second coat on trim', 'Trim Team fixes it', 'Pat Production verifies it']);

    $item = PunchItem::query()->sole();
    expect($item->subcontractor_id)->toBe($trimCrew->id);
    expect(AuditEvent::query()->where('action', AuditAction::ProjectPunchItemAdded)->sole()->values_after['subcontractor_id'])->toBe($trimCrew->id);

    $part->call('openPunchDone', $item->id)
        ->call('savePunchDone')
        ->assertHasNoErrors()
        ->assertSee('Verified by Morgan Manager on Nov 23, 2026')
        ->call('openPunch')
        ->set('punchDescription', 'Site cleanup')
        ->set('punchFixer', PunchItem::FIXER_BANANA)
        ->call('savePunch')
        ->assertHasNoErrors()
        ->assertSeeInOrder(['Site cleanup', 'Banana fixes it', 'Pat Production verifies it']);
    expect(PunchItem::query()->where('description', 'Site cleanup')->sole()->subcontractor_id)->toBeNull();
});

test('a historical subcontractor repair distinguishes the only awarded crew from a recorded assignment', function () {
    inspected($this);
    walkedThrough($this);
    PunchItem::query()->forceCreate(['project_id' => $this->project->id, 'description' => 'Original trim item', 'fixer' => PunchItem::FIXER_SUBCONTRACTOR]);

    Livewire::actingAs($this->pat)->test('pages::projects.completion', ['project' => $this->project])
        ->assertSeeInOrder(['Original trim item', 'Repair crew not recorded', 'Sandia Brush Co. is the only awarded crew', 'Pat Production verifies it'])
        ->assertDontSee('Sandia Brush Co. fixes it');
});
