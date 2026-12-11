<?php

use App\Enums\ProjectProductionState;
use App\Enums\Role;
use App\Models\Location;
use App\Models\Subcontractor;
use App\Models\User;
use App\Models\WorkPackage;
use App\Models\WorkPackageDailyUpdate;
use App\Support\Access\CurrentLocation;
use Livewire\Livewire;

function blockerHomePackage(Location $location, User $owner): WorkPackage
{
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $job = soldProject($location, $rep, ['production_manager_id' => $owner->id, 'production_manager_name' => $owner->name,
        'production_state' => ProjectProductionState::InProgress]);
    completeHandoff($job, $rep);

    return $job->workPackages()->forceCreate(['name' => 'Front entry', 'scope' => 'Paint walls', 'position' => 1,
        'working_days' => 3, 'minimum_crew' => 2, 'work_started_on' => '2026-12-09']);
}

function blockerHomeEntry(WorkPackage $crew, User $author, ?string $blocker, string $day): WorkPackageDailyUpdate
{
    return $crew->dailyUpdates()->forceCreate(['work_done' => 'Walked the site.', 'work_day' => $day, 'blocker' => $blocker,
        'recorded_by' => $author->id, 'recorded_by_name' => $author->name]);
}

test('every open blocker stays on the assigned manager’s Home until individually resolved', function () {
    $this->travelTo('2026-12-11 16:00:00');
    $location = Location::factory()->create();
    $dana = User::factory()->withRoleAt(Role::ProductionManager, $location)->create(['name' => 'Dana Production']);
    $author = User::factory()->withRoleAt(Role::LocationManager, $location)->create();
    $crew = blockerHomePackage($location, $dana);
    $crew->awards()->forceCreate(['subcontractor_id' => Subcontractor::factory()->create()->id, 'first_day' => '2026-12-09',
        'last_day' => '2026-12-11', 'payout_cents' => 80000, 'accepted_by' => 'Crew lead', 'acceptance_method' => 'phone', 'accepted_on' => '2026-12-08']);
    $first = blockerHomeEntry($crew, $author, 'The entry bench blocks access.', '2026-12-09');
    $second = blockerHomeEntry($crew, $dana, 'Waiting on keys.', '2026-12-10');
    $third = blockerHomeEntry($crew, $dana, 'Furniture still on the landing.', '2026-12-10');
    blockerHomeEntry($crew, $dana, null, '2026-12-11');

    $this->actingAs($dana)->get(route('dashboard'))->assertSeeInOrder(['Open crew blockers', $crew->project->account->display_name,
        $crew->name, $first->blocker, 'Owner · Dana Production', $second->blocker, $third->blocker])
        ->assertSee('#crew-blocker-'.$first->id)->assertDontSee('Crew updates logged today')
        ->assertSeeText('Mark crew work finished')->assertSee('finish_package='.$crew->id.'&amp;queue=home#work-progress-'.$crew->id, false);
    $component = Livewire::test('pages::attention.daily-work')
        ->call('openResolve', $first->id)->assertSet('resolvingId', $first->id)->assertSee('Mark this blocker resolved?');
    expect($first->resolution()->exists())->toBeFalse();

    $component->call('confirmResolve')->assertHasNoErrors()->assertDontSee($first->blocker)
        ->assertSee($second->blocker)->assertSee($third->blocker)
        ->call('openResolve', $second->id)->call('confirmResolve')->call('openResolve', $third->id)->call('confirmResolve')
        ->assertDontSee('Open crew blockers')->assertSee('Updated today by Dana Production');
    $this->get(route('dashboard'))->assertDontSee($first->blocker)->assertDontSee('Open crew blockers');
});

test('Home resolution checks the current location and the current manager again on confirmation', function () {
    $here = Location::factory()->create();
    $there = Location::factory()->create();
    $dana = User::factory()->withRoleAt(Role::ProductionManager, $here)->withRoleAt(Role::ProductionManager, $there)->create();
    $other = User::factory()->withRoleAt(Role::ProductionManager, $here)->create();
    $ours = blockerHomePackage($here, $dana);
    $first = blockerHomeEntry($ours, $dana, 'Waiting on front entry.', '2026-12-11');
    $foreign = blockerHomeEntry(blockerHomePackage($there, $dana), $dana, 'Other branch problem.', '2026-12-11');
    $theirs = blockerHomeEntry(blockerHomePackage($here, $other), $other, 'Another manager owns this.', '2026-12-11');
    $this->actingAs($dana)->withSession([CurrentLocation::SESSION_KEY => $here->id])->get(route('dashboard'))
        ->assertSee($first->blocker)->assertDontSee($foreign->blocker)->assertDontSee($theirs->blocker);

    Livewire::test('pages::attention.daily-work')->call('openResolve', $foreign->id)->assertNotFound();
    $dialog = Livewire::test('pages::attention.daily-work')->call('openResolve', $first->id);
    $this->app['session']->put(CurrentLocation::SESSION_KEY, $there->id);
    $dialog->call('confirmResolve')->assertNotFound();
    expect($first->resolution()->exists())->toBeFalse();

    $this->app['session']->put(CurrentLocation::SESSION_KEY, $here->id);
    $dialog = Livewire::test('pages::attention.daily-work')->call('openResolve', $first->id);
    $ours->project->forceFill(['production_manager_id' => $other->id])->save();
    $dialog->call('confirmResolve')->assertNotFound();
    expect($first->resolution()->exists())->toBeFalse();
});
