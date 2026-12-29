<?php

use App\Actions\Attachments\AttachFile;
use App\Actions\Attachments\RemoveAttachment;
use App\Enums\AgreementEmailOutcome;
use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\Account;
use App\Models\AuditEvent;
use App\Models\ContactAttempt;
use App\Models\Estimate;
use App\Models\EstimateEmail;
use App\Models\Lead;
use App\Models\Location;
use App\Models\Note;
use App\Models\User;
use App\Support\Attachments\EstimateMedia;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

test('communications respect the current lead, original account and recorded location and preserve an unfinished note', function () {
    $here = Location::factory()->create();
    $away = Location::factory()->create();
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $here)->create();
    $account = Account::factory()->create();
    $lead = Lead::factory()->at($here)->from($account)->create();
    $hidden = Lead::factory()->at($away)->from($account)->create();
    ContactAttempt::factory()->forLead($lead)->create(['responsible_user_name' => 'Visible caller']);
    ContactAttempt::factory()->forLead($lead)->create(['responsible_user_name' => 'Other household', 'account_id' => Account::factory()->create()->id]);
    ContactAttempt::factory()->forLead($lead)->create(['responsible_user_name' => 'Other location', 'location_id' => $away->id]);
    ContactAttempt::factory()->forLead($hidden)->create(['responsible_user_name' => 'Other lead', 'location_id' => $here->id]);
    $estimate = Estimate::factory()->for($lead)->for($here)->create();
    $private = Estimate::factory()->for($hidden)->for($away)->create();
    EstimateEmail::factory()->for($estimate)->create(['outcome' => AgreementEmailOutcome::Failed]);
    EstimateEmail::factory()->for($private)->create();

    Livewire::actingAs($rep)->test('pages::customers.workspace', ['account' => $account])
        ->assertDontSee('Visible caller')->set('noteBody', 'Customer asked for satin.')
        ->set('section', 'communications')->assertSee('Visible caller')->assertSee('Connected')
        ->assertSee(route('leads.estimate', [$lead, $estimate]))->assertSee('Estimate not sent')
        ->assertDontSee('Other household')->assertDontSee('Other location')->assertDontSee('Other lead')
        ->assertDontSee('Estimate sent')->assertDontSee(route('leads.estimate', [$hidden, $private]))
        ->set('section', 'history')->assertSet('noteBody', 'Customer asked for satin.');

    $this->get(route('customers.show', $account))->assertSee(route('leads.estimate', [$lead, $estimate]))
        ->assertDontSee(route('leads.estimate', [$hidden, $private]));
});

test('customer files open through authorized attachment links and exclude removed or inaccessible documents', function () {
    Storage::fake('files');
    $branch = Location::factory()->create();
    $manager = User::factory()->withRoleAt(Role::LocationManager, $branch)->create();
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $branch)->create();
    $lead = bookableLead($branch);
    bookAppointment($lead, $rep, $manager);
    $estimate = estimateFor($lead->fresh(), $rep, ['Kitchen' => '250']);
    $kind = EstimateMedia::kind($estimate->options->sole(), 'private');
    $files = app(AttachFile::class);
    $kept = $files->handle($estimate, $kind, UploadedFile::fake()->create('specifications.pdf', 30, 'application/pdf'), 'update', $rep);
    $removed = $files->handle($estimate, $kind, UploadedFile::fake()->image('discarded.jpg'), 'update', $rep);
    app(RemoveAttachment::class)->handle($removed, 'Duplicate', 'update', $rep);
    $job = soldProject($branch, $rep, ['account_id' => $lead->account_id, 'production_manager_id' => $manager->id]);
    $photo = $files->handle($job, 'walkthrough', UploadedFile::fake()->image('inspection.jpg'), 'managePhotos', $manager);

    $url = route('customers.workspace', ['account' => $lead->account_id, 'section' => 'files']);
    $this->actingAs($rep)->get($url)->assertSee('specifications.pdf')->assertSee(route('attachments.open', $kept))
        ->assertSee('inspection.jpg')->assertSee(route('attachments.open', $photo))
        ->assertDontSee('discarded.jpg')->assertDontSee(route('attachments.open', $removed))->assertDontSee($kept->path);
    $this->actingAs(User::factory()->withRoleEverywhere(Role::Finance)->create())->get($url)
        ->assertSee('inspection.jpg')->assertDontSee('specifications.pdf')->assertDontSee(route('attachments.open', $kept));
    $this->actingAs(User::factory()->withRoleAt(Role::CallCenterAgent, $branch)->create())->get($url)
        ->assertSee('specifications.pdf')->assertDontSee('inspection.jpg')->assertDontSee(route('attachments.open', $photo));
});

test('the customer workspace includes only notes and activity from related leads the viewer can currently see', function () {
    $lakeview = Location::factory()->create(['name' => 'Lakeview']);
    $northside = Location::factory()->create(['name' => 'Northside']);
    $consultant = User::factory()->withRoleAt(Role::SalesConsultant, $lakeview)->create();
    $actor = User::factory()->create(['name' => 'Alex Recorder']);
    $account = Account::factory()->commercial('Shared Customer')->create();
    $visible = Lead::factory()->at($lakeview)->from($account)->create();
    $alsoVisible = Lead::factory()->at($lakeview)->from($account)->create();
    $hidden = Lead::factory()->at($northside)->from($account)->create();

    Note::factory()->about($visible)->create(['body' => 'Visible customer note']);
    Note::factory()->about($alsoVisible)->create(['body' => 'Second visible Lead note']);
    Note::factory()->about($hidden)->create(['body' => 'Northside private note']);

    AuditEvent::factory()->about($visible)->create([
        'actor_id' => $actor->id,
        'actor_name' => $actor->name,
        'location_id' => $lakeview->id,
        'action' => AuditAction::LeadQualified,
    ]);
    AuditEvent::factory()->about($alsoVisible)->create([
        'actor_id' => $actor->id,
        'actor_name' => $actor->name,
        'location_id' => $lakeview->id,
        'action' => AuditAction::LeadWorkStarted,
    ]);
    AuditEvent::factory()->about($hidden)->create([
        'actor_id' => $actor->id,
        'actor_name' => $actor->name,
        'location_id' => $northside->id,
        'action' => AuditAction::LeadDisqualified,
    ]);

    $this->actingAs($consultant)
        ->get(route('customers.workspace', $account))
        ->assertOk()
        ->assertSee('Visible customer note')
        ->assertSee('Second visible Lead note')
        ->assertSee('Lead qualified')
        ->assertSee('Work started')
        ->assertSee('Lakeview')
        ->assertDontSee('Northside private note')
        ->assertDontSee('Lead disqualified')
        ->assertDontSee('Northside');
});

test('the workspace route and later requests recheck current customer access', function () {
    $lakeview = Location::factory()->create();
    $northside = Location::factory()->create();
    $consultant = User::factory()->withRoleAt(Role::SalesConsultant, $lakeview)->create();
    $visibleAccount = Account::factory()->create();
    $hiddenAccount = Account::factory()->create();
    $visibleLead = Lead::factory()->at($lakeview)->from($visibleAccount)->create();

    Lead::factory()->at($northside)->from($hiddenAccount)->create();

    $this->actingAs($consultant)
        ->get(route('customers.workspace', $hiddenAccount))
        ->assertForbidden();

    $page = Livewire::actingAs($consultant)->test('pages::customers.workspace', ['account' => $visibleAccount])
        ->set('noteLeadId', (string) $visibleLead->id)
        ->set('noteBody', 'This access is about to end.');

    $consultant->accessGrants()->delete();
    $consultant->refresh();

    $page->call('addNote')->assertForbidden();

    expect(Note::query()->where('body', 'This access is about to end.')->doesntExist())->toBeTrue();
});

test('adding and removing unified notes reuses lead permissions and preserves provenance and removal history', function () {
    $this->freezeSecond();

    $lakeview = Location::factory()->create(['name' => 'Lakeview']);
    $northside = Location::factory()->create(['name' => 'Northside']);
    $manager = User::factory()->withRoleAt(Role::LocationManager, $lakeview)->create(['name' => 'Mona Manager']);
    $author = User::factory()->withRoleAt(Role::SalesConsultant, $lakeview)->create(['name' => 'Sam Sales']);
    $account = Account::factory()->commercial('Bakery on Main')->create();
    $visible = Lead::factory()->at($lakeview)->from($account)->create();
    $hidden = Lead::factory()->at($northside)->from($account)->create();
    $existing = Note::factory()->about($visible)->by($author)->create(['body' => 'Call after five.']);

    $page = Livewire::actingAs($manager)->test('pages::customers.workspace', ['account' => $account])
        ->assertSeeInOrder(['Sam Sales', 'Call after five.'])
        ->set('noteLeadId', (string) $visible->id)
        ->set('noteBody', '  Gate code is on the invoice.  ')
        ->call('addNote')
        ->assertHasNoErrors()
        ->assertSet('noteBody', '')
        ->assertSee('Gate code is on the invoice.')
        ->call('openRemoveNote', $existing->id)
        ->call('confirmRemoveNote')
        ->assertHasNoErrors()
        ->assertDontSee('Call after five.')
        ->assertSee('This note was removed from view')
        ->assertSee('Mona Manager');

    $added = Note::query()->where('body', 'Gate code is on the invoice.')->sole();
    $removed = $existing->fresh();

    expect($added->notable->is($visible))->toBeTrue();
    expect($added->author->is($manager))->toBeTrue();
    expect($removed->body)->toBe('Call after five.');
    expect($removed->removedBy->is($manager))->toBeTrue();

    $page->set('noteLeadId', (string) $hidden->id)
        ->set('noteBody', 'Trying another location.')
        ->call('addNote')
        ->assertNotFound();

    expect(Note::query()->where('body', 'Trying another location.')->doesntExist())->toBeTrue();
});

test('activity is a curated chronological feed with provenance and never renders raw audit values', function () {
    $lakeview = Location::factory()->create(['name' => 'Lakeview']);
    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create();
    $actor = User::factory()->create(['name' => 'Riley Recorder']);
    $account = Account::factory()->commercial('Bakery on Main')->create();
    $lead = Lead::factory()->at($lakeview)->from($account)->create();

    AuditEvent::factory()->about($lead)->create([
        'actor_id' => $actor->id,
        'actor_name' => $actor->name,
        'location_id' => $lakeview->id,
        'action' => AuditAction::LeadQualified,
        'values_after' => ['estimated_cost' => 'DO-NOT-SHOW-COST'],
        'reason' => 'DO-NOT-SHOW-REASON',
        'created_at' => now()->subHour(),
    ]);
    AuditEvent::factory()->about($lead)->create([
        'actor_id' => $actor->id,
        'actor_name' => $actor->name,
        'location_id' => $lakeview->id,
        'action' => AuditAction::LeadInquiryCorrected,
        'values_after' => ['marker' => 'DO-NOT-SHOW-CORRECTION'],
        'created_at' => now(),
    ]);

    $this->actingAs($owner)
        ->get(route('customers.workspace', $account))
        ->assertOk()
        ->assertSeeInOrder(['Lead qualified', 'Lakeview', 'Riley Recorder'])
        ->assertDontSee('DO-NOT-SHOW-COST')
        ->assertDontSee('DO-NOT-SHOW-REASON')
        ->assertDontSee('DO-NOT-SHOW-CORRECTION')
        ->assertDontSee('Lead inquiry corrected');
});

test('lead activity is limited by the event location even when the lead is currently visible elsewhere', function () {
    $lakeview = Location::factory()->create(['name' => 'Lakeview']);
    $northside = Location::factory()->create(['name' => 'Northside']);
    $consultant = User::factory()->withRoleAt(Role::SalesConsultant, $lakeview)->create();
    $companyWideAgent = User::factory()->withRoleEverywhere(Role::CallCenterAgent)->create();
    $account = Account::factory()->commercial('Transferred Customer')->create();
    $lead = Lead::factory()->at($lakeview)->from($account)->create();

    AuditEvent::factory()->about($account)->create([
        'action' => AuditAction::AccountCreated,
        'actor_name' => 'Customer Recorder',
    ]);
    AuditEvent::factory()->about($lead)->create([
        'action' => AuditAction::LeadUnassigned,
        'location_id' => $northside->id,
        'actor_name' => 'Northside Recorder',
    ]);
    AuditEvent::factory()->about($lead)->create([
        'action' => AuditAction::LeadReceived,
        'location_id' => null,
        'actor_name' => 'Central Recorder',
    ]);
    AuditEvent::factory()->about($lead)->create([
        'action' => AuditAction::LeadAssigned,
        'location_id' => $lakeview->id,
        'actor_name' => 'Lakeview Recorder',
    ]);

    $locationPage = $this->actingAs($consultant)
        ->get(route('customers.workspace', $account))
        ->assertOk()
        ->assertSee('Customer created')
        ->assertSee('Lead assigned')
        ->assertSee('Lakeview Recorder')
        ->assertDontSee('Lead unassigned')
        ->assertDontSee('Northside Recorder')
        ->assertDontSee('Northside')
        ->assertDontSee('Central Recorder');

    expect(substr_count($locationPage->getContent(), 'data-test="customer-activity-event"'))->toBe(2);

    $companyWidePage = $this->actingAs($companyWideAgent)
        ->get(route('customers.workspace', $account))
        ->assertOk()
        ->assertSee('Northside Recorder')
        ->assertSee('Central Recorder')
        ->assertSee('Lakeview Recorder');

    expect(substr_count($companyWidePage->getContent(), 'data-test="customer-activity-event"'))->toBe(4);
});

test('notes and activity use deterministic newest-first pagination', function () {
    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create();
    $location = Location::factory()->create();
    $account = Account::factory()->commercial('Bakery on Main')->create();
    $lead = Lead::factory()->at($location)->from($account)->create();

    foreach (range(1, 11) as $day) {
        Note::factory()->about($lead)->create([
            'body' => match ($day) {
                1 => 'Oldest note',
                11 => 'Newest note',
                default => "Middle note {$day}",
            },
            'created_at' => now()->subDays(11 - $day),
        ]);

        AuditEvent::factory()->about($lead)->create([
            'action' => AuditAction::LeadReceived,
            'actor_name' => match ($day) {
                1 => 'Oldest recorder',
                11 => 'Newest recorder',
                default => "Middle recorder {$day}",
            },
            'created_at' => now()->subDays(11 - $day),
        ]);
    }

    $page = Livewire::actingAs($owner)->test('pages::customers.workspace', ['account' => $account]);

    $page
        ->assertSeeInOrder(['Newest note', 'Middle note 10'])
        ->assertDontSee('Oldest note')
        ->assertSeeInOrder(['Newest recorder', 'Middle recorder 10'])
        ->assertDontSee('Oldest recorder')
        ->call('setPage', 2, 'notesPage')
        ->call('setPage', 2, 'activityPage')
        ->assertSee('Oldest note')
        ->assertSee('Oldest recorder')
        ->assertDontSee('Newest note')
        ->assertDontSee('Newest recorder');
});

test('the workspace returns only to an authorized customer or lead context', function () {
    $lakeview = Location::factory()->create();
    $northside = Location::factory()->create();
    $consultant = User::factory()->withRoleAt(Role::SalesConsultant, $lakeview)->create();
    $account = Account::factory()->commercial('Shared Customer')->create();
    $visible = Lead::factory()->at($lakeview)->from($account)->create();
    $hidden = Lead::factory()->at($northside)->from($account)->create();

    $this->actingAs($consultant)
        ->get(route('customers.workspace', ['account' => $account, 'from' => 'lead', 'lead' => $visible->id]))
        ->assertOk()
        ->assertSee('href="'.route('leads.show', $visible).'"', false);

    $this->actingAs($consultant)
        ->get(route('customers.workspace', ['account' => $account, 'from' => 'lead', 'lead' => $hidden->id]))
        ->assertOk()
        ->assertSee('href="'.route('customers.journey', $account).'"', false)
        ->assertDontSee('href="'.route('leads.show', $hidden).'"', false);
});

test('a note from a repeat customer’s selected job stays on that inquiry and returns to the same stage', function () {
    $branch = Location::factory()->create();
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $branch)->create();
    $job = soldProject($branch, $rep);
    $account = $job->account;
    $newer = Lead::factory()->at($branch)->from($account)->create(['received_at' => now()->addDay()]);
    $context = ['lead' => $job->lead_id, 'project' => $job->id, 'stage' => 'handoff'];

    $customer = route('customers.journey', ['account' => $account, ...$context]);
    $details = route('customers.show', ['account' => $account, ...$context]);
    $activity = route('customers.workspace', ['account' => $account, ...$context, 'from' => 'journey']);

    $this->actingAs($rep)->get($customer)->assertOk()->assertSee($activity)->assertSee($details);
    $this->get($details)->assertOk()->assertSee($customer)->assertSee($activity);

    Livewire::actingAs($rep)->withQueryParams([...$context, 'from' => 'journey'])->test('pages::customers.workspace', ['account' => $account])
        ->assertSet('noteLeadId', (string) $job->lead_id)
        ->set('noteBody', 'Check the garage ceiling on the return visit.')->call('addNote')->assertHasNoErrors()
        ->assertSee($customer)->assertSee($details);

    expect(Note::query()->where('body', 'Check the garage ceiling on the return visit.')->sole()->notable_id)->toBe($job->lead_id);

    Livewire::actingAs($rep)->withQueryParams(['from' => 'journey'])->test('pages::customers.workspace', ['account' => $account])
        ->assertSet('noteLeadId', '')->assertSee('#'.$newer->id);
});

test('an activity link rejects hidden or unrelated records and a project paired with the wrong inquiry', function () {
    $branch = Location::factory()->create();
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $branch)->create();
    $job = soldProject($branch, $rep);
    $another = soldProject($branch, $rep);
    $visible = Lead::factory()->at($branch)->from($job->account)->create();
    $hidden = Lead::factory()->at(Location::factory()->create())->from($job->account)->create();

    foreach ([['project' => $another->id], ['lead' => $hidden->id], ['lead' => $visible->id, 'project' => $job->id]] as $invalid) {
        $this->actingAs($rep)->get(route('customers.workspace', ['account' => $job->account_id, 'from' => 'journey', ...$invalid]))
            ->assertNotFound();
    }
});
