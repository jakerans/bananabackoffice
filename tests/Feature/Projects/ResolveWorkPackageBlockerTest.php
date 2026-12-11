<?php

use App\Actions\Projects\ResolveWorkPackageBlocker;
use App\Enums\AuditAction;
use App\Enums\ProjectProductionState;
use App\Enums\Role;
use App\Models\AuditEvent;
use App\Models\Location;
use App\Models\User;
use App\Models\WorkPackageDailyUpdate;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->location = Location::factory()->create();
    $this->pm = User::factory()->withRoleAt(Role::ProductionManager, $this->location)->create();
    $this->sales = User::factory()->withRoleAt(Role::SalesConsultant, $this->location)->create();
    $this->job = soldProject($this->location, $this->sales, ['production_manager_id' => $this->pm->id, 'production_state' => ProjectProductionState::InProgress]);
    $this->package = $this->job->workPackages()->forceCreate(['name' => 'Living room', 'position' => 1, 'scope' => 'Paint walls.', 'working_days' => 2, 'minimum_crew' => 1, 'work_started_on' => '2026-12-10']);
    $this->log = fn (?string $blocker) => $this->package->dailyUpdates()->forceCreate([
        'work_day' => '2026-12-10', 'work_done' => 'Patched nail holes.', 'blocker' => $blocker, 'recorded_by' => $this->pm->id, 'recorded_by_name' => $this->pm->name,
    ]);
    $this->resolve = app(ResolveWorkPackageBlocker::class);
});

test('resolving an existing blocker preserves its update and records the current manager only once', function () {
    $access = ($this->log)('Confirm access to the living room.');
    $otherBlocker = ($this->log)('Confirm the trim color.');
    ($this->log)(null);
    $this->travelTo('2026-12-12 15:00:00');

    $resolution = $this->resolve->handle($this->job, $this->package->id, $access->id, $this->pm);
    $this->travel(1)->hour();
    $repeat = $this->resolve->handle($this->job, $this->package->id, $access->id, $this->pm);

    expect($repeat->is($resolution))->toBeTrue()
        ->and($access->fresh()->blocker)->toBe('Confirm access to the living room.')
        ->and($resolution->resolved_at->toDateTimeString())->toBe('2026-12-12 15:00:00')
        ->and($resolution->resolved_by)->toBe($this->pm->id)
        ->and($resolution->resolved_by_name)->toBe($this->pm->name)
        ->and(WorkPackageDailyUpdate::query()->openBlockers()->sole()->id)->toBe($otherBlocker->id)
        ->and($this->job->fresh()->production_state)->toBe(ProjectProductionState::InProgress);
    $event = AuditEvent::query()->where('action', AuditAction::ProjectCrewBlockerResolved)->sole();
    expect($event->actor_id)->toBe($this->pm->id)->and($event->subject_id)->toBe($this->job->id)
        ->and($event->values_after)->toMatchArray(['work_package_id' => $this->package->id, 'daily_update_id' => $access->id, 'resolution_id' => $resolution->id]);
});

test('only the current owner with Production access at the job location may resolve a blocker', function () {
    $entry = ($this->log)('Unlock the gate.');
    $newPm = User::factory()->withRoleAt(Role::ProductionManager, $this->location)->create();
    $manager = User::factory()->withRoleAt(Role::LocationManager, $this->location)->create();
    $wrongBranch = User::factory()->withRoleAt(Role::ProductionManager, Location::factory()->create())->create();
    $staleJob = $this->job->fresh();
    $this->job->forceFill(['production_manager_id' => $newPm->id])->save();
    foreach ([$this->pm, $manager, $this->sales] as $denied) {
        expect(fn () => $this->resolve->handle($staleJob, $this->package->id, $entry->id, $denied))->toThrow(AuthorizationException::class);
    }
    $this->job->forceFill(['production_manager_id' => $wrongBranch->id])->save();
    expect(fn () => $this->resolve->handle($this->job, $this->package->id, $entry->id, $wrongBranch))->toThrow(AuthorizationException::class);
    $this->assertDatabaseCount('work_package_blocker_resolutions', 0);

    $this->job->forceFill(['production_manager_id' => $newPm->id])->save();
    expect($this->resolve->handle($this->job, $this->package->id, $entry->id, $newPm)->resolved_by)->toBe($newPm->id);
});

test('a resolution cannot target another package or project or an update with no blocker', function () {
    $clear = ($this->log)(null);
    $open = ($this->log)('Unlock the side gate.');
    $second = $this->job->workPackages()->forceCreate(['name' => 'Entry', 'position' => 2, 'scope' => 'Paint walls.', 'working_days' => 1, 'minimum_crew' => 1]);
    $another = soldProject($this->location, $this->sales, ['production_manager_id' => $this->pm->id]);
    foreach ([[$this->job, $this->package, $clear], [$this->job, $second, $open], [$another, $this->package, $open]] as [$job, $package, $update]) {
        expect(fn () => $this->resolve->handle($job, $package->id, $update->id, $this->pm))->toThrow(ValidationException::class);
    }
    $this->assertDatabaseCount('work_package_blocker_resolutions', 0);
});
