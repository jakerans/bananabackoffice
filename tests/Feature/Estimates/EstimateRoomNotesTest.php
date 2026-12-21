<?php

use App\Actions\Agreements\SignAgreement;
use App\Actions\Estimates\SaveEstimateArea;
use App\Actions\Estimates\SaveEstimateSurface;
use App\Actions\Estimates\SaveEstimateTemplate;
use App\Enums\Role;
use App\Mail\CustomerEstimate;
use App\Models\AgreementWording;
use App\Models\Location;
use App\Models\ProductionRate;
use App\Models\Project;
use App\Models\User;
use App\Support\Pricing\EstimatePricing;
use App\Support\Pricing\EstimateText;
use App\Support\Projects\WorkFromEstimate;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-10-07 14:00:00');
    $location = Location::factory()->create();
    $manager = User::factory()->withRoleAt(Role::LocationManager, $location)->create();
    $this->rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $lead = bookableLead($location);
    bookAppointment($lead, $this->rep, $manager);
    $estimate = estimateFor($lead->refresh(), $this->rep, ['Interior' => '100']);
    $this->option = $estimate->options->sole();
    $this->area = app(SaveEstimateArea::class)->handle($estimate, $this->option, null, [
        'name' => 'Den', 'shape' => 'room', 'width' => '10', 'length' => '12', 'height' => '8', 'description' => 'Trim & walls',
    ], $this->rep);
    app(SaveEstimateSurface::class)->handle($estimate, $this->area, null, ['production_rate_id' => ProductionRate::sole()->id], $this->rep);
    $this->params = compact('lead', 'estimate');
    $this->edit = fn () => Livewire::actingAs($this->rep)->test('pages::leads.estimate', $this->params)
        ->call('editArea', $this->area->id)->assertSee('Add Notes')
        ->call('editRoomNotes')->assertDispatched('modal-show', name: 'estimate-room-notes');
    $this->notes = fn () => ($this->edit)()
        ->set('roomNotes.client_note', EstimateText::PREFIX.'<b>Keep the mural</b><script>bad()</script>')
        ->set('roomNotes.crew_note', EstimateText::PREFIX.'<i>Bring a drop cloth</i>')
        ->call('stageRoomNotes')->assertHasNoErrors()->assertSee('Edit Notes');
});

test('Back and Cancel discard changes and the room version protects notes against competing edits', function () {
    ($this->edit)()
        ->set('roomNotes.crew_note', str_repeat('a', 501))->call('stageRoomNotes')->assertHasErrors('roomNotes.crew_note')
        ->call('editRoomNotes')->assertSet('roomNotes.crew_note', null)
        ->set('roomNotes.client_note', 'Discard me')->call('stageRoomNotes')
        ->call('cancelRoom')->assertSet('roomDetails', []);
    expect($this->area->refresh()->client_note)->toBeNull();

    $page = ($this->notes)();
    $this->area->forceFill(['crew_note' => 'Newer instructions'])->save();
    $page->call('commitRoom')->assertHasErrors('room');
    expect($this->area->refresh()->crew_note)->toBe('Newer instructions')
        ->and($this->area->client_note)->toBeNull();
});

test('adding a new area saves its notes only on Add Area and clearing a note leaves the other intact', function () {
    $page = Livewire::actingAs($this->rep)->test('pages::leads.estimate', $this->params)
        ->call('newArea')->set('areaForm.name', 'Hall')
        ->set('areaForm.width', '5')->set('areaForm.length', '12')->set('areaForm.height', '8')
        ->call('stageRoomDetails')->call('selectSurfaceRate', ProductionRate::sole()->id)
        ->call('editRoomNotes')->set('roomNotes.client_note', 'Protect the sconce')
        ->set('roomNotes.crew_note', 'Bring the ladder')
        ->call('stageRoomNotes')->assertHasNoErrors();
    expect($this->option->areas()->count())->toBe(1);
    $page->call('commitRoom')->assertHasNoErrors();
    $hall = $this->option->areas()->where('name', 'Hall')->sole();
    $page->call('editArea', $hall->id)->call('editRoomNotes')
        ->assertSet('roomNotes.client_note', 'Protect the sconce')
        ->assertSet('roomNotes.crew_note', 'Bring the ladder')
        ->set('roomNotes.client_note', EstimateText::PREFIX.'<div><br></div>')
        ->call('stageRoomNotes')->call('commitRoom')->assertHasNoErrors();
    expect($hall->refresh()->client_note)->toBeNull()
        ->and($hall->crew_note)->toBe('Bring the ladder');
});

test('client notes follow the signed scope while the crew gets its own instructions and templates keep neither', function () {
    $page = ($this->notes)()->call('editRoomDetails')->set('areaForm.name', 'Study')->call('stageRoomDetails');
    expect($this->area->refresh()->client_note)->toBeNull()->and($this->area->crew_note)->toBeNull();
    $page->call('commitRoom')->assertHasNoErrors()
        ->set('tab', 'work-order')->assertSeeHtml('<i>Bring a drop cloth</i>')->assertDontSee('Keep the mural');
    expect($this->area->refresh()->client_note)->toBe(EstimateText::PREFIX.'<b>Keep the mural</b>');

    Livewire::actingAs($this->rep)->test('pages::leads.estimate-present', $this->params)
        ->assertSeeHtml('<b>Keep the mural</b>')->assertSee('Trim & walls')->assertDontSee('Bring a drop cloth');
    $estimate = $this->params['estimate']->refresh();
    $option = $estimate->options->sole()->setRelation('estimate', $estimate);
    $priced = app(EstimatePricing::class)->price($estimate, $option);
    $mail = new CustomerEstimate($estimate, $option, $priced, $this->rep, 'Estimate', 'Hello', new Collection, 'https://example.org');
    $mail->assertSeeInHtml('<b>Keep the mural</b>', false)->assertDontSeeInHtml('Bring a drop cloth')
        ->assertSeeInText('Keep the mural')->assertDontSeeInText('Bring a drop cloth');

    $template = app(SaveEstimateTemplate::class)->handle($estimate, $option->id, $option->scopeVersion(), 'Study', $this->rep, descriptions: [$this->area->scopeKey()]);
    expect($template->scope['areas'][0])->not->toHaveKeys(['client_note', 'crew_note']);

    Mail::fake();
    AgreementWording::factory()->create();
    $this->travelTo('2026-10-08 19:30:00');
    $signature = [array_map(fn (int $step): array => [$step / 10, 0.5], range(0, 9))];
    $agreement = app(SignAgreement::class)->handle($estimate->lead, $estimate, $option, 'Pat Customer', true, $signature, $this->rep);
    expect($agreement->details['area_work'][0])->toContain('Keep the mural')->not->toContain('Bring a drop cloth', '<b>');
    $work = WorkFromEstimate::for(Project::sole());
    expect($work->scope)->toContain('Keep the mural', 'Bring a drop cloth')
        ->and($work->crewNote)->toBe("Study\nBring a drop cloth");
});

test('unselected rooms keep their crew and client instructions out of the work order and accepted work', function () {
    ($this->notes)()->call('commitRoom')->assertHasNoErrors();
    $this->area->refresh()->forceFill(['scope_status' => 'optional'])->save();
    Livewire::actingAs($this->rep)->test('pages::leads.estimate', $this->params)
        ->set('tab', 'work-order')->assertDontSee('Bring a drop cloth');
    expect($this->option->fresh()->includedAreas())->toBeEmpty();
});
