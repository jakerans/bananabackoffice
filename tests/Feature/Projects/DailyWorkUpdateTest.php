<?php

use App\Actions\Projects\LogDailyWorkUpdate;
use App\Actions\Projects\RecordWork;
use App\Actions\Projects\ResolveWorkPackageBlocker;
use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\AuditEvent;
use App\Models\Location;
use App\Models\Subcontractor;
use App\Models\User;
use App\Models\WorkPackage;
use App\Models\WorkPackageAward;
use App\Models\WorkPackageDailyUpdate;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-12-12 03:30:00 UTC');
    Storage::fake('files');
    $this->branch = Location::factory()->create(['timezone' => 'America/New_York']);
    $this->dana = User::factory()->withRoleAt(Role::ProductionManager, $this->branch)->create();
    $this->sales = User::factory()->withRoleAt(Role::SalesConsultant, $this->branch)->create();
    $this->job = soldProject($this->branch, $this->sales, ['production_manager_id' => $this->dana->id, 'production_manager_name' => $this->dana->name]);
    $this->crew = WorkPackage::query()->forceCreate([
        'project_id' => $this->job->id, 'position' => 1, 'name' => 'Studio walls', 'scope' => 'Two coats', 'working_days' => 2, 'minimum_crew' => 2,
        'scheduled_first_day' => '2026-12-11', 'scheduled_last_day' => '2026-12-14', 'work_started_on' => '2026-12-11', 'payout_cents' => 80000,
    ]);
    WorkPackageAward::query()->forceCreate([
        'work_package_id' => $this->crew->id, 'subcontractor_id' => Subcontractor::factory()->at($this->branch)->create()->id,
        'first_day' => '2026-12-11', 'last_day' => '2026-12-14', 'accepted_by' => 'Crew lead', 'accepted_scope' => 'Two coats',
        'accepted_on' => '2026-12-10', 'acceptance_method' => 'phone', 'payout_cents' => 80000,
    ]);
});

test('the customer page opens the right update form and keeps the local day, author, blocker and progress photo', function () {
    $component = Livewire::actingAs($this->dana)->withQueryParams(['daily_update' => $this->crew->id])
        ->test('pages::projects.work', ['project' => $this->job, 'journeyAccountId' => $this->job->account_id])
        ->assertSeeHtml('wire:init="openDailyUpdate('.$this->crew->id.')"')
        ->call('openDailyUpdate', $this->crew->id)
        ->set('workDone', 'Finished priming the studio.')
        ->set('blocker', 'Waiting for the hall to clear.')
        ->set('dailyPhoto', UploadedFile::fake()->image('studio.jpg', 60, 48))
        ->call('saveDailyUpdate')
        ->assertHasNoErrors()
        ->assertDispatched('project-work-changed')
        ->assertSeeInOrder(['Daily updates', 'Dec 11, 2026', $this->dana->name, 'Finished priming the studio.', 'Waiting for the hall to clear.', 'studio.jpg']);

    $entry = $this->crew->latestDailyUpdate;
    expect($entry->work_day->toDateString())->toBe('2026-12-11')
        ->and($entry->photo->kind)->toBe('progress')
        ->and($this->crew->photos()->sole()->is($entry->photo))->toBeTrue();
    Storage::disk('files')->assertExists($entry->photo->path);
    $event = AuditEvent::query()->where('action', AuditAction::ProjectDailyUpdateLogged)->sole();
    expect($event->actor_id)->toBe($this->dana->id)->and($event->subject_id)->toBe($this->job->id)
        ->and($event->values_after['daily_update_id'])->toBe($entry->id);

    $component->call('openDailyUpdate', $this->crew->id)->set('workDone', 'First coat on the studio walls.')->call('saveDailyUpdate')
        ->assertSeeInOrder(['First coat on the studio walls.', 'Finished priming the studio.']);
    expect($this->crew->fresh()->latestDailyUpdate->photo_id)->toBeNull()
        ->and($this->crew->fresh()->latestDailyUpdate->blocker)->toBeNull();
    Livewire::actingAs($this->dana)->withQueryParams(['daily_update' => $this->crew->id])
        ->test('pages::projects.work', ['project' => $this->job, 'journeyAccountId' => $this->job->account_id])
        ->assertDontSeeHtml('wire:init="openDailyUpdate(');
});

test('the package history keeps the original blocker and identifies its owner and eventual resolver', function () {
    $manager = User::factory()->withRoleAt(Role::LocationManager, $this->branch)->create();
    $entry = app(LogDailyWorkUpdate::class)->handle($this->job, $this->crew->id, 'First coat complete.', 'The entry bench needs moving.', null, $manager);
    $history = fn () => Livewire::actingAs($this->dana)->test('pages::projects.work', ['project' => $this->job, 'journeyAccountId' => $this->job->account_id]);

    $history()->assertSeeInOrder([$manager->name, 'First coat complete.', 'Open blocker', 'Owner · '.$this->dana->name, 'The entry bench needs moving.']);

    app(ResolveWorkPackageBlocker::class)->handle($this->job, $this->crew->id, $entry->id, $this->dana);
    $history()->assertDontSee('Open blocker')->assertSeeInOrder([$manager->name, 'First coat complete.', 'Resolved blocker',
        'Resolved by '.$this->dana->name, now()->timezone(config('app.display_timezone'))->format('M j, Y g:i A T'), 'The entry bench needs moving.']);
    $this->actingAs($this->dana)->get(route('projects.work-order', [$this->job, $this->crew]))
        ->assertOk()->assertSee('Studio walls')->assertDontSee('The entry bench needs moving.')->assertDontSee('First coat complete.');
});

test('an incomplete or invalid daily update is refused without saving its note or file', function (string $done, string $blocker, bool $badPhoto, string $error) {
    Livewire::actingAs($this->dana)->test('pages::projects.work', ['project' => $this->job])
        ->call('openDailyUpdate', $this->crew->id)->set('workDone', $done)->set('blocker', $blocker)
        ->set('dailyPhoto', $badPhoto ? UploadedFile::fake()->create('invoice.pdf', 1, 'application/pdf') : null)
        ->call('saveDailyUpdate')->assertHasErrors([$error]);
    expect(WorkPackageDailyUpdate::query()->count())->toBe(0)->and(Storage::disk('files')->allFiles())->toBe([]);
})->with([
    'empty note' => ['  ', '', false, 'workDone'],
    'oversized note' => [str_repeat('A', 2001), '', false, 'workDone'],
    'oversized blocker' => ['Primer done', str_repeat('A', 2001), false, 'blocker'],
    'document instead of photo' => ['Primer done', '', true, 'attachment'],
]);

test('a stale daily update cannot be recorded after the crew has finished', function () {
    $form = Livewire::actingAs($this->dana)->test('pages::projects.work', ['project' => $this->job])
        ->call('openDailyUpdate', $this->crew->id)->set('workDone', 'Waiting for the crew.');
    app(RecordWork::class)->finish($this->job, $this->crew->id, '2026-12-11', $this->dana);
    $form->call('saveDailyUpdate')->assertHasErrors('dailyUpdate');
    expect(WorkPackageDailyUpdate::query()->count())->toBe(0);
});

test('another project, an unstarted package and an unauthorized salesperson cannot record an update', function () {
    $log = app(LogDailyWorkUpdate::class);
    $other = soldProject($this->branch, $this->sales, ['production_manager_id' => $this->dana->id]);
    expect(fn () => $log->handle($other, $this->crew->id, 'Primer done.', '', null, $this->dana))->toThrow(ValidationException::class);
    expect(fn () => $log->handle($this->job, $this->crew->id, 'Primer done.', '', null, $this->sales))->toThrow(AuthorizationException::class);
    $this->crew->forceFill(['work_started_on' => null])->save();
    expect(fn () => $log->handle($this->job, $this->crew->id, 'Primer done.', '', null, $this->dana))->toThrow(ValidationException::class);
    expect(WorkPackageDailyUpdate::query()->count())->toBe(0);
});
