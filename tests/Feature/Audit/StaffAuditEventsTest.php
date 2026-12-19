<?php

use App\Actions\Leads\ReleaseUnworkableAssignments;
use App\Actions\Staff\DeactivateStaffMember;
use App\Actions\Staff\RevokeAccess;
use App\Enums\AuditAction;
use App\Enums\GrantScope;
use App\Enums\Role;
use App\Models\AccessGrant;
use App\Models\AuditEvent;
use App\Models\Location;
use App\Models\User;
use App\Notifications\StaffInvitation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/**
 * Put recorded values in a fixed order before comparing them.
 *
 * MySQL does not keep the order in which fields were stored, so nothing may
 * depend on it; the values themselves are still compared exactly.
 *
 * @param  array<string, mixed>  $values
 * @return array<string, mixed>
 */
function byField(array $values): array
{
    ksort($values);

    return $values;
}

test('granting a role at a location records who granted what to whom, and where', function () {
    $lakeview = Location::factory()->create(['name' => 'Lakeview']);
    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create(['name' => 'Olive Owner']);
    $staff = User::factory()->create();

    Livewire::actingAs($owner)
        ->test('pages::settings.user', ['user' => $staff])
        ->set('role', Role::SalesConsultant->value)
        ->set('scope', GrantScope::Location->value)
        ->set('locationId', $lakeview->id)
        ->call('grant')
        ->assertHasNoErrors();

    $event = AuditEvent::query()->sole();

    expect($event->action)->toBe(AuditAction::StaffAccessGranted);
    expect($event->actor->is($owner))->toBeTrue();
    expect($event->actor_name)->toBe('Olive Owner');
    expect($event->subject->is($staff))->toBeTrue();
    expect($event->location->is($lakeview))->toBeTrue();
    expect($event->before())->toBe([]);
    expect(byField($event->after()))->toBe(byField([
        'role' => 'sales_consultant',
        'scope' => 'location',
        'location_id' => $lakeview->id,
        'location' => 'Lakeview',
    ]));
});

test('granting a role across all locations records no location', function () {
    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create();
    $staff = User::factory()->create();

    Livewire::actingAs($owner)
        ->test('pages::settings.user', ['user' => $staff])
        ->set('role', Role::CallCenterAgent->value)
        ->set('scope', GrantScope::AllLocations->value)
        ->call('grant')
        ->assertHasNoErrors();

    $event = AuditEvent::query()->sole();

    expect($event->location_id)->toBeNull();
    expect(byField($event->after()))->toBe(byField([
        'role' => 'call_center_agent',
        'scope' => 'all_locations',
        'location_id' => null,
        'location' => null,
    ]));
});

test('a grant that is refused records nothing', function () {
    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create();
    $staff = User::factory()->withRoleEverywhere(Role::CallCenterAgent)->create();

    Livewire::actingAs($owner)
        ->test('pages::settings.user', ['user' => $staff])
        ->set('role', Role::CallCenterAgent->value)
        ->set('scope', GrantScope::AllLocations->value)
        ->call('grant')
        ->assertHasErrors('role');

    expect(AuditEvent::query()->count())->toBe(0);
});

test('removing access records what was removed, which the deleted grant can no longer show', function () {
    $lakeview = Location::factory()->create(['name' => 'Lakeview']);
    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create();
    $staff = User::factory()->withRoleAt(Role::SalesConsultant, $lakeview)->create();
    $grant = $staff->accessGrants()->sole();

    Livewire::actingAs($owner)
        ->test('pages::settings.user', ['user' => $staff])
        ->call('revoke', $grant->id)
        ->assertHasNoErrors();

    expect(AccessGrant::query()->whereKey($grant->id)->exists())->toBeFalse();

    $event = AuditEvent::query()->sole();

    expect($event->action)->toBe(AuditAction::StaffAccessRevoked);
    expect($event->actor->is($owner))->toBeTrue();
    expect($event->subject->is($staff))->toBeTrue();
    expect($event->location->is($lakeview))->toBeTrue();
    expect($event->after())->toBe([]);
    expect(byField($event->before()))->toBe(byField([
        'role' => 'sales_consultant',
        'scope' => 'location',
        'location_id' => $lakeview->id,
        'location' => 'Lakeview',
    ]));
});

test('a removal that is refused records nothing', function () {
    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create();

    Livewire::actingAs($owner)
        ->test('pages::settings.user', ['user' => $owner])
        ->call('revoke', $owner->accessGrants()->sole()->id)
        ->assertHasErrors('grant');

    expect(AuditEvent::query()->count())->toBe(0);
});

test('deactivating and reactivating a staff member records each, with who did it', function () {
    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create();
    $staff = User::factory()->create();

    $page = Livewire::actingAs($owner)->test('pages::settings.user', ['user' => $staff]);

    $page->call('deactivate')->assertHasNoErrors();

    $deactivated = AuditEvent::query()->sole();

    expect($deactivated->action)->toBe(AuditAction::StaffDeactivated);
    expect($deactivated->actor->is($owner))->toBeTrue();
    expect($deactivated->subject->is($staff))->toBeTrue();

    $page->call('reactivate')->assertHasNoErrors();

    $reactivated = AuditEvent::query()->latest('id')->firstOrFail();

    expect(AuditEvent::query()->count())->toBe(2);
    expect($reactivated->action)->toBe(AuditAction::StaffReactivated);
    expect($reactivated->actor->is($owner))->toBeTrue();
    expect($reactivated->subject->is($staff))->toBeTrue();
});

test('a deactivation that is refused records nothing', function () {
    $onlyOwner = User::factory()->withRoleEverywhere(Role::Owner)->create();

    expect(fn () => app(DeactivateStaffMember::class)->handle($onlyOwner))
        ->toThrow(ValidationException::class);

    expect($onlyOwner->fresh()->is_active)->toBeTrue();
    expect(AuditEvent::query()->count())->toBe(0);
});

test('deactivating someone who is already deactivated records nothing more', function () {
    $staff = User::factory()->inactive()->create();

    app(DeactivateStaffMember::class)->handle($staff);

    expect(AuditEvent::query()->count())->toBe(0);
});

test('a stale access change cannot remove the last owner after they verify their address', function (string $change) {
    $owner = User::factory()->unverified()->withRoleEverywhere(Role::Owner)->create();
    $grant = $owner->accessGrants()->sole()->setRelation('user', $owner);
    $other = User::factory()->withRoleEverywhere(Role::Owner)->create();

    $owner->fresh()->markEmailAsVerified();
    app(RevokeAccess::class)->handle($other->accessGrants()->sole());

    $remove = fn () => $change === 'deactivate'
        ? app(DeactivateStaffMember::class)->handle($owner)
        : app(RevokeAccess::class)->handle($grant);
    expect($remove)->toThrow(ValidationException::class, 'This is the only Owner who can sign in.');
    expect(User::query()->usableOwners()->sole()->is($owner))->toBeTrue();
    expect(AuditEvent::query()->sole()->subject->is($other))->toBeTrue();
})->with(['deactivate', 'revoke']);

test('failed assignment cleanup rolls back both the staff change and its audit event', function (string $change) {
    $staff = User::factory()->withRoleEverywhere(Role::SalesConsultant)->create();
    $grant = $staff->accessGrants()->sole();
    $this->mock(ReleaseUnworkableAssignments::class)->shouldReceive('handle')->once()
        ->andReturnUsing(function () use ($staff, $change): never {
            expect(AuditEvent::query()->sole()->subject->is($staff))->toBeTrue();
            expect($staff->fresh()->is_active)->toBe($change !== 'deactivate');
            expect($staff->accessGrants()->exists())->toBe($change !== 'revoke');

            throw new RuntimeException('Assignment cleanup failed.');
        });

    $remove = fn () => $change === 'deactivate'
        ? app(DeactivateStaffMember::class)->handle($staff)
        : app(RevokeAccess::class)->handle($grant);
    expect($remove)->toThrow(RuntimeException::class, 'Assignment cleanup failed.');
    expect(AuditEvent::query()->count())->toBe(0);
    expect($staff->fresh()->is_active)->toBeTrue();
    expect($staff->accessGrants()->sole()->is($grant))->toBeTrue();
})->with(['deactivate', 'revoke']);

test('two open staff records produce one audit event for the same deactivation', function () {
    $staff = User::factory()->create();
    $otherTab = $staff->fresh();

    app(DeactivateStaffMember::class)->handle($staff);
    app(DeactivateStaffMember::class)->handle($otherTab);

    expect($staff->fresh()->is_active)->toBeFalse();
    expect(AuditEvent::query()->sole()->action)->toBe(AuditAction::StaffDeactivated);
});

test('revoking the same grant twice cannot record the removal twice', function () {
    $staff = User::factory()->withRoleEverywhere(Role::SalesConsultant)->create();
    $grant = $staff->accessGrants()->sole();
    $otherTab = $grant->fresh();

    app(RevokeAccess::class)->handle($grant);
    expect(fn () => app(RevokeAccess::class)->handle($otherTab))->toThrow(ValidationException::class, 'This access has already been removed.');

    expect($staff->accessGrants()->count())->toBe(0);
    expect(AuditEvent::query()->sole()->action)->toBe(AuditAction::StaffAccessRevoked);
});

test('inviting a staff member records who invited whom', function () {
    Notification::fake();

    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create();

    Livewire::actingAs($owner)
        ->test('pages::settings.users')
        ->set('name', 'Sam Sales')
        ->set('email', 'Sam@Example.com')
        ->call('invite')
        ->assertHasNoErrors();

    $event = AuditEvent::query()->sole();

    expect($event->action)->toBe(AuditAction::StaffInvited);
    expect($event->actor->is($owner))->toBeTrue();
    expect($event->subject->is(User::query()->where('email', 'sam@example.com')->sole()))->toBeTrue();
    expect(byField($event->after()))->toBe(byField(['name' => 'Sam Sales', 'email' => 'sam@example.com']));
});

test('an invitation that could not be sent records nothing', function () {
    useFailingMailer();

    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create();

    Livewire::actingAs($owner)
        ->test('pages::settings.users')
        ->set('name', 'Sam Sales')
        ->set('email', 'sam@example.com')
        ->call('invite')
        ->assertHasErrors('email');

    expect(User::query()->where('email', 'sam@example.com')->exists())->toBeFalse();
    expect(AuditEvent::query()->count())->toBe(0);
});

test('resending an invitation records who resent it and for whom, and never the link', function () {
    Notification::fake();

    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create(['name' => 'Olive Owner']);
    $staff = User::factory()->invited()->create();

    $this->freezeSecond();

    Livewire::actingAs($owner)
        ->test('pages::settings.user', ['user' => $staff])
        ->call('resendInvitation')
        ->assertHasNoErrors();

    $event = AuditEvent::query()->sole();

    expect($event->action)->toBe(AuditAction::StaffInvitationResent);
    expect($event->actor->is($owner))->toBeTrue();
    expect($event->actor_name)->toBe('Olive Owner');
    expect($event->subject->is($staff))->toBeTrue();
    expect($event->created_at->equalTo(now()))->toBeTrue();
    expect($event->values_before)->toBeNull();
    expect($event->values_after)->toBeNull();
    expect($event->reason)->toBeNull();

    Notification::assertSentTo($staff, StaffInvitation::class, function (StaffInvitation $invitation) {
        $everythingRecorded = json_encode(DB::table('audit_events')->get());

        expect($everythingRecorded)->not->toContain($invitation->token);
        expect($everythingRecorded)->not->toContain('invitation/');

        return true;
    });
});

test('a resend that could not be sent records nothing', function () {
    useFailingMailer();

    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create();
    $staff = User::factory()->invited()->create();

    Livewire::actingAs($owner)
        ->test('pages::settings.user', ['user' => $staff])
        ->call('resendInvitation')
        ->assertOk();

    expect(AuditEvent::query()->count())->toBe(0);
});

test('accepting an invitation records it, with the person themself as the one acting', function () {
    $staff = User::factory()->invited()->create();

    $this->post(route('invitation.store'), [
        'token' => Password::broker('invitations')->createToken($staff),
        'email' => $staff->email,
        'password' => 'a-long-passphrase',
        'password_confirmation' => 'a-long-passphrase',
    ])->assertSessionHasNoErrors();

    $event = AuditEvent::query()->sole();

    expect($event->action)->toBe(AuditAction::StaffInvitationAccepted);
    expect($event->actor->is($staff))->toBeTrue();
    expect($event->subject->is($staff))->toBeTrue();
});

test('an invitation link that is refused records nothing', function () {
    $staff = User::factory()->invited()->create();

    $this->post(route('invitation.store'), [
        'token' => 'not-the-real-token',
        'email' => $staff->email,
        'password' => 'a-long-passphrase',
        'password_confirmation' => 'a-long-passphrase',
    ])->assertSessionHasErrors('email');

    expect(AuditEvent::query()->count())->toBe(0);
});

test('an invited person who sets their password through password reset is recorded as accepting', function () {
    $staff = User::factory()->invited()->create();

    $this->post(route('password.update'), [
        'token' => Password::broker()->createToken($staff),
        'email' => $staff->email,
        'password' => 'a-long-passphrase',
        'password_confirmation' => 'a-long-passphrase',
    ])->assertSessionHasNoErrors();

    $event = AuditEvent::query()->sole();

    expect($event->action)->toBe(AuditAction::StaffInvitationAccepted);
    expect($event->actor->is($staff))->toBeTrue();
    expect($event->subject->is($staff))->toBeTrue();
});

test('an ordinary password reset records nothing', function () {
    $staff = User::factory()->create();

    $this->post(route('password.update'), [
        'token' => Password::broker()->createToken($staff),
        'email' => $staff->email,
        'password' => 'a-long-passphrase',
        'password_confirmation' => 'a-long-passphrase',
    ])->assertSessionHasNoErrors();

    expect(AuditEvent::query()->count())->toBe(0);
});

test('creating the first owner from the command line records the access with nobody as the actor', function () {
    $this->artisan('backoffice:create-owner')
        ->expectsQuestion('Full name', 'Olive Owner')
        ->expectsQuestion('Email address', 'olive@example.com')
        ->expectsQuestion('Password', 'a-long-passphrase')
        ->expectsQuestion('Confirm password', 'a-long-passphrase')
        ->assertSuccessful();

    $event = AuditEvent::query()->sole();

    expect($event->action)->toBe(AuditAction::StaffAccessGranted);
    expect($event->actor_id)->toBeNull();
    expect($event->actor_name)->toBeNull();
    expect($event->subject->is(User::query()->sole()))->toBeTrue();
    expect(byField($event->after()))->toBe(byField([
        'role' => 'owner',
        'scope' => 'all_locations',
        'location_id' => null,
        'location' => null,
    ]));
});
