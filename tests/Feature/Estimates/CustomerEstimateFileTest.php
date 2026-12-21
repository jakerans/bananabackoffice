<?php

use App\Actions\Attachments\AttachFile;
use App\Actions\Attachments\RemoveAttachment;
use App\Actions\Estimates\EmailEstimate;
use App\Enums\Role;
use App\Models\Attachment;
use App\Models\EstimateEmail;
use App\Models\Location;
use App\Models\User;
use App\Support\Attachments\EstimateMedia;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

beforeEach(function () {
    Storage::fake('files');
    $location = Location::factory()->create();
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $lead = bookableLead($location);
    bookAppointment($lead, $rep, User::factory()->withRoleAt(Role::LocationManager, $location)->create());
    $lead->refresh()->forceFill(['inquiry_email' => 'homeowner@example.org'])->save();
    $estimate = estimateFor($lead, $rep, ['Bedroom' => '200']);
    $option = $estimate->options->sole();
    $this->rep = $rep;
    $this->contents = "%PDF-1.4\nSample scope";
    $attach = fn (string $audience, UploadedFile $file) => app(AttachFile::class)->handle(
        $estimate, EstimateMedia::kind($option, $audience), $file, 'update', $rep);
    $this->pdf = $attach('customer', UploadedFile::fake()->createWithContent('Scope.pdf', $this->contents));
    $this->image = $attach('both', UploadedFile::fake()->create('Paint.png', 1, 'image/png'));
    $this->private = $attach('private', UploadedFile::fake()->create('Notes.pdf', 1, 'application/pdf'));
    $this->crew = $attach('crew', UploadedFile::fake()->create('Crew.pdf', 1, 'application/pdf'));
    $this->delivery = EstimateEmail::factory()->create([
        'sent_by' => $rep->id, 'estimate_id' => $estimate->id, 'to_address' => $lead->inquiry_email,
        'version' => EmailEstimate::version($estimate, $option),
    ]);
    $this->url = fn (Attachment $file) => URL::temporarySignedRoute('customer.estimate.file',
        $this->delivery->expiresAt(), ['delivery' => $this->delivery, 'file' => $file->id]);
});

test('customer gallery links stream shared originals without staff access or storage URLs', function () {
    $files = EstimateMedia::customer($this->delivery->estimate->options->sole());
    $this->view('partials.estimate-media-gallery', ['delivery' => $this->delivery, 'files' => $files])
        ->assertSee(($this->url)($this->pdf))->assertSee(($this->url)($this->image))
        ->assertDontSee('Notes.pdf')->assertDontSee('Crew.pdf')
        ->assertDontSee(route('attachments.open', $this->pdf))->assertDontSee($this->pdf->path);

    $response = $this->get(($this->url)($this->pdf))->assertOk()->assertDownload('Scope.pdf')
        ->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Content-Type', 'application/pdf')->assertStreamedContent($this->contents);
    expect($response->headers->get('Cache-Control'))->toContain('no-store', 'private');
    $this->get(($this->url)($this->image))->assertOk()->assertHeader('Content-Type', 'image/png')
        ->assertHeader('Content-Disposition', 'inline; filename=Paint.png');
});

test('customer file access requires the original unexpired signature and a current audience grant', function () {
    $url = ($this->url)($this->pdf);
    $this->get(route('customer.estimate.file', [$this->delivery, $this->pdf]))->assertForbidden();
    $this->get($url.'&unexpected=1')->assertForbidden();
    $this->get(($this->url)($this->private))->assertNotFound();
    $this->get(($this->url)($this->crew))->assertNotFound();
    $other = estimateFor($this->delivery->estimate->lead, $this->rep);
    $outside = app(AttachFile::class)->handle($other, EstimateMedia::kind($other->options->sole(), 'customer'),
        UploadedFile::fake()->create('Other.pdf', 1, 'application/pdf'), 'update', $this->rep);
    $this->get(($this->url)($outside))->assertNotFound();
    $this->travelTo($this->delivery->expiresAt()->addMinute());
    $this->get($url)->assertForbidden();
});

test('removal invalidates an already issued file link while storage retains the removed file', function () {
    $url = ($this->url)($this->pdf);
    app(RemoveAttachment::class)->handle($this->pdf, 'Replaced', 'update', $this->rep);
    $this->get($url)->assertGone();
    Storage::disk('files')->assertExists($this->pdf->path);
});
