<?php

use App\Actions\ContactCenter\PracticeSession;
use App\Actions\Queue\ClaimNextLead;
use App\Enums\CallQueue;
use App\Enums\LeadStatus;
use App\Enums\Role;
use App\Enums\WorkActivity;
use App\Models\Appointment;
use App\Models\ContactAttempt;
use App\Models\Lead;
use App\Models\Location;
use App\Models\User;
use App\Support\Queue\WorkspaceQueue;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-10-07 14:00:00');
    $this->location = Location::factory()->create();
    $this->setter = User::factory()->withRoleAt(Role::CallCenterAgent, $this->location)->create();
});

function workspaceCallback(Location $location, User $setter): Lead
{
    return Lead::factory()->at($location)->create([
        'assigned_user_id' => $setter->id, 'status' => LeadStatus::Nurture,
        'follow_up_on' => Lead::today(), 'follow_up_note' => 'Confirm the trim scope',
    ]);
}

test('guided calls preserve the hold and advance through assigned due callbacks before warm and returned leads', function () {
    $callback = workspaceCallback($this->location, $this->setter);
    $warm = dueLead($this->location, ['attempts_made' => 1]);
    $first = dueLead($this->location);
    dueLead(Location::factory()->create());
    dueLead($this->location, ['queue' => CallQueue::Rehash]);
    dueLead($this->location, ['queue' => CallQueue::CancelledAppointments]);

    $page = Livewire::actingAs($this->setter)->test('pages::marketing.call-queue')
        ->assertSee('Up next · New lead')->call('nextActivity')->assertSet('guided', true)
        ->assertSet('card.lead_id', $first->id)->assertSee('Up next · Scheduled callback')
        ->call('refreshQueue')->assertSet('card.lead_id', $first->id)
        ->call('openContactAttempt')->set('attemptDisposition', 'no_answer')
        ->set('attemptDurationSeconds', 24)->call('recordContactAttempt')->assertHasNoErrors()
        ->assertSet('callbackId', $callback->id)->assertSee('Confirm the trim scope')
        ->call('openContactAttempt')->set('attemptDurationSeconds', 35)->call('recordContactAttempt')
        ->assertHasNoErrors()->assertSet('callbackId', $callback->id)->assertSee('No answer');
    expect($callback->refresh()->followUpIsDue())->toBeTrue();
    $page->call('resolveCallback')->assertHasNoErrors()->assertSet('card.lead_id', $warm->id)
        ->assertSee('Up next · Cancelled appointment')->call('pauseWorkspace')
        ->call('openSkip')->set('skipReason', 'needs_manager')->call('skip')->assertSet('card', null);
    expect($callback->refresh()->status)->toBe(LeadStatus::Working)
        ->and($callback->follow_up_on)->toBeNull()
        ->and(ContactAttempt::query()->count())->toBe(2);
});

test('guided new lead selection cannot fall through to a warm lead when another setter wins the new lead', function () {
    $new = dueLead($this->location);
    dueLead($this->location, ['attempts_made' => 1]);
    $other = User::factory()->withRoleAt(Role::CallCenterAgent, $this->location)->create();
    $claim = app(ClaimNextLead::class);
    $claim->afterCandidatesRead(function ($candidates, int $round) use ($other, $new) {
        if ($round === 1) {
            expect(nextLead($other)->cadence->lead_id)->toBe($new->id);
        }
    });
    expect($claim->handle($this->setter, firstCallsOnly: true)->given())->toBeFalse();
});

test('a callback stays with the assignee and a stale tab cannot clear a reschedule', function () {
    $lead = workspaceCallback($this->location, $this->setter);
    $other = User::factory()->withRoleAt(Role::CallCenterAgent, $this->location)->create();
    expect(app(WorkspaceQueue::class)->callback($other))->toBeNull();

    $stale = Livewire::actingAs($this->setter)->test('pages::marketing.call-queue')->call('nextActivity');
    Livewire::actingAs($this->setter)->test('pages::marketing.call-queue')
        ->call('nextActivity')->set('callbackDate', '2026-10-09')->call('rescheduleCallback')
        ->assertHasNoErrors()->assertSet('callbackId', null);
    $stale->call('resolveCallback')->assertForbidden();
    expect($lead->refresh()->follow_up_on->toDateString())->toBe('2026-10-09');
});

test('the workspace never offers callbacks outside calling hours or outside the setter location', function () {
    workspaceCallback(Location::factory()->create(), $this->setter);
    $source = app(WorkspaceQueue::class);
    expect(WorkActivity::next($source->waiting($this->setter)))->toBeNull();
    workspaceCallback($this->location, $this->setter);
    $this->travelTo('2026-10-08 02:00:00');
    expect(WorkActivity::next($source->waiting($this->setter)))->toBeNull();
});

test('practice advances in order, saves a failed draft and never books or sends to a real customer', function (string $choice, int $remaining) {
    Http::preventStrayRequests();
    $this->actingAs($this->setter)->get(route('marketing.call_center.queue', ['practice' => 1]))
        ->assertOk()->assertSee('Start practice')->assertDontSee('Start guided queue');

    $page = Livewire::actingAs($this->setter)->test('pages::marketing.practice-workspace')
        ->call('act', 'start')->assertSee('Jamie Rivera')
        ->call('act', 'call')->call('act', 'break')->assertSee('Cancel break')
        ->call('act', 'unanswered')->assertSee('On break');
    $this->travel(15)->seconds();
    $page->call('act', 'resume')->assertSee('Alex Morgan')
        ->call('act', 'call')->call('act', 'answered')->assertSee('Taylor Reed')
        ->set('message', 'Thursday works')->call('act', 'fail')->assertSee('Retry practice reply');

    $page = Livewire::actingAs($this->setter)->test('pages::marketing.practice-workspace')
        ->assertSet('message', 'Thursday works')->set('slot', '2026-10-01T12:00')
        ->call('act', 'book')->assertHasErrors('slot')
        ->set('slot', '2026-10-15T12:00')->call('act', 'book')->assertHasNoErrors()
        ->assertSee('Keep callback and continue');
    $session = app(PracticeSession::class);
    expect($session->read($this->setter)['state']['promise'])->toBeTrue();
    $page->call('act', $choice)->assertHasNoErrors();
    $state = $session->read($this->setter)['state'];
    expect($state['promise'])->toBe($choice === 'next')
        ->and($state['waiting']['Scheduled callback'])->toBe($remaining)
        ->and($state['breakSeconds'])->toBe(15);
    if ($remaining === 1) {
        $page->assertSee('Taylor Reed')->call('act', 'call')->call('act', 'answered');
    }

    foreach (['Robin Chen', 'Jordan Lee', 'Riley Park', 'Casey Ellis', 'Sam Brooks'] as $name) {
        $page->assertSee($name)->call('act', 'call')->call('act', 'answered');
    }
    $page->assertSee('All practice activities complete');
    expect(Appointment::query()->count())->toBe(0)->and(ContactAttempt::query()->count())->toBe(0)
        ->and(Lead::query()->count())->toBe(0);
    Http::assertNothingSent();
})->with([['next', 1], ['resolve', 0]]);

test('practice rejects stale actions and lost permissions and isolates one setter from another', function () {
    $stale = Livewire::actingAs($this->setter)->test('pages::marketing.practice-workspace');
    $page = Livewire::actingAs($this->setter)->test('pages::marketing.practice-workspace')
        ->call('act', 'start')->call('act', 'reply')->assertHasErrors('workspace')
        ->set('reason', 'needs_manager')->call('act', 'skip')->assertSee('Alex Morgan');
    $stale->call('act', 'start')->assertHasErrors('workspace');
    $this->setter->accessGrants()->delete();
    $page->call('act', 'call')->assertForbidden();
    $other = User::factory()->withRoleAt(Role::CallCenterAgent, $this->location)->create();
    Livewire::actingAs($other)->test('pages::marketing.practice-workspace')->assertSee('Start practice');
    Livewire::actingAs(User::factory()->withRoleEverywhere(Role::SalesConsultant)->create())
        ->test('pages::marketing.practice-workspace')->assertForbidden();
});

test('retrying a text and booking during the promised call still require an explicit callback outcome', function () {
    Livewire::actingAs($this->setter)->test('pages::marketing.practice-workspace')
        ->call('act', 'start')
        ->call('act', 'call')->call('act', 'unanswered')
        ->call('act', 'call')->call('act', 'answered')
        ->set('message', 'We can call about trim today.')->call('act', 'fail')
        ->call('act', 'reply')->assertSee('Call today to discuss trim')
        ->call('act', 'call')->set('slot', '2026-11-01T15:00')->call('act', 'book')
        ->call('act', 'next')->assertHasErrors('workspace')
        ->call('act', 'reschedule')->assertHasNoErrors()
        ->assertSee('Callback moved to tomorrow')->assertSee('Robin Chen');
});
