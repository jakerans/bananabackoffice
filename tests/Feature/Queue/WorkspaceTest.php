<?php

use App\Actions\ContactCenter\ChangeContactCenterSettings;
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

test('an old practice bookmark requires an explicit switch before working with saved leads', function () {
    dueLead($this->location);

    $this->actingAs($this->setter)->get(route('marketing.call_center.queue', ['practice' => 1]))
        ->assertOk()->assertSee('Open Call Queue')->assertDontSee('Start practice')->assertDontSee('Start guided queue');

    Livewire::withQueryParams(['practice' => 1])->actingAs($this->setter)->test('pages::marketing.call-queue')
        ->call('nextActivity')->assertForbidden();
});

test('the setter workspace saves a real note only for the current activity and keeps it with the lead', function () {
    $lead = dueLead($this->location);
    $callback = workspaceCallback($this->location, $this->setter);
    $page = Livewire::actingAs($this->setter)->test('pages::marketing.call-queue')
        ->assertSee('Focus mode')->assertDontSee('Practice workspace')
        ->call('nextActivity')->assertSee('Review qualification')
        ->set('noteBody', 'Start with the hallway')->call('addNote')->assertHasNoErrors()
        ->assertSet('noteBody', '')->assertSee('Start with the hallway')
        ->set('noteBody', 'Draft for the hallway')->call('openSkip')->set('skipReason', 'needs_manager')->call('skip')
        ->assertSet('callbackId', $callback->id)->assertSet('noteBody', '')->assertDontSee('Start with the hallway')
        ->set('noteBody', 'Ask about trim')->call('addNote')->assertHasNoErrors();

    expect($lead->notes()->sole()->body)->toBe('Start with the hallway')
        ->and($callback->notes()->sole()->body)->toBe('Ask about trim')
        ->and($callback->refresh()->followUpIsDue())->toBeTrue();

    $callback->increment('lifecycle_version');
    $page->set('noteBody', 'Stale')->call('addNote')->assertForbidden();
    expect($callback->notes()->count())->toBe(1);
});

test('an expired queue hold cannot receive a new note', function () {
    $lead = dueLead($this->location);
    $page = Livewire::actingAs($this->setter)->test('pages::marketing.call-queue')->call('nextActivity')
        ->set('noteBody', 'Late note');
    $this->travel(1)->day();
    $page->call('addNote')->assertForbidden();
    expect($lead->notes()->count())->toBe(0);
});

test('practice advances in order, saves a failed draft and never books or sends to a real customer', function (string $choice, int $remaining) {
    Http::preventStrayRequests();

    $page = Livewire::actingAs($this->setter)->test('pages::marketing.practice-workspace')
        ->call('act', 'start')->assertSee('Jamie Rivera')
        ->call('act', 'call')->call('act', 'break')->assertSee('Cancel break')
        ->call('act', 'endCall')->call('act', 'unanswered')->assertSee('On break');
    $this->travel(15)->seconds();
    $page->call('act', 'resume')->assertSee('Alex Morgan')
        ->call('act', 'call')->call('act', 'endCall')->call('act', 'answered')->assertSee('Taylor Reed')
        ->set('message', 'Thursday works')->call('act', 'fail')->assertSee('Retry practice reply');

    $page = Livewire::actingAs($this->setter)->test('pages::marketing.practice-workspace')
        ->assertSet('message', 'Thursday works')->set('slot', '2026-10-01T12:00')
        ->call('act', 'book')->assertHasErrors('slot')
        ->set('slot', '2026-10-08T09:00')->call('act', 'book')->assertHasNoErrors()
        ->assertSee('Keep callback and continue');
    $session = app(PracticeSession::class);
    expect($session->read($this->setter)['state']['promise'])->toBeTrue();
    $page->call('act', $choice)->assertHasNoErrors();
    $state = $session->read($this->setter)['state'];
    expect($state['promise'])->toBe($choice === 'next')
        ->and($state['waiting']['Scheduled callback'])->toBe($remaining)
        ->and($state['breakSeconds'])->toBe(15);
    if ($remaining === 1) {
        $page->assertSee('Taylor Reed')->call('act', 'call')->call('act', 'endCall')->call('act', 'answered');
    }

    foreach (['Robin Chen', 'Jordan Lee', 'Riley Park', 'Casey Ellis', 'Sam Brooks'] as $name) {
        $page->assertSee($name)->call('act', 'call')->call('act', 'endCall')->call('act', 'answered');
    }
    $page->assertSee('All practice activities complete');
    expect(Appointment::query()->count())->toBe(0)->and(ContactAttempt::query()->count())->toBe(0)
        ->and(Lead::query()->count())->toBe(0);
    Http::assertNothingSent();
})->with([['next', 1], ['resolve', 0]]);

test('practice dials once after the countdown and never while texting or wrapping up', function () {
    Http::preventStrayRequests();
    $page = Livewire::actingAs($this->setter)->test('pages::marketing.practice-workspace')
        ->call('act', 'start')->assertSet('dialSeconds', 3)->assertSee('Practice call in')
        ->call('autoDial', 1)->assertSet('revision', 1);
    $this->travel(3)->seconds();
    $page->call('autoDial', 1)->assertSee('End practice call')->assertSet('dialAt', null)
        ->call('act', 'endCall')->call('act', 'unanswered')->assertSee('Alex Morgan')->assertSet('dialSeconds', 3);
    $this->travel(3)->seconds();
    $page->call('autoDial', 1)->assertSet('revision', 4)
        ->call('autoDial', 4)->call('act', 'endCall')->call('act', 'answered')->assertSee('Customer text')->assertSet('dialAt', null)
        ->set('message', 'We can discuss trim today')->call('act', 'reply')->assertSet('dialSeconds', 3)
        ->call('act', 'call')->call('act', 'endCall')->call('act', 'answered')->assertSee('Robin Chen')->assertSet('dialSeconds', 3);
    expect(app(PracticeSession::class)->read($this->setter)['state']['history'][0]['response'])->toBe(3)
        ->and(ContactAttempt::query()->count())->toBe(0);
    Http::assertNothingSent();
});

test('pause cancels only the current practice call and leaves manual dialing available', function () {
    $page = Livewire::actingAs($this->setter)->test('pages::marketing.practice-workspace')
        ->call('act', 'start')->call('act', 'pauseDial')->assertSet('dialAt', null);
    $this->travel(6)->seconds();
    $page->call('autoDial', 1)->assertSee('Start practice call')->call('act', 'call')
        ->call('act', 'endCall')->call('act', 'answered')->assertSet('dialSeconds', 3)
        ->call('act', 'break')->assertSet('dialAt', null)
        ->call('act', 'resume')->assertSet('dialAt', null)->assertSee('Start practice call');
    expect(app(PracticeSession::class)->read($this->setter)['state']['history'][0]['response'])->toBe(6);
});

test('reopening a practice call does not dial and a second tab can invalidate the first timer', function () {
    $first = Livewire::actingAs($this->setter)->test('pages::marketing.practice-workspace')->call('act', 'start');
    Livewire::actingAs($this->setter)->test('pages::marketing.practice-workspace')
        ->assertSet('dialAt', null)->call('act', 'break');
    $this->travel(4)->seconds();
    $first->call('autoDial', 1)->assertHasErrors('workspace');
    expect(app(PracticeSession::class)->read($this->setter)['state']['mode'])->toBe('break');
});

test('disabling practice auto-dial cancels pending timers and keeps future calls manual', function () {
    $actor = User::factory()->withRoleEverywhere(Role::Owner)->create();
    $settings = app(ChangeContactCenterSettings::class);
    $settings->autoDial($actor, 1, 8);
    $page = Livewire::actingAs($this->setter)->test('pages::marketing.practice-workspace')
        ->call('act', 'start')->assertSet('dialSeconds', 8);
    $this->travel(5)->seconds();
    $page->call('autoDial', 1)->assertSet('revision', 1);
    $settings->autoDial($actor, 2, 0);
    $this->travel(3)->seconds();
    $page->call('autoDial', 1)->assertSet('dialAt', null)->assertSee('Start practice call')
        ->call('act', 'call')->call('act', 'endCall')->call('act', 'answered')->assertSet('dialAt', null);
});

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
        ->call('act', 'call')->call('act', 'endCall')->call('act', 'unanswered')
        ->call('act', 'call')->call('act', 'endCall')->call('act', 'answered')
        ->set('message', 'We can call about trim today.')->call('act', 'fail')
        ->call('act', 'reply')->assertSee('Call today to discuss trim')
        ->call('act', 'call')->set('slot', '2026-10-08T15:00')->call('act', 'book')->assertHasNoErrors()
        ->call('act', 'reschedule')->assertHasErrors('workspace')
        ->call('act', 'endCall')->assertSee('After-call work')
        ->call('act', 'next')->assertHasErrors('workspace')
        ->call('act', 'reschedule')->assertHasNoErrors()
        ->assertSee('Callback moved to tomorrow')->assertSee('Robin Chen');
});

test('after-call work starts at hang-up and protects unfinished work even past the minute', function () {
    $page = Livewire::actingAs($this->setter)->test('pages::marketing.practice-workspace')
        ->call('act', 'start')->call('act', 'call')->assertDontSee('After-call work')
        ->call('act', 'answered')->assertHasErrors('workspace');
    $this->travel(25)->seconds();
    $page->call('act', 'endCall')->assertHasNoErrors()->assertSee('After-call work')
        ->assertViewHas('remaining', 60)->assertSet('dialAt', null)
        ->call('act', 'call')->assertHasErrors('workspace')
        ->call('act', 'skip')->assertHasErrors('workspace');
    $this->travel(51)->seconds();
    $page = Livewire::actingAs($this->setter)->test('pages::marketing.practice-workspace')
        ->assertViewHas('remaining', 9)->assertSee('Jamie Rivera')
        ->call('act', 'endCall')->assertHasErrors('workspace');
    $this->travel(14)->seconds();
    $page->call('autoDial', 3)->assertViewHas('remaining', -5)->assertSee('Jamie Rivera')
        ->assertSet('dialAt', null)->set('note', 'Confirm trim color')
        ->call('act', 'unanswered')->assertHasNoErrors()->assertSet('note', '')
        ->assertSee('65 s after-call work')->assertSee('Confirm trim color')
        ->assertSee('Alex Morgan')->assertSet('dialSeconds', 3);
});

test('a setter can finish early after booking in wrap-up and a queued break waits for the outcome', function () {
    $page = Livewire::actingAs($this->setter)->test('pages::marketing.practice-workspace')
        ->call('act', 'start')->call('act', 'call')->call('act', 'endCall')
        ->set('note', 'Bring color samples')->call('act', 'break')->assertSee('Cancel break');
    $this->travel(12)->seconds();
    $page->set('slot', '2026-10-08T15:00')->call('act', 'book')
        ->assertViewHas('remaining', 48)->assertSet('note', 'Bring color samples')
        ->assertSet('dialAt', null)->call('act', 'next')->assertHasNoErrors()
        ->assertSee('On break')->assertSee('12 s after-call work')->assertSee('Bring color samples')
        ->assertSet('dialAt', null)->call('act', 'resume')->assertSet('dialSeconds', 3);
});

test('practice painter days need eligible work, an open whole day and a deposit before confirmation', function () {
    Http::preventStrayRequests();
    $page = Livewire::actingAs($this->setter)->test('pages::marketing.practice-workspace')
        ->call('act', 'start')->assertSee('Conversation')->assertSee('Book an estimate')
        ->assertViewHas('canBook', false)->assertSee('0 XP')
        ->call('act', 'call')->set('slot', '2026-10-08')
        ->call('act', 'holdDay')->assertHasErrors('workspace')
        ->call('act', 'endCall')->call('act', 'unanswered')
        ->call('act', 'call')->set('slot', '2026-10-08')
        ->call('act', 'holdDay')->assertHasErrors('workspace')
        ->call('act', 'endCall')->call('act', 'answered')
        ->assertSee('Taylor Reed')->set('service', 'painter')->assertSee('8 AM – 5 PM')
        ->call('act', 'deposit')->assertHasErrors('workspace')
        ->set('slot', '2026-10-10')->call('act', 'holdDay')->assertHasErrors('slot')
        ->set('slot', '2026-10-08')->call('act', 'holdDay')->assertHasNoErrors()
        ->assertSee('Simulate deposit')->assertViewHas('painterCount', 0)
        ->call('act', 'next')->assertHasErrors('workspace');
    $this->travel(5)->minutes();
    $page->call('act', 'deposit')->assertHasErrors('workspace')->assertSee('hold expired')
        ->call('act', 'releaseDay')->set('slot', '2026-10-08')->call('act', 'holdDay')->assertHasNoErrors();
    $page = Livewire::actingAs($this->setter)->test('pages::marketing.practice-workspace')
        ->assertSee('Simulate deposit')->call('act', 'deposit')->assertHasNoErrors()
        ->assertViewHas('painterCount', 1)->assertViewHas('estimateCount', 0)
        ->assertSee('Painter for a Day booked')->call('act', 'next')
        ->assertSee('Call today to discuss trim')->assertSee('75% deposit simulated')
        ->call('act', 'call')->set('slot', '2026-10-09T09:00')->call('act', 'book')->assertHasErrors('workspace')
        ->call('act', 'endCall')->call('act', 'answered')->assertSee('Robin Chen')
        ->call('act', 'call')->call('act', 'endCall')->call('act', 'answered')
        ->assertSee('Jordan Lee')->call('act', 'call')->set('note', 'Hallway baseboards')
        ->set('service', 'painter')->set('slot', '2026-10-08')->call('act', 'holdDay')->assertHasErrors('slot')
        ->set('slot', '2026-10-09')->call('act', 'holdDay')->call('act', 'endCall')
        ->assertSet('note', 'Hallway baseboards')->call('act', 'deposit')
        ->call('act', 'next')->assertHasNoErrors()->assertSee('Hallway baseboards')
        ->assertViewHas('painterCount', 2)->assertViewHas('estimateCount', 0);
    expect(Appointment::query()->count())->toBe(0)->and(Lead::query()->count())->toBe(0);
    Http::assertNothingSent();
});
