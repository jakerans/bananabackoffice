<?php

use App\Actions\Estimates\EmailEstimate;
use App\Enums\AuditAction;
use App\Enums\ContactRole;
use App\Enums\Role;
use App\Models\AuditEvent;
use App\Models\Contact;
use App\Models\EstimateEmail;
use App\Models\Location;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $location = Location::factory()->create();
    $manager = User::factory()->withRoleAt(Role::LocationManager, $location)->create();
    $this->rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $lead = bookableLead($location, attributes: ['inquiry_name' => 'Original Customer', 'inquiry_email' => 'original@example.org']);
    bookAppointment($lead, $this->rep, $manager);
    $this->lead = $lead->refresh();
    $this->estimate = estimateFor($lead, $this->rep, ['Bedroom and Hall' => '1550']);
    $this->page = fn () => Livewire::actingAs($this->rep)->test('pages::leads.estimate', [
        'lead' => $this->lead, 'estimate' => $this->estimate,
    ]);
});

test('editing a shared contact keeps the inquiry and recipient unless explicitly chosen', function () {
    $person = $this->lead->contact;
    $roles = $this->lead->account->contactLinks()->sole()->roleLabels();
    ($this->page)()->call('openEstimateContact', 'edit')
        ->assertSet('contactForm.first_name', $person->first_name)
        ->set('contactForm.email', 'invalid')->call('saveEstimateContact')->assertHasErrors('contactForm.email')
        ->set('contactForm.email', 'shared@example.org')->call('saveEstimateContact')->assertHasNoErrors();

    expect($person->fresh()->email)->toBe('shared@example.org')
        ->and($this->lead->account->contactLinks()->sole()->roleLabels())->toBe($roles)
        ->and($this->estimate->fresh()->recipientEmail())->toBe('original@example.org')
        ->and($this->lead->fresh()->inquiry_email)->toBe('original@example.org')
        ->and(AuditEvent::where('action', AuditAction::ContactDetailsEdited)->count())->toBe(1);
});

test('an explicit estimate recipient closes old links without changing the original inquiry or another estimate', function () {
    $other = estimateFor($this->lead, $this->rep);
    $version = EmailEstimate::version($this->estimate, $this->estimate->options->sole());
    $previous = EstimateEmail::factory()->create([
        'estimate_id' => $this->estimate->id, 'sent_by' => $this->rep->id, 'to_address' => 'original@example.org', 'version' => $version,
    ]);
    $this->get($previous->customerUrl())->assertOk();
    $page = ($this->page)()->call('openEstimateContact', 'edit')
        ->set('contactForm.first_name', 'New')->set('contactForm.last_name', 'Recipient')
        ->set('contactForm.email', 'recipient@example.org')->set('useContactRecipient', true)
        ->call('saveEstimateContact')->assertHasNoErrors()->assertSee('New Recipient')
        ->assertDispatched('estimate-recipient-changed', name: 'New Recipient')
        ->call('openEstimateEmail')->assertSet('emailReview.address', 'recipient@example.org');

    $current = $this->estimate->fresh();
    expect($current->recipientName())->toBe('New Recipient')
        ->and($current->recipientEmail())->toBe('recipient@example.org')
        ->and($current->options->sole()->total_cents)->toBe(155000)
        ->and($other->fresh()->recipientEmail())->toBe('original@example.org')
        ->and($this->lead->fresh()->displayName())->toBe('Original Customer')
        ->and(AuditEvent::where('action', AuditAction::LeadEstimateRecipientChanged)->count())->toBe(1)
        ->and(EstimateEmail::count())->toBe(1);
    $this->get($previous->customerUrl())->assertGone();
    Livewire::actingAs($this->rep)->test('pages::leads.estimates')
        ->call('orderBy', 'contact')->set('search', 'recipient@example.org')
        ->assertSee('New Recipient')->assertDontSee('Original Customer');
    $this->get(route('leads.estimate', [$this->lead, $current]))->assertOk()
        ->assertSee('Open original inquiry for Original Customer')
        ->assertSeeInOrder(['data-test="estimate-breadcrumb"', '>New Recipient</a>'], false);
    $page->call('openEstimateContact', 'original')->call('saveEstimateContact')->assertHasNoErrors()
        ->assertDispatched('estimate-recipient-changed', name: null);
    expect($current->fresh()->recipientEmail())->toBe('original@example.org');
    $this->get($previous->customerUrl())->assertGone();
});

test('a new contact can be found and selected only from this account without relinking the lead', function () {
    $contactId = $this->lead->contact_id;
    $page = ($this->page)()->call('openEstimateContact', 'pick')->call('openEstimateContact', 'create')
        ->set('contactForm.first_name', 'Taylor')->set('contactForm.last_name', 'Example')
        ->set('contactForm.role', ContactRole::BillingContact->value)
        ->call('saveEstimateContact')->assertHasNoErrors()
        ->call('openEstimateContact', 'pick')->set('contactQuery', 'Taylor Example')->assertSee('Taylor Example');
    $person = $this->lead->account->contactLinks()->where('contact_id', '!=', $contactId)->sole()->contact;
    $page->call('openEstimateContact', 'swap', $person->id)
        ->set('contactForm.email', 'untrusted@example.org')->call('saveEstimateContact')->assertHasNoErrors();
    expect($this->estimate->fresh()->recipientName())->toBe('Taylor Example')
        ->and($this->estimate->fresh()->recipientEmail())->toBeNull()
        ->and($this->lead->fresh()->contact_id)->toBe($contactId);

    $stranger = Contact::factory()->create(['first_name' => 'Unrelated', 'last_name' => 'Customer']);
    ($this->page)()->call('openEstimateContact', 'pick')->set('contactQuery', 'Unrelated')
        ->assertDontSee('Unrelated Customer')->call('openEstimateContact', 'swap', $stranger->id)->assertNotFound();
});

test('selecting a new recipient in Send starts a clean draft only after confirmation', function () {
    $this->lead->contact->forceFill(['first_name' => 'Taylor', 'last_name' => 'Example', 'email' => 'taylor@example.org'])->save();
    $page = ($this->page)()->call('openEstimateEmail')->assertSee('Estimate Type')->assertSee('Estimator Info')
        ->set('estimateSubject', 'Message for original customer')->set('estimateMessage', 'Personal note for original customer')
        ->call('chooseEmailRecipient')->assertSet('contactReview.mode', 'pick')
        ->assertSee('taylor@example.org')->set('contactQuery', 'unmatched')->assertSee('No options')->assertDontSee('taylor@example.org')
        ->set('contactQuery', 'tay')->assertSee('taylor@example.org')
        ->call('openEstimateContact', 'swap', $this->lead->contact_id)->assertSee('resets your subject and message')
        ->call('closeEstimateContact')->assertSet('estimateMessage', 'Personal note for original customer')
        ->assertSet('emailReview.address', 'original@example.org');
    $review = $page->get('emailReview');
    $page->call('chooseEmailRecipient')->call('openEstimateContact', 'swap', $this->lead->contact_id)
        ->call('saveEstimateContact')->assertHasNoErrors()->assertSet('emailReview.address', 'taylor@example.org')
        ->assertSet('contactFromEmail', false)->assertSee('Taylor Example');
    expect($page->get('emailReview.id'))->not->toBe($review['id'])
        ->and($page->get('emailReview.version'))->not->toBe($review['version'])
        ->and($page->get('estimateSubject'))->not->toContain('original customer')
        ->and($page->get('estimateMessage'))->not->toContain('original customer')
        ->and($this->lead->fresh()->inquiry_email)->toBe('original@example.org')
        ->and(EstimateEmail::count())->toBe(0);
});

test('a stale Send window cannot approve a different recipient after pricing changes', function () {
    $page = ($this->page)()->call('openEstimateEmail')->call('chooseEmailRecipient')
        ->call('openEstimateContact', 'swap', $this->lead->contact_id);
    $this->estimate->forceFill(['hourly_rate_cents' => 20500])->save();
    $page->call('saveEstimateContact')->assertHasErrors('contactReview');
    expect($this->estimate->fresh()->recipientEmail())->toBe('original@example.org')
        ->and(EstimateEmail::count())->toBe(0);
});

test('an estimate archived during contact editing cannot change a shared person', function () {
    $page = ($this->page)()->call('openEstimateContact', 'edit')->set('contactForm.email', 'blocked@example.org');
    $this->estimate->forceFill(['archived_at' => now()])->save();
    $page->call('saveEstimateContact')->assertForbidden();
    expect($this->lead->contact->fresh()->email)->not->toBe('blocked@example.org');
});

test('a stale editor cannot overwrite a newer change to the shared contact', function () {
    $page = ($this->page)()->call('openEstimateContact', 'edit')->set('contactForm.email', 'old@example.org');
    $this->lead->contact->forceFill(['email' => 'latest@example.org'])->save();
    $page->call('saveEstimateContact')->assertHasErrors('contactReview');
    expect($this->lead->contact->fresh()->email)->toBe('latest@example.org');
});

test('job address edits retain the same property and require a fresh review', function () {
    $property = $this->lead->property;
    $previous = $this->estimate->options->sole()->scopeVersion();
    ($this->page)()->call('openEstimateContact', 'address')
        ->set('contactForm.street', '')->call('saveEstimateContact')->assertHasErrors('contactForm.street')
        ->set('contactForm.street', '100 Example Avenue')->call('saveEstimateContact')->assertHasNoErrors();
    expect($property->fresh()->address_line1)->toBe('100 Example Avenue')
        ->and($this->lead->fresh()->property_id)->toBe($property->id)
        ->and($this->estimate->fresh()->options->sole()->scopeVersion())->not->toBe($previous)
        ->and(AuditEvent::where('action', AuditAction::PropertyEdited)->count())->toBe(1);
});
