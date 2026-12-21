<?php

use App\Actions\Estimates\EmailEstimate;
use App\Actions\Estimates\RemoveFromEstimate;
use App\Actions\Estimates\SaveEstimateTemplate;
use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\Attachment;
use App\Models\AuditEvent;
use App\Models\EstimateEmail;
use App\Models\Location;
use App\Models\User;
use App\Support\Agreements\AgreementDetails;
use App\Support\Attachments\EstimateMedia;
use App\Support\Pricing\EstimateText;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('files');
    $this->travelTo('2026-10-07 14:00:00');
    $location = Location::factory()->create();
    $this->rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $lead = bookableLead($location);
    bookAppointment($lead, $this->rep, User::factory()->withRoleAt(Role::LocationManager, $location)->create());
    $lead->refresh()->forceFill(['inquiry_email' => 'homeowner@example.org'])->save();
    $this->estimate = $estimate = estimateFor($lead, $this->rep, ['Bedroom' => '200']);
    $this->option = $estimate->options->sole();
    $this->item = $this->option->lineItems()->sole();
    $this->page = Livewire::actingAs($this->rep)->test('pages::leads.estimate', compact('lead', 'estimate'));
    $this->stageFile = function (string $audience = 'both') {
        $this->page->call('openLineMedia')->set('mediaUploads', [UploadedFile::fake()->create('detail.pdf', 10, 'application/pdf')]);
        $key = EstimateMedia::uploadKey($this->page->get('mediaUploads')[0]);

        return $this->page->assertSet('mediaAudiences.'.$key, 'private')
            ->set('mediaAudiences.'.$key, $audience)->call('saveEstimateMedia')->assertHasNoErrors();
    };
});

test('empty line note fields preserve the version of previously sent estimates', function () {
    $version = EmailEstimate::version($this->estimate, $this->option);
    $row = $this->option->lineItems->sole();
    unset($row->client_note, $row->crew_note);
    expect(EmailEstimate::version($this->estimate, $this->option))->toBe($version);
    $row->client_note = 'A different scope';
    expect(EmailEstimate::version($this->estimate, $this->option))->not->toBe($version);
});

test('line uploads are staged, cancelled and committed together with validated notes and pricing', function () {
    $this->page->call('newLineItem')->set('lineItemForm.name', 'Doors');
    ($this->stageFile)()->assertSee('detail.pdf')->call('cancelLineItem')->assertSet('lineMedia', null);
    expect(Attachment::count())->toBe(0)->and(Storage::disk('files')->allFiles())->toBeEmpty();

    $this->page->call('newLineItem')->set('lineItemForm.name', 'Stairs')
        ->set('lineItemForm.crew_note', str_repeat('x', 501));
    ($this->stageFile)()->call('saveLineItem')->assertHasErrors('lineItemForm.crew_note');
    expect(Attachment::count())->toBe(0);
    $this->page->set('lineItemForm.crew_note', 'Bring a ladder')->set('lineItemForm.hours', '2')
        ->call('saveLineItem')->assertHasNoErrors();

    $item = $this->option->lineItems()->where('name', 'Stairs')->sole();
    expect(Attachment::sole()->kind)->toBe($item->scopeKey().':both')
        ->and($item->crew_note)->toBe('Bring a ladder')
        ->and(AuditEvent::where('action', AuditAction::AttachmentAdded)->count())->toBe(1)
        ->and($this->option->refresh()->total_cents)->toBe(30000);
});

test('a line file cannot be reassigned or attached from an outdated draft', function () {
    $this->page->call('newLineItem');
    ($this->stageFile)()->set('lineItemForm.id', $this->item->id)->call('saveLineItem')->assertForbidden();
    expect(Attachment::count())->toBe(0);

    $this->page = Livewire::actingAs($this->rep)->test('pages::leads.estimate', ['lead' => $this->estimate->lead, 'estimate' => $this->estimate])
        ->call('editLineItem', $this->item->id);
    ($this->stageFile)();
    $this->item->forceFill(['crew_note' => 'New instruction'])->save();
    $this->page->call('saveLineItem')->assertHasErrors('lineItemForm.attachment');
    expect(Attachment::count())->toBe(0)->and($this->item->refresh()->crew_note)->toBe('New instruction');
});

test('client notes and files follow the line while hidden, optional and archived work stays off crew documents', function () {
    $this->page->call('editLineItem', $this->item->id)
        ->set('lineItemForm.client_note', EstimateText::PREFIX.'<b>Protect the tile</b><script>bad()</script>')
        ->set('lineItemForm.crew_note', 'Bring a tarp')
        ->set('lineItemForm.hidden_on_work_order', true);
    ($this->stageFile)()->call('saveLineItem')->assertHasNoErrors()
        ->set('tab', 'work-order')->assertDontSee('Bring a tarp')->assertDontSee('detail.pdf');

    $option = $this->option->fresh();
    $estimate = $this->estimate->fresh();
    $files = EstimateMedia::customer($option);
    $details = app(AgreementDetails::class)->for($estimate->lead, $estimate, $option, null);
    expect($files->sole()->original_name)->toBe('detail.pdf')
        ->and(EstimateMedia::crew($option))->toBeEmpty()
        ->and($details['line_items'][0]['description'])->toContain('Protect the tile')->not->toContain('Bring a tarp', 'bad()');

    Livewire::actingAs($this->rep)->test('pages::leads.estimate-present', ['lead' => $estimate->lead, 'estimate' => $estimate])
        ->assertSeeHtml('<b>Protect the tile</b>')->assertSee('detail.pdf')->assertDontSee('Bring a tarp');
    $template = app(SaveEstimateTemplate::class)->handle($estimate, $option->id, $option->scopeVersion(), 'Bedroom', $this->rep);
    expect($template->scope['items'][0])->not->toHaveKeys(['client_note', 'crew_note', 'media']);

    $this->page->set('tab', 'estimate')->call('editLineItem', $this->item->id)
        ->set('lineItemForm.hidden_on_work_order', false)->call('saveLineItem')->assertHasNoErrors()
        ->set('tab', 'work-order')->assertSee('Bring a tarp')->assertSee('detail.pdf')->assertDontSee('Protect the tile')
        ->set('tab', 'estimate')->call('moveWork', 'optional', $this->item->scopeKey())->assertHasNoErrors();
    expect(EstimateMedia::crew($option->fresh()))->toBeEmpty()
        ->and(EstimateMedia::customer($option->fresh()))->toHaveCount(1)
        ->and($option->fresh()->workOrderItems())->toBeEmpty();
    $this->page->call('moveWork', 'archived', $this->item->scopeKey())->assertHasNoErrors();
    expect(EstimateMedia::customer($option->fresh()))->toBeEmpty();
    $this->page->call('editLineItem', $this->item->id)->assertForbidden();
});

test('private line attachments require a current customer grant and are retired when the line is removed', function () {
    $this->page->call('editLineItem', $this->item->id);
    ($this->stageFile)('private')->call('saveLineItem')->assertHasNoErrors();
    $file = Attachment::sole();
    $url = function () use ($file) {
        $estimate = $this->estimate->fresh();
        $delivery = EstimateEmail::factory()->create([
            'sent_by' => $this->rep->id, 'estimate_id' => $estimate->id, 'to_address' => $estimate->lead->inquiry_email,
            'version' => EmailEstimate::version($estimate, $estimate->options->sole()),
        ]);

        return URL::temporarySignedRoute('customer.estimate.file', $delivery->expiresAt(), ['delivery' => $delivery, 'file' => $file->id]);
    };
    $this->get($url())->assertNotFound();
    $this->page->call('editLineItem', $this->item->id)->call('openLineMedia')
        ->set('mediaAudiences.file-'.$file->id, 'customer')->call('saveEstimateMedia')->call('saveLineItem')->assertHasNoErrors();
    $shared = $url();
    $this->get($shared)->assertOk()->assertDownload('detail.pdf');
    app(RemoveFromEstimate::class)->handle($this->estimate, $this->item, $this->rep);
    $this->get($shared)->assertGone();
    expect($file->refresh()->isRemoved())->toBeTrue();
    Storage::disk('files')->assertExists($file->path);
});
