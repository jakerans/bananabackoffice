<?php

use App\Actions\Attachments\AttachFile;
use App\Actions\Estimates\RemoveFromEstimate;
use App\Actions\Estimates\SaveEstimateMedia;
use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\Attachment;
use App\Models\AuditEvent;
use App\Models\EstimateArea;
use App\Models\Location;
use App\Models\User;
use App\Support\Attachments\EstimateMedia;
use Dom\HTMLDocument;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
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
    $this->page->set('mediaAudiences.'.$key, 'both')->call('saveEstimateMedia')->assertSee('study.pdf');
    expect(Attachment::count())->toBe(0);
    $this->page->call('commitRoom')->assertHasNoErrors();
    $area = $this->option->areas()->sole();
    $file = EstimateMedia::customer($this->option)->sole();
    expect(EstimateMedia::crew($this->option)->sole()->id)->toBe($file->id);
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
