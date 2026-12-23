<?php

use App\Actions\Attachments\AttachFile;
use App\Actions\Estimates\EmailEstimate;
use App\Enums\AgreementEmailOutcome;
use App\Enums\EstimateType;
use App\Enums\Role;
use App\Models\AgreementWording;
use App\Models\Estimate;
use App\Models\EstimateEmail;
use App\Models\Location;
use App\Models\Proposal;
use App\Models\User;
use App\Support\Attachments\EstimateMedia;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    $this->location = Location::factory()->create();
    $this->manager = User::factory()->withRoleAt(Role::LocationManager, $this->location)->create();
    $this->rep = User::factory()->withRoleAt(Role::SalesConsultant, $this->location)->create();
    $lead = bookableLead($this->location, attributes: ['inquiry_name' => 'Sample Owner']);
    bookAppointment($lead, $this->rep, $this->manager);
    $this->lead = $lead->fresh();
    $this->estimate = estimateFor($this->lead, $this->rep, ['Sample' => '1550']);
});

test('the directory searches and sorts only estimates on visible leads and retains filters for the editor', function () {
    $staff = User::factory()->withRoleAt(Role::ProductionManager, $this->location)->create();
    $this->actingAs($staff)->get(route('estimates.index'))->assertForbidden();
    $other = User::factory()->withRoleAt(Role::SalesConsultant, $this->location)->create();
    $lead = bookableLead($this->location, attributes: ['inquiry_name' => 'Other Owner']);
    bookAppointment($lead, $other, $this->manager);
    estimateFor($lead->fresh(), $other);
    $another = Location::factory()->create();
    $manager = User::factory()->withRoleAt(Role::LocationManager, $another)->create();
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $another)->create();
    $outside = bookableLead($another, attributes: ['inquiry_name' => 'Outside Owner']);
    bookAppointment($outside, $rep, $manager);
    estimateFor($outside->fresh(), $rep);
    $archived = estimateFor($this->lead, $this->rep, ['Archived' => '759']);
    $archived->forceFill(['archived_at' => now()])->save();

    $this->actingAs($this->rep)->get(route('estimates.index'))->assertOk()
        ->assertSee('Sample Owner')->assertSee('Other Owner')->assertDontSee('Outside Owner')->assertDontSee('$759.00');
    Livewire::actingAs($this->rep)->test('pages::leads.estimates')->set('status', 'mine')
        ->assertSee('Sample Owner')->assertDontSee('Other Owner');
    Livewire::actingAs($this->manager)->test('pages::leads.estimates')
        ->call('orderBy', 'value')->assertSeeInOrder(['$8,450.00', '$1,550.00'])
        ->call('orderBy', 'value')->assertSeeInOrder(['$1,550.00', '$8,450.00'])
        ->set('search', 'sample owner')->assertSee('Sample Owner')->assertDontSee('Other Owner')
        ->set('search', '#'.$this->estimate->id)->assertSee('Sample Owner')
        ->set('status', 'mine')->assertSee('No estimates found.')
        ->set('status', 'draft')->assertSee('Sample Owner')->assertSee('from=estimates')->assertSee('status=draft')
        ->set('type', EstimateType::ResidentialInterior->value)->assertSee('No estimates found.');
});

test('staff keep Sales navigation through the list and editor without exposing the directory to other viewers', function () {
    $editor = route('leads.estimate', [$this->lead, $this->estimate]);
    foreach ([route('estimates.index'), $editor] as $url) {
        $this->actingAs($this->rep)->get($url)->assertOk()
            ->assertSee('Sales Center')->assertSee('Sales visits')->assertSee('Calendar')
            ->assertSee('Customers')->assertDontSee('Back to Dashboard');
    }

    $reader = User::factory()->withRoleAt(Role::CallCenterAgent, $this->location)->create();
    $this->actingAs($reader)->get($editor.'?from=estimates')->assertOk()
        ->assertDontSee('data-estimates-link', false)->assertDontSee('Back to Estimates');
});

test('an unrecognized return destination uses the original inquiry', function () {
    $this->actingAs($this->rep)->get(route('leads.estimate', [
        $this->lead, $this->estimate, 'from' => 'https://example.org',
    ]))->assertOk()->assertSee('Back to inquiry')
        ->assertSee(route('customers.journey', [
            'account' => $this->lead->account_id, 'lead' => $this->lead, 'stage' => 'estimate',
            'appointment' => $this->lead->appointments()->sole()->id,
        ]));
});

test('search filters agree with the list and survive the editor back link without putting a name in the URL', function () {
    $filters = ['status' => 'draft', 'sort' => 'value', 'direction' => 'asc', 'minimum' => '1500', 'page' => 2];
    $this->actingAs($this->rep)->get(route('leads.estimate', [
        'lead' => $this->lead, 'estimate' => $this->estimate, 'from' => 'estimates', 'search' => 'Example', ...$filters,
    ]))->assertOk()->assertSee('href="'.e(route('estimates.index', $filters)).'" data-test="estimate-return"', false);

    $today = $this->estimate->created_at->timezone(config('app.display_timezone'))->toDateString();
    Livewire::actingAs($this->rep)->test('pages::leads.estimates')
        ->set('filters.minimum', '1500')->set('filters.estimator', (string) $this->rep->id)->set('filters.fromDate', $today)->set('filters.toDate', $today)
        ->call('applyFilters')->assertHasNoErrors()->assertSee('Sample Owner')
        ->set('filters.minimum', '1550.01')->assertSee('Sample Owner')
        ->call('applyFilters')->assertSee('No estimates found.')
        ->call('removeFilter', 'minimum')->assertSet('fromDate', $today)->assertSee('Sample Owner')
        ->call('clearFilters')->assertSet('filters.fromDate', '')->assertSet('fromDate', $today)
        ->call('applyFilters')->assertSet('fromDate', '')->assertSee('Sample Owner');
});

test('malformed directory parameters and filter drafts never override the last valid search', function () {
    Livewire::actingAs($this->rep)->withQueryParams([
        'type' => 'unknown', 'sort' => 'bad', 'direction' => 'other', 'minimum' => 'invalid',
        'status' => 'unknown', 'fromDate' => 'not-a-date', 'estimator' => 'x',
    ])->test('pages::leads.estimates')->assertSee('Sample Owner')
        ->assertSet('status', 'all')->assertSet('type', '')->assertSet('fromDate', '')->assertSet('sort', 'created_at')
        ->assertSet('direction', 'desc')->assertSet('minimum', '')->assertSet('estimator', '')
        ->set('filters.status', 'sent')->set('filters.minimum', 'bad')->call('applyFilters')
        ->assertHasErrors('filters.minimum')->assertSet('status', 'all')->assertSee('Sample Owner')
        ->set('filters.minimum', '200')->set('filters.maximum', '100')->call('applyFilters')->assertHasErrors('filters.maximum')
        ->call('clearFilters')->set('filters.fromDate', '2026-02-30')->call('applyFilters')
        ->assertHasErrors('filters.fromDate')->assertSet('fromDate', '')
        ->call('clearFilters')->set('filters.status', 'unexpected')->call('applyFilters')->assertHasErrors('filters.status');
});

test('a sales rep without a booked lead gets guidance and cannot bypass the disabled new estimate action', function () {
    $other = User::factory()->withRoleAt(Role::SalesConsultant, $this->location)->create();
    Livewire::actingAs($other)->test('pages::leads.estimates')
        ->assertSee('you need a booked appointment')->assertSee('View leads')
        ->call('openNewEstimate')->assertForbidden();
});

test('delivery tabs reflect the current version of the work and a declined invitation does not create a loss', function () {
    $delivery = EstimateEmail::factory()->create([
        'sent_by' => $this->rep->id,
        'estimate_id' => $this->estimate->id,
        'version' => EmailEstimate::version($this->estimate, $this->estimate->options->sole()),
    ]);
    EstimateEmail::factory()->create(['estimate_id' => $this->estimate->id, 'outcome' => AgreementEmailOutcome::Failed]);
    $page = Livewire::actingAs($this->rep)->test('pages::leads.estimates')
        ->set('status', 'sent')->assertSee('Sample Owner');
    $delivery->forceFill(['opened_at' => now()])->save();
    $page->set('status', 'viewed')->assertSee('Sample Owner');
    $delivery->forceFill(['declined_at' => now()])->save();
    $page->set('status', 'declined')->assertSee('Sample Owner');
    expect($this->estimate->proposal)->toBeNull();
    $delivery->forceFill(['version' => fake()->sha256()])->save();
    $page->set('status', 'draft')->assertSee('Sample Owner');
});

test('delivery filters check files and agreement wording once per batch using the same version as the send action', function () {
    Storage::fake('files');
    AgreementWording::factory()->create();
    $estimates = [$this->estimate, estimateFor($this->lead, $this->rep), estimateFor($this->lead, $this->rep)];
    $attach = function (Estimate $estimate): void {
        app(AttachFile::class)->handle($estimate, EstimateMedia::kind($estimate->options->sole(), 'customer'),
            UploadedFile::fake()->create('attachment.pdf', 20, 'application/pdf'), 'update', $this->rep);
    };
    foreach ($estimates as $estimate) {
        $attach($estimate);
        $estimate->refresh();
        EstimateEmail::factory()->create([
            'estimate_id' => $estimate->id,
            'version' => EmailEstimate::version($estimate, $estimate->options->sole()),
        ]);
    }

    $page = Livewire::actingAs($this->rep)->test('pages::leads.estimates');
    DB::enableQueryLog();
    $page->set('status', 'sent');
    $queries = collect(DB::getQueryLog())->pluck('query');
    DB::disableQueryLog();
    foreach (['attachments', 'agreement_wordings'] as $table) {
        expect($queries->filter(fn (string $sql): bool => str_contains($sql, $table)))->toHaveCount(1);
    }
    foreach ($estimates as $estimate) {
        $page->assertSeeHtml('data-test="estimate-'.$estimate->id.'"');
    }
    $attach($this->estimate);
    $page->call('$refresh')->assertDontSeeHtml('data-test="estimate-'.$this->estimate->id.'"')->assertSee('$8,450.00');
});

test('new estimate attaches the selected type to a booked visit and checks the lead again on selection', function () {
    $type = EstimateType::ResidentialInterior;
    Livewire::actingAs($this->rep)->test('pages::leads.estimates')
        ->call('openNewEstimate')->set('estimateType', $type->value)
        ->call('start')->assertSee('Choose a booked lead')
        ->call('chooseLead', $this->lead->id)->assertRedirect();
    $new = Estimate::query()->latest('id')->firstOrFail();
    expect($new->estimate_type)->toBe($type)
        ->and($new->appointment_id)->toBe($this->lead->standingAppointment()->id);

    $unbooked = bookableLead($this->location, $this->rep);
    Livewire::actingAs($this->rep)->test('pages::leads.estimates')
        ->call('openNewEstimate')->set('estimateType', $type->value)
        ->call('start')->call('chooseLead', $unbooked->id)->assertNotFound();
    expect(Estimate::query()->count())->toBe(2);
});

test('a status page skips non-matching work before pagination and search returns to the first page', function () {
    Estimate::factory()->count(25)->create([
        'lead_id' => $this->lead->id,
        'location_id' => $this->location->id,
    ]);
    EstimateEmail::factory()->create([
        'estimate_id' => $this->estimate->id,
        'version' => EmailEstimate::version($this->estimate, $this->estimate->options->sole()),
    ]);
    Livewire::actingAs($this->rep)->test('pages::leads.estimates')
        ->assertDontSee('$1,550.00')->call('nextPage')->assertSee('$1,550.00')->assertSee('page=2')
        ->set('status', 'draft')->assertSee('Page 1 of 1')->assertDontSee('$1,550.00')
        ->set('status', 'all')->call('nextPage')
        ->set('search', '#'.$this->estimate->id)->assertSee('$1,550.00')->assertSee('Page 1 of 1');
});

test('directory actions review the selected draft and use the existing recovery rules', function (string $action) {
    $id = $this->estimate->id;
    $page = Livewire::actingAs($this->rep)->test('pages::leads.estimates')
        ->call('reviewDraft', $id, $action)->assertSet('draftReview.estimate', $id);
    expect($this->estimate->refresh()->archived_at)->toBeNull();

    $page->call('confirmDraftAction')->assertHasNoErrors();
    expect($this->estimate->refresh()->archived_at)->not->toBeNull()
        ->and($this->estimate->draft_deleted)->toBe($action === 'delete');
    if ($action === 'archive') {
        $page->assertSeeHtml('data-test="estimate-'.$id.'"')->assertSee('Unarchive')
            ->set('archived', 'no')->assertDontSeeHtml('data-test="estimate-'.$id.'"');
    } else {
        $page->assertDontSeeHtml('data-test="estimate-'.$id.'"')->set('archived', 'only')->assertDontSeeHtml('data-test="estimate-'.$id.'"');
    }
})->with(['archive', 'delete']);

test('duplicating from the list opens a separate draft and preserves the filter', function () {
    $other = bookableLead($this->location);
    bookAppointment($other, $this->rep, $this->manager, time: '09:00');
    $other->property->forceFill(['address' => '12 Sample <West>'])->save();
    $second = estimateFor($other->fresh(), $this->rep);
    $page = Livewire::actingAs($this->rep)->test('pages::leads.estimates')
        ->set('status', 'draft')->call('reviewDraft', $second->id, 'duplicate')
        ->assertSeeInOrder(['Duplicate Estimate', 'Job Address', '12 Sample <West>', 'Confirm'])
        ->call('confirmDraftAction')->assertHasNoErrors();
    $copy = Estimate::query()->whereKeyNot([$this->estimate->id, $second->id])->sole();
    $page->assertRedirect(route('leads.estimate', [
        'lead' => $other->id, 'estimate' => $copy->id, 'appointment' => $copy->appointment_id,
        'from' => 'estimates', 'status' => 'draft',
    ]));
});

test('the directory rechecks changed work and authority before removing a draft', function () {
    $page = Livewire::actingAs($this->rep)->test('pages::leads.estimates')
        ->call('reviewDraft', $this->estimate->id, 'delete');
    $this->estimate->forceFill(['internal_notes' => 'Updated after review'])->save();
    $page->call('confirmDraftAction')->assertHasErrors('draftAction');

    $page->call('reviewDraft', $this->estimate->id, 'archive');
    $this->lead->forceFill(['assigned_user_id' => $this->manager->id])->save();
    $page->call('confirmDraftAction')->assertForbidden();
    expect($this->estimate->refresh()->archived_at)->toBeNull();
});

test('multi-select, archive and price filters narrow the same visible set and remove one choice at a time', function () {
    $other = estimateFor($this->lead, $this->manager, ['Other' => '1853']);
    $other->forceFill(['estimate_type' => EstimateType::ResidentialInterior, 'archived_at' => now(), 'draft_revision' => 1])->save();
    EstimateEmail::factory()->create([
        'estimate_id' => $this->estimate->id,
        'version' => EmailEstimate::version($this->estimate, $this->estimate->options->sole()),
        'opened_at' => now(),
    ]);
    $rep = (string) $this->rep->id;
    $page = Livewire::actingAs($this->rep)->test('pages::leads.estimates')
        ->set('filters.type', 'residential_exterior,residential_interior')
        ->set('filters.status', 'draft,viewed')->set('filters.estimator', $rep.','.$this->manager->id)
        ->set('filters.archived', 'include')->call('applyFilters')->assertHasNoErrors()
        ->assertSee('$1,550.00')->assertSee('$1,853.00')->assertSee('archived=include')
        ->call('removeFilter', 'status', 'viewed')->assertSet('status', 'draft')
        ->assertDontSee('$1,550.00')->assertSee('$1,853.00')->set('archived', 'no')->assertSee('No estimates found.')
        ->call('changeView', 'all')->assertSet('archived', '')->assertSet('estimator', '')
        ->set('search', '$1,853.00')->assertSee('$1,853.00')->assertDontSee('$1,550.00')
        ->set('filters.type', 'residential_interior,unknown')->call('applyFilters')->assertHasErrors('filters.type');
    $this->lead->forceFill(['assigned_user_id' => $this->manager->id])->save();
    $page->call('$refresh')->assertDontSee('$1,853.00');
});

test('choosing a lifecycle status under Mine preserves the rep in both the export and applied results', function () {
    $other = estimateFor($this->lead, $this->manager, ['Other' => '1853']);
    $page = Livewire::actingAs($this->rep)->test('pages::leads.estimates')->call('changeView', 'mine')
        ->set('filters.status', 'draft')->call('exportFiltered')->assertFileDownloaded();
    $csv = base64_decode($page->effects['download']['content']);
    $rows = array_slice(explode("\n", trim($csv)), 1);
    expect($rows)->toHaveCount(1)->and(str_getcsv($rows[0], escape: '')[0])->toBe((string) $this->estimate->id);
    $page->call('applyFilters')->assertSee('$1,550.00')->assertDontSeeHtml('data-test="estimate-'.$other->id.'"');
});

test('On Hold matches the open sales result in the directory, editor and CSV', function () {
    $proposal = Proposal::factory()->forLead($this->lead)->create([
        'estimate_id' => $this->estimate->id, 'result' => 'pending',
    ]);
    $page = Livewire::actingAs($this->rep)->test('pages::leads.estimates')
        ->call('changeView', 'pending')->assertSee('On Hold')->assertSee('Sample Owner')
        ->assertDontSee('Pending')->call('exportFiltered')->assertFileDownloaded();
    $rows = explode("\n", base64_decode($page->effects['download']['content']));
    expect(str_getcsv($rows[1], escape: '')[1])->toBe('On Hold');
    Livewire::actingAs($this->rep)->test('pages::leads.estimate', ['lead' => $this->lead, 'estimate' => $this->estimate])
        ->assertSet('documentStatus', 'On Hold')->assertSee('On Hold');
    expect($proposal->fresh()->result->value)->toBe('pending');
});

test('a corrected presentation is still protected from single and bulk removal', function () {
    Proposal::factory()->forLead($this->lead)->create([
        'estimate_id' => $this->estimate->id, 'estimate_option_id' => $this->estimate->options->sole()->id,
        'added_in_error_at' => now(),
    ]);
    Livewire::actingAs($this->rep)->test('pages::leads.estimates')
        ->assertSeeHtml('data-mutable="0"')->assertDontSeeHtml('data-test="row-delete-'.$this->estimate->id.'"')
        ->call('reviewBulk', [$this->estimate->id], 'archive')->assertHasErrors('bulkAction');
});

test('a rep can download checked visible estimates and export all filtered pages without changing the list', function () {
    $second = estimateFor($this->lead, $this->rep, ['Second' => '1853']);
    $hidden = Estimate::factory()->create();
    $page = Livewire::actingAs($this->rep)->test('pages::leads.estimates');
    $page->call('exportSelected', [$hidden->id])->assertHasErrors('bulkAction')->assertNoFileDownloaded()
        ->assertSeeHtml('data-test="selection-error"');
    $page->call('exportSelected', [$second->id])->assertFileDownloaded();
    $csv = base64_decode($page->effects['download']['content']);
    $rows = array_slice(explode("\n", trim($csv)), 1);
    expect($rows)->toHaveCount(1)->and(str_getcsv($rows[0], escape: '')[0])->toBe((string) $second->id);

    Estimate::factory()->count(25)->create(['lead_id' => $this->lead->id, 'location_id' => $this->location->id]);
    $page->set('filters.maximum', 'bad')->call('exportFiltered')->assertHasErrors('filters.maximum')->assertNoFileDownloaded();
    $page->set('filters.maximum', '1600')->call('exportFiltered')->assertHasNoErrors()->assertFileDownloaded()->assertSet('maximum', '');
    $csv = base64_decode($page->effects['download']['content']);
    $rows = array_slice(explode("\n", trim($csv)), 1);
    $ids = array_map(fn (string $row): int => (int) str_getcsv($row, escape: '')[0], $rows);
    expect($ids)->toHaveCount(26)->toContain($this->estimate->id)->not->toContain($second->id, $hidden->id);
});
