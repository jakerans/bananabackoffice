<?php

use App\Actions\Attachments\AttachFile;
use App\Actions\Attachments\RemoveAttachment;
use App\Actions\Estimates\EmailEstimate;
use App\Actions\Estimates\RemoveFromEstimate;
use App\Actions\Estimates\SaveEstimateMedia;
use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\Attachment;
use App\Models\AuditEvent;
use App\Models\EstimateArea;
use App\Models\EstimateEmail;
use App\Models\Location;
use App\Models\User;
use App\Support\Attachments\EstimateMedia;
use Dom\HTMLDocument;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('files');
    $location = Location::factory()->create();
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $lead = bookableLead($location);
    bookAppointment($lead, $rep, User::factory()->withRoleAt(Role::LocationManager, $location)->create());
    $this->rep = $rep;
    $this->estimate = estimateFor($lead->fresh(), $rep, ['Bedroom' => '200']);
    $this->option = $this->estimate->options->sole();
    $this->page = Livewire::actingAs($rep)->test('pages::leads.estimate', ['lead' => $lead, 'estimate' => $this->estimate]);
    $this->pdf = fn (string $name) => UploadedFile::fake()->create($name, 100, 'application/pdf');
});

test('the visit previews current option files and keeps each photo link scoped to the selected estimate', function () {
    $lead = $this->estimate->lead;
    $visit = $lead->standingAppointment();
    $second = estimateFor($lead, $this->rep, ['Trim' => '150']);
    $trim = $second->options->sole();
    $attach = app(AttachFile::class);
    $private = $attach->handle($this->estimate, EstimateMedia::kind($this->option, 'private'), ($this->pdf)('reference.pdf'), 'update', $this->rep);
    $crew = $attach->handle($second, EstimateMedia::kind($trim, 'crew'), ($this->pdf)('trim.pdf'), 'update', $this->rep);
    $removed = $attach->handle($second, EstimateMedia::kind($trim, 'both'), ($this->pdf)('discarded.pdf'), 'update', $this->rep);
    app(RemoveAttachment::class)->handle($removed, 'Added twice', 'update', $this->rep);

    $page = Livewire::actingAs($this->rep)->withQueryParams(['lead' => $lead->id, 'stage' => 'appointment', 'appointment' => $visit->id])
        ->test('pages::customers.journey', ['account' => $lead->account])
        ->assertSeeHtml('data-test="visit-file-option"')
        ->set('visitOptionId', $this->option->id)
        ->assertSee('reference.pdf')->assertSee(route('attachments.open', $private))->assertDontSee('trim.pdf')
        ->set('visitOptionId', $trim->id)
        ->assertSee('trim.pdf')->assertSee(route('attachments.open', $crew))->assertDontSee('discarded.pdf')->assertDontSee('reference.pdf')
        ->assertSee(route('leads.estimate', [$lead, $second, 'appointment' => $visit->id, 'option' => $trim->id]).'#estimate-photos');

    $other = bookableLead($lead->location);
    bookAppointment($other, $this->rep, User::factory()->withRoleAt(Role::LocationManager, $lead->location)->create(), time: '10:00');
    $foreign = estimateFor($other->fresh(), $this->rep)->options->sole();
    $page->set('visitOptionId', $foreign->id)->assertNotFound();
});

test('a read-only visit shows the four latest files with their audiences and links to the full estimate', function () {
    $lead = $this->estimate->lead;
    $visit = $lead->standingAppointment();
    $reader = User::factory()->withRoleAt(Role::SalesConsultant, $lead->location)->create();
    foreach (range(1, 5) as $number) {
        app(AttachFile::class)->handle($this->estimate, EstimateMedia::kind($this->option, 'private'),
            ($this->pdf)("walkthrough-{$number}.pdf"), 'update', $this->rep);
    }

    $this->actingAs($reader)->get(route('customers.journey', ['account' => $lead->account_id, 'lead' => $lead->id, 'stage' => 'appointment', 'appointment' => $visit->id]))
        ->assertOk()->assertSeeTextInOrder(['View in estimate', 'walkthrough-5.pdf', 'Staff only', 'walkthrough-4.pdf', 'walkthrough-3.pdf', 'walkthrough-2.pdf', 'See all files in estimate'])
        ->assertDontSee('walkthrough-1.pdf')->assertDontSee('Manage estimate photos')->assertDontSeeHtml('data-test="visit-file-option"');
});

test('staff must opt files in individually and only authorized staff can open private originals', function () {
    $this->page->call('openEstimateMedia')->assertSee('Select or drag and drop')
        ->set('mediaUploads', [($this->pdf)('private.pdf'), ($this->pdf)('product.pdf'), ($this->pdf)('crew.pdf')]);
    $uploads = $this->page->get('mediaUploads');
    $this->page->set('mediaAudiences.'.EstimateMedia::uploadKey($uploads[1]), 'customer')
        ->set('mediaAudiences.'.EstimateMedia::uploadKey($uploads[2]), 'crew')
        ->call('saveEstimateMedia')->assertHasNoErrors()->assertSee('private.pdf');

    expect(EstimateMedia::customer($this->option)->sole()->original_name)->toBe('product.pdf')
        ->and(EstimateMedia::crew($this->option)->sole()->original_name)->toBe('crew.pdf')
        ->and(AuditEvent::where('action', AuditAction::AttachmentAdded)->count())->toBe(3);
    $file = Attachment::where('original_name', 'private.pdf')->sole();
    Storage::disk('files')->assertExists($file->path);
    $this->actingAs($this->rep)->get(route('attachments.open', $file))->assertRedirectContains($file->path);
    $this->actingAs(User::factory()->withRoleAt(Role::LocationManager, Location::factory()->create())->create())
        ->get(route('attachments.open', $file))->assertForbidden();
});

test('captions follow each file and its audience without renaming originals or recording caption text in the audit log', function () {
    $this->page->call('openEstimateMedia')
        ->set('mediaUploads', [($this->pdf)('discard.pdf'), ($this->pdf)('scope.pdf'), ($this->pdf)('private.pdf')]);
    [, $shared, $private] = $this->page->get('mediaUploads');
    $key = EstimateMedia::uploadKey($shared);
    $this->page->set('mediaAudiences.'.$key, 'customer')
        ->set('mediaLabels.'.$key.'.title', '  Door <finish>  ')
        ->set('mediaLabels.'.$key.'.description', "Panel\n<script>bad()</script>")
        ->set('mediaLabels.'.EstimateMedia::uploadKey($private).'.title', 'Staff reference')
        ->call('discardMediaUpload', 0)
        ->call('saveEstimateMedia')->assertHasNoErrors()->assertSet('mediaLabels', []);

    $file = EstimateMedia::customer($this->option)->sole();
    expect($file->original_name)->toBe('scope.pdf')
        ->and($file->displayName())->toBe('Door <finish>')
        ->and($file->getRawOriginal('estimate_title'))->not->toContain('Door')
        ->and($file->getRawOriginal('estimate_description'))->not->toContain('Panel')
        ->and(EstimateMedia::crew($this->option))->toBeEmpty();
    $this->view('partials.estimate-media-gallery', ['files' => EstimateMedia::customer($this->option)])
        ->assertSee('Door <finish>')->assertSee('<script>bad()</script>')->assertDontSee('Staff reference')
        ->assertDontSee('<finish>', false)->assertDontSee('<script>bad()</script>', false);
    $audit = AuditEvent::where('action', AuditAction::LeadEstimateScopeChanged)->get();
    expect($audit->firstWhere('values_after.attachment', $file->id)->values_after)
        ->toMatchArray(['title_changed' => true, 'description_changed' => true]);
    expect($audit->toJson())->not->toContain('Door', 'Panel', 'Staff reference');
    $this->page->call('openEstimateMedia')
        ->assertSet('mediaLabels.file-'.$file->id.'.title', 'Door <finish>')
        ->assertSet('mediaLabels.file-'.$file->id.'.description', "Panel\n<script>bad()</script>");
});

test('caption edits retire customer links and prevent stale edits even after restoring the original name', function () {
    $this->estimate->lead->forceFill(['inquiry_email' => 'homeowner@example.org'])->save();
    $file = app(AttachFile::class)->handle($this->estimate, EstimateMedia::kind($this->option, 'customer'),
        ($this->pdf)('original.pdf'), 'update', $this->rep);
    $delivery = EstimateEmail::factory()->create([
        'estimate_id' => $this->estimate->id, 'sent_by' => $this->rep->id, 'to_address' => 'homeowner@example.org',
        'version' => EmailEstimate::version($this->estimate, $this->option),
    ]);
    $url = URL::temporarySignedRoute('customer.estimate.file', $delivery->expiresAt(), ['delivery' => $delivery, 'file' => $file->id]);
    $field = 'mediaLabels.file-'.$file->id.'.title';
    $this->page->call('openEstimateMedia')->call('saveEstimateMedia')->assertHasNoErrors();
    $this->get($url)->assertDownload('original.pdf');
    $stale = Livewire::actingAs($this->rep)->test('pages::leads.estimate', ['lead' => $this->estimate->lead, 'estimate' => $this->estimate])
        ->call('openEstimateMedia');
    $this->page->call('openEstimateMedia')->set($field, 'Replacement')->call('saveEstimateMedia')->assertHasNoErrors();
    $this->get($url)->assertGone();
    $stale->set($field, 'Stale')->call('saveEstimateMedia')->assertHasErrors('attachment');
    expect($file->fresh()->displayName())->toBe('Replacement');

    $this->page->call('openEstimateMedia')->set($field, ' ')->call('saveEstimateMedia')->assertHasNoErrors();
    expect($file->fresh()->displayName())->toBe('original.pdf');
    $this->get($url)->assertGone();
});

test('invalid captions cannot be staged with a line upload', function () {
    $this->page->call('newLineItem')->call('openLineMedia')->set('mediaUploads', [($this->pdf)('line.pdf')]);
    $field = 'mediaLabels.'.EstimateMedia::uploadKey($this->page->get('mediaUploads')[0]);
    $this->page->set($field.'.title', str_repeat('x', 256))->set($field.'.description', str_repeat('x', 2001))
        ->call('saveEstimateMedia')->assertHasErrors([$field.'.title', $field.'.description'])->assertSet('lineMedia', null)
        ->set($field, '')->call('saveEstimateMedia')->assertHasErrors($field)
        ->set($field, ['title' => "Line\nBreak", 'description' => 'Detail'])
        ->call('saveEstimateMedia')->assertHasErrors($field.'.title')
        ->set($field, ['title' => 'Line', 'description' => 'Detail', 'original_name' => 'another.pdf'])
        ->call('saveEstimateMedia')->assertHasErrors($field)->assertSet('lineMedia', null);
    expect(Storage::disk('files')->allFiles())->toBeEmpty();
});

test('line captions can be staged and reopened without persisting until the line is saved', function () {
    $item = $this->option->lineItems()->sole();
    $file = app(AttachFile::class)->handle($this->estimate, EstimateMedia::kind($item, 'crew'),
        ($this->pdf)('line.pdf'), 'update', $this->rep);
    $field = 'mediaLabels.file-'.$file->id.'.description';
    $this->page->call('editLineItem', $item->id)->call('openLineMedia')->set($field, 'Use a ladder')
        ->call('saveEstimateMedia')->assertHasNoErrors()->assertSee('Use a ladder')
        ->call('openLineMedia')->assertSet($field, 'Use a ladder')
        ->set($field, 'Discard')->call('cancelEstimateMedia');
    expect($file->fresh()->estimate_description)->toBeNull();

    $this->page->call('saveLineItem')->assertHasNoErrors();
    expect(EstimateMedia::crew($this->option)->sole()->estimate_description)->toBe('Use a ladder')
        ->and(EstimateMedia::customer($this->option))->toBeEmpty();
});

test('a file caption from another editor cannot be changed using a forged key', function () {
    $item = $this->option->lineItems()->sole();
    $file = app(AttachFile::class)->handle($this->estimate, EstimateMedia::kind($item, 'private'),
        ($this->pdf)('line.pdf'), 'update', $this->rep);
    $this->page->call('openEstimateMedia')
        ->set('mediaLabels.file-'.$file->id, ['title' => 'Wrong scope', 'description' => ''])
        ->call('saveEstimateMedia')->assertForbidden();
    expect($file->fresh()->estimate_title)->toBeNull();
});

test('the media editor previews saved photos through staff links and treats document names as text', function () {
    $attach = fn (UploadedFile $upload) => app(AttachFile::class)->handle(
        $this->estimate, EstimateMedia::kind($this->option, 'private'), $upload, 'update', $this->rep,
    );
    $photo = $attach(UploadedFile::fake()->create('wall.png', 1, 'image/png'));
    $document = $attach(($this->pdf)('guide <scope>.jpg'));

    $this->page->call('openEstimateMedia')->assertSee('Edit Media')->assertSee('guide <scope>.jpg')
        ->assertDontSeeHtml('<scope>')->assertDontSee($photo->path)->assertDontSee($document->path);
    $editor = HTMLDocument::createFromString($this->page->html(), LIBXML_NOERROR)->querySelector('[data-modal="estimate-media"]');
    expect($editor->querySelector('img[src="'.route('attachments.open', $photo).'"]'))->not->toBeNull();
    expect($editor->querySelector('a[href="'.route('attachments.open', $document).'"]'))->not->toBeNull();
    expect($editor->querySelector('img[src="'.route('attachments.open', $document).'"], iframe, object, embed'))->toBeNull();
});

test('room uploads and removals are staged until the same room is saved', function () {
    $this->page->call('newArea')->set('areaForm.name', 'Study')
        ->set('areaForm.width', '12')->set('areaForm.length', '12')->set('areaForm.height', '8')
        ->call('stageRoomDetails')->call('openEstimateMedia', true)
        ->set('mediaUploads', [($this->pdf)('study.pdf')]);
    $key = EstimateMedia::uploadKey($this->page->get('mediaUploads')[0]);
    $this->page->set('mediaAudiences.'.$key, 'both')->set('mediaLabels.'.$key.'.description', 'Study reference')
        ->call('saveEstimateMedia')->assertSee('study.pdf')->assertSee('Study reference');
    expect(Attachment::count())->toBe(0);
    $this->page->call('commitRoom')->assertHasNoErrors();
    $area = $this->option->areas()->sole();
    $file = EstimateMedia::customer($this->option)->sole();
    expect(EstimateMedia::crew($this->option)->sole()->id)->toBe($file->id)
        ->and($file->estimate_description)->toBe('Study reference');
    $this->page->call('editArea', $area->id)->call('openEstimateMedia', true)
        ->call('confirmMediaRemoval', $file->id)->call('removeEstimateMedia')->assertHasErrors('mediaReason')
        ->set('mediaReason', 'Wrong room')->call('removeEstimateMedia')
        ->call('saveEstimateMedia')->call('cancelRoom');
    expect($file->fresh()->isRemoved())->toBeFalse();
    $this->page->call('editArea', $area->id)->call('openEstimateMedia', true)
        ->call('confirmMediaRemoval', $file->id)->set('mediaReason', 'Wrong room')
        ->call('removeEstimateMedia')->call('saveEstimateMedia')->call('commitRoom')->assertHasNoErrors();
    expect($file->fresh()->removed_reason)->toBe('Wrong room');
    $this->actingAs($this->rep)->get(route('attachments.open', $file))->assertNotFound();
});

test('cancelled room uploads never enter the private disk and deleting an area retires its media', function () {
    $area = EstimateArea::factory()->for($this->option, 'option')->create(['name' => 'Study']);
    $upload = fn () => $this->page->call('editArea', $area->id)->call('openEstimateMedia', true)
        ->set('mediaUploads', [($this->pdf)('study.pdf')])->call('saveEstimateMedia');
    $upload()->call('cancelRoom');
    expect(Storage::disk('files')->allFiles())->toBeEmpty();
    $upload()->call('commitRoom')->assertHasNoErrors();
    app(RemoveFromEstimate::class)->handle($this->estimate, $area, $this->rep);
    expect(Attachment::sole()->isRemoved())->toBeTrue();
});

test('an invalid second attachment rolls back all private storage and audit records', function () {
    $draft = ['uploads' => [($this->pdf)('ok.pdf'), UploadedFile::fake()->create('no.txt', 1, 'text/plain')], 'audiences' => [], 'removals' => []];
    expect(fn () => app(SaveEstimateMedia::class)->handle($this->estimate, $this->option->id, $this->option->scopeVersion(), $draft, $this->rep))
        ->toThrow(ValidationException::class)
        ->and(Storage::disk('files')->allFiles())->toBeEmpty()
        ->and(Attachment::count())->toBe(0)
        ->and(AuditEvent::where('action', AuditAction::AttachmentAdded)->count())->toBe(0);
});

test('a stale estimate editor cannot overwrite visibility or attach files to changed work', function () {
    $this->page->call('openEstimateMedia')->set('mediaUploads', [($this->pdf)('review.pdf')]);
    $this->option->forceFill(['name' => 'New scope'])->save();
    $this->page->call('saveEstimateMedia')->assertHasErrors('attachment');
    expect(Attachment::count())->toBe(0);
});

test('a file stays with its room and is suppressed for archived rooms and unselected crew work', function () {
    $area = EstimateArea::factory()->for($this->option, 'option')->create(['name' => 'Study', 'scope_status' => 'optional']);
    $this->page->call('editArea', $area->id)->call('openEstimateMedia', true)
        ->set('mediaUploads', [($this->pdf)('discard.pdf'), ($this->pdf)('colors.pdf')]);
    $key = EstimateMedia::uploadKey($this->page->get('mediaUploads')[1]);
    $this->page->assertSet('mediaAudiences.'.$key, 'private')
        ->set('mediaAudiences.'.$key, 'both')->call('discardMediaUpload', 0)
        ->call('saveEstimateMedia')->call('commitRoom')->assertHasNoErrors();

    $file = EstimateMedia::customer($this->option)->sole();
    expect($file->original_name)->toBe('colors.pdf')
        ->and(EstimateMedia::crew($this->option))->toBeEmpty();
    $this->page->call('moveWork', 'added', $area->scopeKey())->assertHasNoErrors();
    expect(EstimateMedia::crew($this->option->fresh())->sole()->id)->toBe($file->id);
    $this->page->call('moveWork', 'archived', $area->scopeKey())->assertHasNoErrors();
    expect(EstimateMedia::crew($this->option->fresh()))->toBeEmpty()
        ->and(EstimateMedia::customer($this->option->fresh()))->toBeEmpty();
});

test('a room cannot remove an attachment from another room', function () {
    $area = EstimateArea::factory()->for($this->option, 'option')->create();
    $other = EstimateArea::factory()->for($this->option, 'option')->create();
    $this->page->call('editArea', $area->id)->call('openEstimateMedia', true)
        ->set('mediaUploads', [($this->pdf)('colors.pdf')])
        ->call('saveEstimateMedia')->call('commitRoom')->assertHasNoErrors();
    $file = Attachment::sole();
    $this->page->call('editArea', $other->id)->call('openEstimateMedia', true)
        ->call('confirmMediaRemoval', $file->id)->assertForbidden();
    expect($file->fresh()->isRemoved())->toBeFalse();
});
