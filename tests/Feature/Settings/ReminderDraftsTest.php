<?php

use App\Actions\ContactCenter\ChangeContactCenterSettings;
use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\AuditEvent;
use App\Models\ContactCenterSettings;
use App\Models\Location;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

test('a leader can prepare separate reminders without scheduling delivery or changing calling rules', function () {
    $leader = User::factory()->withRoleEverywhere(Role::Leadership)->create();
    $this->actingAs($leader)->get(route('settings.contact_center', ['view' => 'automations']))
        ->assertOk()->assertSee('Delivery off')->assertSee('First 4 of 12 attempts');
    Mail::fake();
    Notification::fake();
    Queue::fake();

    $draft = Livewire::withQueryParams(['view' => 'automations'])->actingAs($leader)->test('pages::settings.contact-center')
        ->set('reminderEvent', 'visit')->set('hours.visit', '18')->set('messages.visit', 'See you soon, {first_name}.')
        ->call('saveDraft')->assertHasNoErrors()
        ->call('saveDraft')->assertHasNoErrors()
        ->set('reminderEvent', 'invoice')->set('hours.invoice', '72')
        ->call('saveDraft')->assertHasNoErrors();

    expect(ContactCenterSettings::current()->version)->toBe(3);
    expect(AuditEvent::query()->where('action', AuditAction::ContactCenterReminderDraftChanged)->count())->toBe(2);
    expect(DB::table('contact_center_settings')->where('version', 3)->value('reminder_drafts'))->not->toContain('See you soon');
    app(ChangeContactCenterSettings::class)->holdLength($leader, 3, 10);
    $draft->set('hours.invoice', '90')->call('saveDraft')->assertHasErrors('version')
        ->assertSet('hours.invoice', '72');
    $settings = ContactCenterSettings::current();
    expect($settings->reminder_drafts['visit'])->toBe(['hours' => 18, 'message' => 'See you soon, {first_name}.'])
        ->and($settings->reminder_drafts['invoice']['hours'])->toBe(72)
        ->and($settings->totalAttempts())->toBe(12);
    Mail::assertNothingSent();
    Mail::assertNothingQueued();
    Notification::assertNothingSent();
    Queue::assertNothingPushed();
});

test('an invalid event, timing or unsupported placeholder cannot become a reminder', function () {
    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create();
    Livewire::withQueryParams(['view' => 'automations'])->actingAs($owner)->test('pages::settings.contact-center')
        ->set('messages.lead', 'Show {margin}')->set('hours.lead', '-1')
        ->call('saveDraft')->assertHasErrors(['reminderMessage', 'reminderHours']);

    expect(fn () => app(ChangeContactCenterSettings::class)->reminderDraft($owner, 1, 'other', '2', 'Test'))
        ->toThrow(ValidationException::class);
    expect(ContactCenterSettings::current()->version)->toBe(1);
});

test('a location grant cannot change company reminder drafts', function () {
    $manager = User::factory()->withRoleAt(Role::Leadership, Location::factory()->create())->create();
    $this->actingAs($manager)->get(route('settings.contact_center', ['view' => 'automations']))->assertForbidden();
    expect(fn () => app(ChangeContactCenterSettings::class)->reminderDraft($manager, 1, 'lead', '2', 'Example'))
        ->toThrow(AuthorizationException::class);
});
