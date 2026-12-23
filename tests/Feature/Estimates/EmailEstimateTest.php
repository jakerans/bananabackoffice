<?php

use App\Actions\Attachments\AttachFile;
use App\Actions\Estimates\EmailEstimate;
use App\Actions\Estimates\SaveEstimateLineItem;
use App\Enums\AgreementEmailOutcome;
use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\Agreement;
use App\Models\AgreementWording;
use App\Models\AuditEvent;
use App\Models\EstimateEmail;
use App\Models\Location;
use App\Models\User;
use App\Support\Attachments\EstimateMedia;
use App\Support\Pricing\EstimateText;
use Dom\HTMLDocument;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Illuminate\View\View as BladeView;
use Livewire\Drawer\Utils;
use Livewire\Livewire;

beforeEach(function () {
    config([
        'mail.customers.enabled' => true,
        'mail.customers.to_anyone' => false,
        'mail.customers.test_domains' => ['example.org'],
        'mail.mailers.customers.transport' => 'array',
    ]);
    Storage::fake('files');
    $location = Location::factory()->create(['name' => 'West']);
    $manager = User::factory()->withRoleAt(Role::LocationManager, $location)->create();
    $this->rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $lead = bookableLead($location);
    bookAppointment($lead, $this->rep, $manager);
    $lead->refresh()->forceFill(['inquiry_email' => 'homeowner@example.org'])->save();
    $estimate = estimateFor($lead, $this->rep, ['Living room' => '1009']);
    $estimate->forceFill(['crew_note' => 'Crew only', 'internal_notes' => 'Internal only'])->save();
    $this->option = $estimate->options->sole();
    $this->doors = app(SaveEstimateLineItem::class)->handle($estimate, $this->option, null, [
        'name' => 'Doors', 'pricing' => 'price', 'price' => '290', 'scope_status' => 'optional',
    ], $this->rep);
    AgreementWording::factory()->create();
    $this->params = compact('lead', 'estimate');
    $this->page = fn () => Livewire::actingAs($this->rep)->test('pages::leads.estimate', $this->params);
    $this->send = function () use ($estimate) {
        $current = $estimate->fresh('options');

        return app(EmailEstimate::class)->handle($current, $current->options->sole()->id,
            EmailEstimate::version($current, $current->options->sole()), 'Review', 'Thanks', $this->rep);
    };
    $this->attach = fn (string $audience) => app(AttachFile::class)->handle($estimate, EstimateMedia::kind($this->option, $audience),
        UploadedFile::fake()->create($audience.'.pdf', 20, 'application/pdf'), 'update', $this->rep);
});

test('a different emailed total closes the link before any trial selection or signature', function () {
    $delivery = ($this->send)();
    $delivery->forceFill(['message' => [...$delivery->message, 'total' => $delivery->message['total'] - 1]])->save();
    $this->get($delivery->customerUrl())->assertGone();
    expect($delivery->fresh()->opened_at)->toBeNull();
});

test('prepared by uses the saved name and shared file captions follow the customer audience', function () {
    $estimate = $this->params['estimate'];
    $estimate->forceFill(['created_by_name' => 'Saved Estimator'])->save();
    $shared = ($this->attach)('customer');
    $shared->forceFill(['estimate_title' => 'Color chart', 'estimate_description' => 'See <b>page 2</b>'])->save();
    ($this->attach)('crew')->forceFill(['estimate_title' => 'Internal chart', 'estimate_description' => 'Team only'])->save();

    $page = ($this->page)()->call('openEstimateEmail');
    $composer = HTMLDocument::createFromString($page->html(), LIBXML_NOERROR)->querySelector('[data-test="estimate-composer"]');
    expect($composer->textContent)->toContain('Color chart', 'customer.pdf', 'See <b>page 2</b>')->not->toContain('Team only');
    $delivery = ($this->send)();
    $message = Mail::mailer('customers')->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
    expect($message->getHtmlBody())->toContain('Saved Estimator', 'Color chart', 'See &lt;b&gt;page 2&lt;/b&gt;')
        ->not->toContain('Internal chart', 'Team only', $this->rep->email)
        ->and($message->getTextBody())->toContain('Saved Estimator', 'Color chart')->not->toContain('Internal chart')
        ->and($message->getAttachments()[0]->getFilename())->toBe('customer.pdf')
        ->and($delivery->getRawOriginal('message'))->not->toContain('Color chart');
    auth()->logout();
    $this->get($delivery->customerUrl())->assertOk()
        ->assertSee('Prepared by')->assertSee('Saved Estimator')->assertDontSee($this->rep->email)
        ->assertSee('Color chart')->assertSee('See <b>page 2</b>')->assertDontSee('Team only');
    $shared->forceFill(['estimate_title' => 'Updated chart'])->save();
    $this->get($delivery->customerUrl())->assertGone();
    ($this->page)()->assertSee('Color chart')->assertSee('See <b>page 2</b>')->assertDontSeeHtml('See <b>page 2</b>');
});

test('a reviewed send uses the customer mailer and includes only the quoted work and explicitly shared files', function () {
    foreach (['private', 'customer', 'crew', 'both'] as $audience) {
        ($this->attach)($audience);
    }

    $page = ($this->page)()->call('openEstimateEmail')
        ->assertSee('homeowner@example.org')->assertSee('Send Estimate')
        ->set('estimateSubject', 'Room painting')
        ->set('estimateMessage', EstimateText::PREFIX.'<b>Your project</b><script>unsafe()</script>')
        ->call('sendEstimate')->assertHasNoErrors()->assertSee('Estimate sent');
    $message = Mail::mailer('customers')->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
    expect($message->getTo()[0]->getAddress())->toBe('homeowner@example.org')
        ->and($message->getReplyTo()[0]->getAddress())->toBe($this->rep->email)
        ->and($message->getFrom()[0]->getName())->toBe('Banana Painting West')
        ->and($message->getSubject())->toBe('Room painting')
        ->and($message->getHtmlBody())->toContain('<b>Your project</b>', 'Living room', 'Doors', '$1,009.00', '$290.00')
        ->not->toContain('Internal only', 'Crew only', 'unsafe()', '$1,299.00')
        ->and($message->getTextBody())->toContain('Your project', 'Doors', '$1,009.00', EstimateEmail::sole()->customerUrl())
        ->and($message->getHtmlBody())->toContain(e(EstimateEmail::sole()->customerUrl()))
        ->and(array_map(fn ($part) => $part->getFilename(), $message->getAttachments()))->toBe(['customer.pdf', 'both.pdf'])
        ->and($this->doors->refresh()->scope_status)->toBe('optional')
        ->and($this->params['estimate']->fresh()->proposal)->toBeNull()
        ->and(EstimateEmail::sole()->outcome)->toBe(AgreementEmailOutcome::Sent)
        ->and(AuditEvent::where('action', AuditAction::LeadEstimateEmailed)->sole()->after()['outcome'])->toBe('sent');

    ($this->page)()->assertSee('View Message')->assertSee('Room painting')->assertSeeHtml('<b>Your project</b>')->assertDontSee('unsafe()');
    expect(EstimateEmail::sole()->message['files'])->toBe(['customer.pdf', 'both.pdf'])
        ->and(EstimateEmail::sole()->getRawOriginal('message'))->not->toContain('Your project');

    $page->call('openEstimateEmail')->call('sendEstimate')->assertHasErrors('delivery');
    expect(EstimateEmail::count())->toBe(1);
});

test('estimate mail never bypasses the customer switch, recipient or test domain guard', function (bool $enabled, ?string $address, AgreementEmailOutcome $outcome) {
    Mail::fake();
    config(['mail.customers.enabled' => $enabled]);
    $this->params['lead']->forceFill(['inquiry_email' => $address])->save();
    ($this->page)()->call('openEstimateEmail')->call('sendEstimate')->assertHasErrors('delivery');
    Mail::assertNothingSent();
    expect(EstimateEmail::sole()->outcome)->toBe($outcome)
        ->and(AuditEvent::where('action', AuditAction::LeadEstimateEmailed)->sole()->after()['outcome'])->toBe($outcome->value);
})->with([
    [false, 'homeowner@example.org', AgreementEmailOutcome::SwitchedOff],
    [true, 'homeowner@example.net', AgreementEmailOutcome::TestAddressesOnly],
    [true, null, AgreementEmailOutcome::NoAddress],
]);

test('the composer and email use the estimate recipient without changing the inquiry', function () {
    $this->params['estimate']->forceFill(['recipient_name' => 'Taylor Recipient', 'recipient_email' => 'taylor@example.org'])->save();

    ($this->page)()->call('openEstimateEmail')->assertSet('emailReview.address', 'taylor@example.org')
        ->assertSeeHtml('data-placeholder="Taylor Recipient"')
        ->call('sendEstimate')->assertHasNoErrors();
    $message = Mail::mailer('customers')->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
    expect($message->getTo()[0]->getAddress())->toBe('taylor@example.org')
        ->and($message->getTo()[0]->getName())->toBe('Taylor Recipient')
        ->and($message->getHtmlBody())->toContain('Taylor Recipient')
        ->and($this->params['lead']->fresh()->inquiry_email)->toBe('homeowner@example.org');
});

test('a missing email for a chosen estimate recipient never falls back to the inquiry address', function () {
    Mail::fake();
    $this->params['estimate']->forceFill(['recipient_name' => 'Taylor Recipient', 'recipient_email' => null])->save();

    ($this->page)()->call('openEstimateEmail')->assertSet('emailReview.address', '')
        ->call('sendEstimate')->assertHasErrors('delivery')->assertSee('the estimate recipient has no email address');
    Mail::assertNothingSent();
    expect(EstimateEmail::sole()->to_address)->toBeNull();
});

test('a changed recipient, scope, terms or files invalidates the send review', function (string $change) {
    Mail::fake();
    $page = ($this->page)()->call('openEstimateEmail');
    match ($change) {
        'recipient' => $this->params['lead']->forceFill(['inquiry_email' => 'other@example.org'])->save(),
        'estimate recipient' => $this->params['estimate']->forceFill(['recipient_name' => 'Taylor Recipient', 'recipient_email' => 'taylor@example.org'])->save(),
        'scope' => $this->doors->forceFill(['scope_status' => 'added'])->save(),
        'terms' => AgreementWording::factory()->create(['version' => 2]),
        'file' => ($this->attach)('customer'),
    };

    $page->call('sendEstimate')->assertHasErrors('delivery');
    Mail::assertNothingSent();
    expect(EstimateEmail::count())->toBe(0);
})->with(['recipient', 'estimate recipient', 'scope', 'terms', 'file']);

test('the send action blocks unreviewed messages, invalid input and archived work', function () {
    Mail::fake();
    ($this->page)()->call('sendEstimate')->assertForbidden();
    ($this->page)()->call('openEstimateEmail')->set('estimateSubject', "Subject\r\nBcc: other@example.org")
        ->call('sendEstimate')->assertHasErrors('estimateSubject');
    ($this->page)()->call('openEstimateEmail')->set('estimateMessage', EstimateText::PREFIX.'<div><br></div>')
        ->call('sendEstimate')->assertHasErrors('estimateMessage');
    $page = ($this->page)()->call('openEstimateEmail');
    $this->params['estimate']->forceFill(['archived_at' => now()])->save();
    $page->call('sendEstimate')->assertForbidden();
    Mail::assertNothingSent();
});

test('a transport failure is reported as an unsuccessful attempt and preserves the draft for retry', function () {
    config(['mail.customers.mailer' => 'unconfigured-test-mailer']);
    ($this->page)()->call('openEstimateEmail')->set('estimateMessage', 'Please review.')->call('sendEstimate')
        ->assertHasErrors('delivery')->assertSet('estimateMessage', 'Please review.');
    expect(EstimateEmail::sole()->outcome)->toBe(AgreementEmailOutcome::Failed)
        ->and(EstimateEmail::sole()->message)->toBeNull();
});

test('previewing from the composer cannot save a trial choice', function () {
    Livewire::actingAs($this->rep)->withQueryParams(['composer' => 1])->test('pages::leads.estimate-present', $this->params)
        ->assertSet('composerPreview', true)->call('chooseExtra', $this->doors->scopeKey(), true)
        ->assertSee('$1,299')->assertDontSee('Save selection')->assertDontSee('Finish presentation')
        ->call('saveSelection')->assertForbidden();
    expect($this->doors->fresh()->scope_status)->toBe('optional');
});

test('an emailed link lets a guest try options and sign the reviewed amount once through the browser', function () {
    $lead = $this->params['lead'];
    $this->travelTo($lead->standingAppointment()->starts_at->addHour());
    $visit = runAppointment($lead, $this->rep);
    $this->params['estimate']->forceFill(['appointment_id' => $visit->id])->save();
    $delivery = ($this->send)();
    $this->travel(2)->days();
    $response = $this->get($delivery->customerUrl())->assertOk()->assertSee('Accept Estimate')
        ->assertDontSee('Internal only')->assertDontSee('Crew only')->assertDontSee('Exit Preview')
        ->assertDontSee('Save selection')->assertDontSee('Finish presentation');
    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($delivery->refresh()->opened_at)->not->toBeNull();
    $snapshot = Utils::extractAttributeDataFromHtml($response->getContent(), 'wire:snapshot');
    $add = sendLivewireAction($snapshot, 'chooseExtra', [$this->doors->scopeKey(), true])->assertOk();
    expect($add->json('components.0.effects.html'))->toContain('$1,299.00', 'Options Added')
        ->and($this->doors->fresh()->scope_status)->toBe('optional');
    $review = sendLivewireAction(json_decode($add->json('components.0.snapshot'), true), 'reviewAgreement')->assertOk();
    expect($review->json('components.0.effects.html'))->toContain('review-options', 'Options Added', '$1,299.00')->not->toContain('signature-pad');
    $reviewing = json_decode($review->json('components.0.snapshot'), true);
    sendLivewireAction($reviewing, 'sign', [[]])->assertForbidden();
    $removed = sendLivewireAction($reviewing, 'chooseReviewExtra', [$this->doors->scopeKey(), false])->assertOk();
    expect($removed->json('components.0.effects.html'))->toContain('data-test="review-total">$1,009.00', 'data-test="preview-total">$1,299.00');
    $cancel = sendLivewireAction(json_decode($removed->json('components.0.snapshot'), true), 'backToEstimate')->assertOk();
    expect($cancel->json('components.0.effects.html'))->toContain('$1,299.00')->not->toContain('review-options', 'signature-pad');
    sendLivewireAction(json_decode($cancel->json('components.0.snapshot'), true), 'continueToSignature')->assertForbidden();

    $review = sendLivewireAction($snapshot, 'reviewAgreement')->assertOk();
    $selected = sendLivewireAction(json_decode($review->json('components.0.snapshot'), true), 'chooseReviewExtra', [$this->doors->scopeKey(), true])->assertOk();
    $confirm = sendLivewireAction(json_decode($selected->json('components.0.snapshot'), true), 'continueToSignature')->assertOk();
    expect($confirm->json('components.0.effects.html'))->toContain('signature-pad', 'Signing will not charge you.', 'data-test="signature-price">$1,299.00')
        ->and($this->doors->fresh()->scope_status)->toBe('optional');
    $signing = json_decode($confirm->json('components.0.snapshot'), true);
    sendLivewireAction($signing, 'chooseReviewExtra', [$this->doors->scopeKey(), false])->assertForbidden();
    $signature = [array_map(fn (int $x) => [$x / 20, 0.4], range(1, 14))];
    $accepted = sendLivewireAction($signing, 'sign', [$signature], ['signerName' => 'Test Homeowner', 'agreed' => true])->assertOk();
    expect($accepted->json('components.0.effects.html'))->toContain('Estimate accepted', 'accepted-total', '$1,299.00', 'Deposit due on acceptance: $649.50', 'Signing did not charge you.', 'separate deposit invoice')
        ->not->toContain('Living room', 'signature-pad')
        ->and(Agreement::sole()->total_cents)->toBe(129900)
        ->and(Agreement::sole()->details['signature_method'])->toBe('drawn')
        ->and($this->doors->fresh()->scope_status)->toBe('added');
    sendLivewireAction($signing, 'sign', [$signature])->assertStatus(410);
    $this->get($delivery->customerUrl())->assertStatus(410);
    $this->assertGuest();
    $this->flushHeaders();
    ($this->page)()->assertSee('Estimate was Accepted')->assertSee('Estimate was Viewed')
        ->assertSee(route('leads.agreement', [$lead, Agreement::sole()]))
        ->assertSeeHtml('data-test="estimate-handoff"')
        ->assertSee(route('projects.handoff', Agreement::sole()->proposal->project))
        ->assertDontSeeHtml('data-test="sent-visit-notice"');
});

test('an emailed estimate records a typed signature only after review and explicit consent', function () {
    $lead = $this->params['lead'];
    $this->travelTo($lead->standingAppointment()->starts_at->addHour());
    $visit = runAppointment($lead, $this->rep);
    $this->params['estimate']->forceFill([
        'appointment_id' => $visit->id, 'deposit_flat_cents' => 0, 'recipient_name' => 'Taylor Recipient', 'recipient_email' => 'taylor@example.org',
    ])->save();
    $delivery = ($this->send)();
    $snapshot = Utils::extractAttributeDataFromHtml($this->get($delivery->customerUrl())->assertOk()->assertSee('Taylor Recipient')->getContent(), 'wire:snapshot');
    $review = sendLivewireAction($snapshot, 'reviewAgreement')->assertOk();
    $reviewing = json_decode($review->json('components.0.snapshot'), true);
    sendLivewireAction($reviewing, 'signTyped')->assertForbidden();
    $confirm = sendLivewireAction($reviewing, 'continueToSignature', [], ['signerName' => 'Prior name', 'agreed' => true])->assertOk();
    $signing = json_decode($confirm->json('components.0.snapshot'), true);
    expect($signing['data']['signerName'])->toBe('')->and($signing['data']['agreed'])->toBeFalse();
    $name = ['signerName' => 'Test Homeowner'];
    $missing = sendLivewireAction($signing, 'signTyped', [], $name)->assertOk();
    expect($missing->json('components.0.effects.html'))->toContain('read and agree');
    $blank = sendLivewireAction($signing, 'signTyped', [], ['signerName' => '  ', 'agreed' => true])->assertOk();
    expect($blank->json('components.0.effects.html'))->toContain('full name')
        ->and(Agreement::count())->toBe(0);
    $numeric = sendLivewireAction($signing, 'signTyped', [], ['signerName' => '123', 'agreed' => true])->assertOk();
    expect($numeric->json('components.0.effects.html'))->toContain('Type your full name to sign this estimate.')
        ->and(Agreement::count())->toBe(0);

    $accepted = sendLivewireAction($signing, 'signTyped', [], $name + ['agreed' => true])->assertOk();
    $agreement = Agreement::sole();
    expect($accepted->json('components.0.effects.html'))->toContain('Estimate accepted', 'accepted-total', '$1,009.00', 'No deposit is due', 'For scheduling questions')
        ->not->toContain('separate deposit invoice')
        ->and($agreement->hasTypedSignature())->toBeTrue()
        ->and($agreement->details['customer'])->toBe('Taylor Recipient')
        ->and($agreement->latestEmail->to_address)->toBe('taylor@example.org')
        ->and($agreement->signer_name)->toBe('Test Homeowner')
        ->and($agreement->signature)->toBe([])
        ->and($agreement->total_cents)->toBe(100900)
        ->and(AuditEvent::where('action', AuditAction::LeadAgreementSigned)->sole()->after()['signature_method'])->toBe('typed');
    sendLivewireAction($signing, 'signTyped', [], $name + ['agreed' => true])->assertStatus(410);
    $this->flushHeaders();
    ($this->page)()->assertSee('Typed signature')->assertSee('Test Homeowner');
    $this->get(route('leads.agreement', [$lead, $agreement]))->assertOk()->assertSee('Typed signature')->assertSee('Test Homeowner');
});

test('a guest can download a customer PDF with trial options without changing the saved estimate', function () {
    $this->params['estimate']->forceFill(['recipient_name' => 'Taylor Recipient', 'recipient_email' => 'taylor@example.org'])->save();
    $delivery = ($this->send)();
    $response = $this->get($delivery->customerUrl())->assertOk()
        ->assertSee('guest-print')->assertSee('guest-download')->assertSee('guest-more');
    $snapshot = Utils::extractAttributeDataFromHtml($response->getContent(), 'wire:snapshot');
    $add = sendLivewireAction($snapshot, 'chooseExtra', [$this->doors->scopeKey(), true])->assertOk();
    View::composer('partials.estimate-pdf', function (BladeView $view) {
        $this->documentData = $view->getData();
    });
    $download = sendLivewireAction(json_decode($add->json('components.0.snapshot'), true), 'downloadEstimate')
        ->assertOk()->json('components.0.effects.download');

    expect($download['name'])->toBe('banana-estimate-'.$this->params['estimate']->id.'.pdf')
        ->and($download['contentType'])->toBe('application/pdf')
        ->and(base64_decode($download['content'], true))->toStartWith('%PDF-')
        ->and(view('partials.estimate-pdf', $this->documentData)->render())->toContain('Taylor Recipient', 'Doors', '$1,299.00')
        ->not->toContain('Internal only', 'Crew only', 'Not included in your total.')
        ->and($this->doors->fresh()->scope_status)->toBe('optional');
    $this->assertGuest();
});

test('the sender sees the signing restriction and can open the correct report once the visit starts', function () {
    $lead = $this->params['lead'];
    $visit = $lead->standingAppointment();
    $this->params['estimate']->forceFill(['appointment_id' => $visit->id])->save();

    ($this->page)()->call('openEstimateEmail')->assertSee('Online signing requires a visit report')
        ->call('sendEstimate')->assertHasNoErrors()
        ->assertSeeHtml('data-test="sent-visit-notice"')->assertDontSee('Open visit report');
    $this->travelTo($visit->starts_at->copy()->addMinutes(10));
    ($this->page)()->assertSee('Open visit report')->assertSee(route('leads.report', [$lead, $visit]));
    expect($lead->fresh()->standingAppointment()->id)->toBe($visit->id);

    runAppointment($lead, $this->rep);
    ($this->page)()->call('openEstimateEmail')->assertDontSeeHtml('data-test="sent-visit-notice"')
        ->assertDontSeeHtml('data-test="send-visit-notice"');
});

test('the emailed view never makes a booked visit run or lets a guest skip review', function () {
    $delivery = ($this->send)();
    ($this->page)()->assertSet('documentStatus', 'Sent');
    auth()->logout();
    $response = $this->get($delivery->customerUrl())->assertOk()->assertDontSee('Accept Estimate');
    $snapshot = Utils::extractAttributeDataFromHtml($response->getContent(), 'wire:snapshot');
    sendLivewireAction($snapshot, 'reviewAgreement')->assertForbidden();
    sendLivewireAction($snapshot, 'sign', [[]])->assertForbidden();
    expect($this->params['lead']->standingAppointment())->not->toBeNull()
        ->and(Agreement::count())->toBe(0);
    $this->flushHeaders();
    ($this->page)()->assertSet('documentStatus', 'Viewed');
    $this->doors->forceFill(['scope_status' => 'added'])->save();
    ($this->page)()->assertSet('documentStatus', 'Draft');
});

test('an unsigned, replaced or expired invitation cannot expose the estimate', function () {
    $delivery = ($this->send)();
    $this->get(route('customer.estimate', $delivery))->assertForbidden();
    $this->get($delivery->customerUrl().'&extra=1')->assertForbidden();
    $this->travel(6)->minutes();
    $next = ($this->send)();
    $this->get($delivery->customerUrl())->assertStatus(410)->assertSee('Please reply to your estimator');
    $this->get($next->customerUrl())->assertOk();
    $this->travel(31)->days();
    $this->get($next->customerUrl())->assertForbidden()->assertSee('Please reply to your estimator')->assertDontSee('Settings');
});

test('a stale delivery is rejected even in a previously opened customer tab', function (string $change) {
    $delivery = ($this->send)();
    $response = $this->get($delivery->customerUrl())->assertOk();
    $snapshot = Utils::extractAttributeDataFromHtml($response->getContent(), 'wire:snapshot');
    match ($change) {
        'sender' => $this->rep->forceFill(['is_active' => false])->save(),
        'scope' => $this->doors->forceFill(['scope_status' => 'added'])->save(),
        'address' => $this->params['lead']->forceFill(['inquiry_email' => 'other@example.org'])->save(),
        'same address, new name' => $this->params['estimate']->forceFill(['recipient_name' => 'Taylor Recipient', 'recipient_email' => 'homeowner@example.org'])->save(),
        'archived' => $this->params['estimate']->forceFill(['archived_at' => now()])->save(),
        'wording' => AgreementWording::factory()->create(['version' => 2]),
    };
    sendLivewireAction($snapshot, 'chooseExtra', [$this->doors->scopeKey(), true])->assertStatus(410);
    sendLivewireAction($snapshot, 'downloadEstimate')->assertStatus(410);
    $this->get($delivery->customerUrl())->assertStatus(410);
})->with(['sender', 'scope', 'address', 'same address, new name', 'archived', 'wording']);

test('a confirmed guest decline closes the invitation once and records activity without deciding the sale', function () {
    $delivery = ($this->send)();
    $response = $this->get($delivery->customerUrl())->assertOk()->assertSee('guest-decline')->assertSee('guest-decline-mobile');
    $snapshot = Utils::extractAttributeDataFromHtml($response->getContent(), 'wire:snapshot');
    sendLivewireAction($snapshot, 'confirmDecline')->assertForbidden();
    $prompt = sendLivewireAction($snapshot, 'requestDecline')->assertOk();
    $confirming = json_decode($prompt->json('components.0.snapshot'), true);
    $cancel = sendLivewireAction($confirming, 'cancelDecline', updates: ['declineReason' => 'Changed my mind'])->assertOk();
    expect(json_decode($cancel->json('components.0.snapshot'), true)['data']['declineReason'])->toBe('');
    sendLivewireAction(json_decode($cancel->json('components.0.snapshot'), true), 'confirmDecline')->assertForbidden();
    expect($delivery->refresh()->declined_at)->toBeNull();

    $prompt = sendLivewireAction($snapshot, 'requestDecline')->assertOk();
    $confirming = json_decode($prompt->json('components.0.snapshot'), true);
    $declined = sendLivewireAction($confirming, 'confirmDecline')->assertOk();
    expect($declined->json('components.0.effects.html'))->toContain('estimate-declined')->not->toContain('Living room');
    sendLivewireAction($confirming, 'confirmDecline')->assertStatus(410);
    sendLivewireAction($snapshot, 'downloadEstimate')->assertStatus(410);
    $this->get($delivery->customerUrl())->assertStatus(410);
    $event = AuditEvent::where('action', AuditAction::LeadEstimateInvitationDeclined)->sole();
    expect($event->madeBy())->toBe('Customer estimate link')
        ->and(collect($event->after())->sortKeys()->all())->toBe(['delivery' => $delivery->id, 'estimate' => $delivery->estimate_id])
        ->and($delivery->refresh()->declined_at)->not->toBeNull()
        ->and($delivery->decline_reason)->toBeNull()
        ->and($delivery->outcome)->toBe(AgreementEmailOutcome::Sent)
        ->and($this->params['estimate']->fresh()->proposal)->toBeNull()
        ->and($this->params['lead']->standingAppointment())->not->toBeNull()
        ->and($this->doors->fresh()->scope_status)->toBe('optional')
        ->and(Agreement::count())->toBe(0);
    $this->flushHeaders();
    ($this->page)()->assertSee('Estimate was Declined')->assertSee('Estimate was Viewed')
        ->call('currentEstimateLink')->assertReturned(null);
});

test('a guest decline keeps the optional reason private and shows escaped text in staff activity', function () {
    $delivery = ($this->send)();
    $response = $this->get($delivery->customerUrl())->assertOk();
    $snapshot = Utils::extractAttributeDataFromHtml($response->getContent(), 'wire:snapshot');
    $prompt = sendLivewireAction($snapshot, 'requestDecline')->assertOk();
    $confirming = json_decode($prompt->json('components.0.snapshot'), true);

    $invalid = sendLivewireAction($confirming, 'confirmDecline', updates: ['declineReason' => str_repeat('a', 1001)])->assertOk();
    expect(json_decode($invalid->json('components.0.snapshot'), true)['memo']['errors'])->toHaveKey('declineReason')
        ->and($delivery->refresh()->declined_at)->toBeNull()
        ->and($delivery->decline_reason)->toBeNull();

    $reason = 'Waiting until <b>spring</b>';
    $retry = json_decode($invalid->json('components.0.snapshot'), true);
    $result = sendLivewireAction($retry, 'confirmDecline', updates: ['declineReason' => '  '.$reason.'  '])->assertOk();
    expect($delivery->refresh()->decline_reason)->toBe($reason)
        ->and($delivery->getRawOriginal('decline_reason'))->not->toContain('Waiting until')
        ->and($delivery->toArray())->not->toHaveKey('decline_reason')
        ->and($result->getContent())->not->toContain('Waiting until')
        ->and(AuditEvent::where('action', AuditAction::LeadEstimateInvitationDeclined)->sole()->after())
        ->toEqual(['delivery' => $delivery->id, 'estimate' => $delivery->estimate_id]);
    $this->flushHeaders();
    ($this->page)()->assertSee($reason)->assertDontSeeHtml($reason);
});

test('a stale guest decline cannot close a replacement invitation', function () {
    $first = ($this->send)();
    $response = $this->get($first->customerUrl())->assertOk();
    $snapshot = Utils::extractAttributeDataFromHtml($response->getContent(), 'wire:snapshot');
    $prompt = sendLivewireAction($snapshot, 'requestDecline')->assertOk();
    $this->travel(6)->minutes();
    $replacement = ($this->send)();
    sendLivewireAction(json_decode($prompt->json('components.0.snapshot'), true), 'confirmDecline',
        updates: ['declineReason' => 'Stale response'])->assertStatus(410);
    $this->get($replacement->customerUrl())->assertOk();
    expect($first->refresh()->declined_at)->toBeNull()
        ->and($first->decline_reason)->toBeNull()
        ->and($replacement->refresh()->decline_reason)->toBeNull()
        ->and($replacement->refresh()->declined_at)->toBeNull()
        ->and(AuditEvent::where('action', AuditAction::LeadEstimateInvitationDeclined)->count())->toBe(0);
});
