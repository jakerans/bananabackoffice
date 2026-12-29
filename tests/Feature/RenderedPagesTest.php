<?php

use App\Actions\Attachments\AttachFile;
use App\Actions\Estimates\EmailEstimate;
use App\Actions\Estimates\SaveEstimateLineItem;
use App\Actions\Estimates\StartEstimate;
use App\Actions\Projects\ChangeWorkPackages;
use App\Actions\Projects\RecordPayments;
use App\Actions\Projects\RecordWelcomeCall;
use App\Actions\Projects\SetProjectTimeframe;
use App\Actions\Projects\TakeProject;
use App\Actions\Proposals\RecordProposalResult;
use App\Actions\Subcontractors\RecordCompliance;
use App\Enums\EstimateType;
use App\Enums\RateCalculation;
use App\Enums\RateMeasure;
use App\Enums\Role;
use App\Enums\SubcontractorStanding;
use App\Models\AgreementWording;
use App\Models\ComplianceRequirement;
use App\Models\EstimateArea;
use App\Models\EstimateEmail;
use App\Models\EstimateSurface;
use App\Models\EstimateTemplate;
use App\Models\Lead;
use App\Models\Location;
use App\Models\PaintProduct;
use App\Models\PriceBook;
use App\Models\ProductionRate;
use App\Models\Project;
use App\Models\RateCategory;
use App\Models\Subcontractor;
use App\Models\User;
use App\Models\WorkPackage;
use App\Support\Access\CurrentLocation;
use App\Support\Attachments\EstimateMedia;
use App\Support\Pricing\PaintSnapshot;
use App\Support\Pricing\RateSnapshot;
use Dom\HTMLDocument;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

beforeEach(function () {
    $finder = new ExecutableFinder;
    $this->chrome = getenv('CHROME_BIN') ?: $finder->find('google-chrome') ?? $finder->find('chromium')
        ?? $finder->find('chrome', null, [
            getenv('ProgramFiles').'/Google/Chrome/Application',
            getenv('LOCALAPPDATA').'/Google/Chrome/Application',
        ]);
    if (! $this->chrome && is_executable('/Applications/Google Chrome.app/Contents/MacOS/Google Chrome')) {
        $this->chrome = '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
    }
    if (! $this->chrome || ! $finder->find('node')) {
        $message = 'Rendered page checks require Node and Chrome or Chromium. Set CHROME_BIN for a custom path.';
        if (getenv('GITHUB_ACTIONS')) {
            $this->fail($message);
        }
        $this->markTestSkipped($message);
    }
});

/**
 * Capture a single response from the same authenticated test session. The
 * offline renderer can replay it, but cannot submit anything to the site.
 *
 * @param  list<mixed>  $params
 * @return array<string, mixed>
 */
function renderedUpdate(TestCase $test, string $html, string $component, string $action, array $params = []): array
{
    $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    foreach ($document->querySelectorAll('[wire\\:snapshot]') as $element) {
        $snapshot = $element->getAttribute('wire:snapshot');
        if (json_decode($snapshot, true, flags: JSON_THROW_ON_ERROR)['memo']['name'] === $component) {
            return $test->postJson(route('default-livewire.update'), [
                'components' => [[
                    'snapshot' => $snapshot,
                    'updates' => [],
                    'calls' => [['method' => $action, 'params' => $params, 'path' => '']],
                ]],
            ], ['X-Livewire' => 'true'])->assertOk()->json();
        }
    }

    throw new RuntimeException("Missing component {$component}");
}

/**
 * @param  array<string, string>  $updates
 * @return array<string, mixed>
 */
function renderedFields(TestCase $test, string $snapshot, array $updates): array
{
    return $test->postJson(route('default-livewire.update'), [
        'components' => [['snapshot' => $snapshot, 'updates' => $updates, 'calls' => []]],
    ], ['X-Livewire' => 'true'])->assertOk()->json();
}

/** @param array<string, mixed> $fixtures */
function checkRenderedPage(string $chrome, string $scenario, string $html, array $fixtures = []): void
{
    $process = new Process(['node', 'tests/Support/rendered-page.mjs', $chrome], base_path());
    $process->setInput(json_encode(compact('scenario', 'html', 'fixtures'), JSON_THROW_ON_ERROR));
    $process->mustRun();

    expect(trim($process->getOutput()))->toBe('passed');
}

test('staff search keeps the matching account and its manage action together on every screen', function () {
    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create(['name' => 'Morgan Manager']);
    $staff = User::factory()->withRoleAt(Role::SalesConsultant, Location::factory()->create(['name' => 'Lakeview']))->create(['name' => 'Casey Sample']);
    $html = $this->actingAs($owner)->get(route('settings.users'))->assertOk()->getContent();

    checkRenderedPage($this->chrome, 'staff-search', $html, ['manage' => route('settings.users.show', $staff)]);
});

test('staff can reach lead search and open the selected inquiry from the list at every screen size', function () {
    $location = Location::factory()->create();
    $agent = User::factory()->withRoleAt(Role::CallCenterAgent, $location)->create();
    $lead = Lead::factory()->at($location)->assignedTo($agent)->create(['inquiry_name' => 'Maya Patel']);

    $html = $this->actingAs($agent)->get(route('leads', ['view' => 'all']))->assertOk()->getContent();

    checkRenderedPage($this->chrome, 'leads', $html, ['list' => route('leads'), 'inquiry' => route('leads.show', $lead)]);
});

test('the compact menu and keyboard links reach every missing lead field above the footer', function () {
    config(['services.mapbox.token' => 'offline']);
    $location = Location::factory()->create(['name' => 'Harbor Heights and North Riverside Residential Services']);
    $agent = User::factory()->withRoleAt(Role::CallCenterAgent, $location)
        ->withRoleAt(Role::SalesConsultant, Location::factory()->create())->create();
    $html = $this->actingAs($agent)->withSession([CurrentLocation::SESSION_KEY => $location->id])
        ->get(route('leads.create'))->assertOk()->getContent();

    checkRenderedPage($this->chrome, 'intake', $html, [
        'save' => renderedUpdate($this, $html, 'pages::leads.create', 'save'),
        'enterAddressManually' => renderedUpdate($this, $html, 'pages::leads.create', 'enterAddressManually'),
    ]);
});

test('removing a customer link starts on Cancel and returns focus without making the change', function () {
    $location = Location::factory()->create();
    $agent = User::factory()->withRoleAt(Role::CallCenterAgent, $location)->create();
    $lead = bookableLead($location);
    $html = $this->actingAs($agent)->get(route('leads.show', $lead))->assertOk()->getContent();

    checkRenderedPage($this->chrome, 'confirmation', $html, [
        'openUnlinkCustomer' => renderedUpdate($this, $html, 'pages::leads.show', 'openUnlinkCustomer'),
    ]);
    expect($lead->fresh()->account_id)->toBe($lead->account_id);
});

test('receivables cannot open stale job links during overlapping filter updates', function () {
    $this->travelTo('2026-12-14 15:00:00');
    $location = Location::factory()->create();
    $finance = User::factory()->withRoleAt(Role::Finance, $location)->create();
    $job = soldProject($location, User::factory()->withRoleAt(Role::SalesConsultant, $location)->create());
    app(RecordPayments::class)->recordInvoice($job, 'deposit', 'DEP-44', '3000', '2026-12-14', $finance);
    $page = $this->actingAs($finance)->get(route('finance.receivables', ['location' => $location->id]))->assertOk();
    $lookup = '#'.$job->id;
    $first = renderedFields($this, json_encode(livewireSnapshot($page), JSON_THROW_ON_ERROR), ['lookup' => $lookup]);
    $second = renderedFields($this, $first['components'][0]['snapshot'], ['lookup' => 'DEP-44']);

    checkRenderedPage($this->chrome, 'receivables', $page->getContent(), compact('lookup', 'first', 'second'));
});

/** @return array{User, Project, WorkPackage} */
function renderedBooking(): array
{
    $location = Location::factory()->create();
    $sales = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $manager = User::factory()->withRoleAt(Role::ProductionManager, $location)->create();
    $job = soldProject($location, $sales);
    completeHandoff($job, $sales);
    app(TakeProject::class)->handle($job, $manager);
    app(RecordWelcomeCall::class)->handle($job, '2026-12-14', null, $manager);
    app(SetProjectTimeframe::class)->handle($job, '2026-12-28', '2027-01-08', null, null, $manager);
    $packages = app(ChangeWorkPackages::class);
    $package = $packages->addPackage($job, [
        'name' => 'Cabinets', 'scope' => 'Kitchen cabinets', 'workingDays' => '2', 'minimumCrew' => '2',
    ], $manager);
    $window = $packages->proposeWindow($job, $package->id, '2026-12-30', '2026-12-31', $manager);
    $packages->confirmWindow($job, $window->id, 'Pat Customer', 'phone', '2026-12-14', $manager);

    return [$manager, $job, $package];
}

test('crew warnings keep Cancel in place and a late response cannot reopen the assignment', function () {
    $this->travelTo('2026-12-14 15:00:00');
    [$manager, $job, $package] = renderedBooking();
    app(ChangeWorkPackages::class)->setPayout($job, $package->id, '1200', null, $manager);
    $crew = Subcontractor::factory()->standing(SubcontractorStanding::Active)->at($job->location)->create(['crew_size' => null]);
    foreach (ComplianceRequirement::query()->whereNotNull('base_key')->get() as $requirement) {
        app(RecordCompliance::class)->handle($crew, $requirement->id, '2026-10-01', $requirement->expires ? '2027-09-30' : null, false, null, $manager);
    }
    $html = $this->actingAs($manager)->get(route('customers.journey', [
        'account' => $job->account_id, 'project' => $job, 'stage' => 'production',
    ]))->assertOk()->getContent();
    $open = renderedUpdate($this, $html, 'pages::projects.work', 'openAward', [$package->id]);
    $select = renderedFields($this, $open['components'][0]['snapshot'], ['awardSubcontractorId' => (string) $crew->id]);
    $clear = renderedFields($this, $select['components'][0]['snapshot'], ['awardSubcontractorId' => '']);

    checkRenderedPage($this->chrome, 'assignment', $html, compact('open', 'select', 'clear'));
});

test('a booking supports dragging from the job text and returns focus after cancelling a move', function () {
    $this->travelTo('2026-12-14 15:00:00');
    [$manager, $job, $package] = renderedBooking();
    $schedule = $this->actingAs($manager)->get(route('production.schedule', [
        'location' => $job->location_id, 'view' => 'week', 'from' => '2026-12-28',
    ]))->assertOk()->getContent();
    checkRenderedPage($this->chrome, 'dispatch', $schedule, ['package' => $package->id]);

    $html = $this->get(route('customers.journey', [
        'account' => $job->account_id, 'project' => $job, 'stage' => 'production',
    ]))->assertOk()->getContent();
    checkRenderedPage($this->chrome, 'reschedule', $html, [
        'open' => renderedUpdate($this, $html, 'pages::projects.work', 'openReschedule', [$package->id]),
    ]);
});

test('department figures expose revenue and keep row labels in view', function (string $route, string $cards, string $table) {
    $this->travelTo('2026-12-14 15:00:00');
    $location = Location::factory()->create();
    $manager = User::factory()->withRoleAt(Role::LocationManager, $location)->create();
    $sales = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $lead = bookableLead($location);
    bookAppointment($lead, $sales, $manager, '2026-12-17', '10:00');
    $this->travelTo('2026-12-17 21:00:00');
    runAppointment($lead->fresh(), $sales);
    $estimate = estimateFor($lead->fresh(), $sales);
    $proposal = presentEstimate($estimate, $sales);
    app(RecordProposalResult::class)->handle($lead->fresh(), $proposal, 'sold', ['optionId' => $estimate->options->first()->id], $sales);

    $html = $this->actingAs($manager)->get(route($route, ['location' => $location->id]))->assertOk()->getContent();
    checkRenderedPage($this->chrome, 'department', $html, compact('cards', 'table'));
})->with([
    ['sales.reports.figures', 'mobile-salespeople', 'figures-by-salesperson'],
    ['marketing.reports', 'mobile-marketing-sources', 'marketing-by-source'],
]);

test('a deposit task opens beside the selected job with one timeline and a visible invoice action', function () {
    $location = Location::factory()->create(['deposit_percent' => 50]);
    $sales = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $finance = User::factory()->withRoleAt(Role::Finance, $location)->create();
    $job = soldProject($location, $sales, ['awaiting_deposit' => true]);
    $html = $this->actingAs($finance)->get(route('customers.journey', [
        'account' => $job->account_id, 'project' => $job, 'panel' => 'payments', 'queue' => 'home',
    ]))->assertOk()->getContent();

    checkRenderedPage($this->chrome, 'deposit', $html, ['job' => $job->id, 'home' => route('dashboard')]);
});

test('job costing, adjustments and warranty stay within one customer timeline', function (string $panel) {
    $location = Location::factory()->create();
    $finance = User::factory()->withRoleAt(Role::Finance, $location)->create();
    $job = soldProject($location, User::factory()->withRoleAt(Role::SalesConsultant, $location)->create());
    $html = $this->actingAs($finance)->get(route('customers.journey', [
        'account' => $job->account_id, 'project' => $job, 'panel' => $panel, 'stage' => 'handoff',
    ]))->assertOk()->getContent();

    checkRenderedPage($this->chrome, 'job-tools', $html, ['job' => $job->id, 'panel' => $panel]);
})->with(['costing', 'adjustments', 'warranty']);

test('a resumed handoff visibly identifies its job, restores the draft and offers the route back to Home', function () {
    $location = Location::factory()->create();
    $sales = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $job = soldProject($location, $sales, ['title' => 'Exterior siding, trim and detached garage']);
    Livewire::actingAs($sales)->test('pages::projects.handoff', ['project' => $job])
        ->set('handoff.includedScope', 'All four sides.');
    $html = $this->get(route('projects.handoff', ['project' => $job, 'queue' => 'home']))->assertOk()->getContent();

    checkRenderedPage($this->chrome, 'handoff', $html, ['job' => $job->id, 'home' => route('dashboard')]);
});

test('the estimate directory applies column choices and opens the booked lead picker', function () {
    $location = Location::factory()->create();
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $manager = User::factory()->withRoleAt(Role::LocationManager, $location)->create();
    $lead = bookableLead($location);
    bookAppointment($lead, $rep, $manager);
    $estimate = estimateFor($lead->fresh(), $rep);
    $book = PriceBook::companyDefault();
    EstimateTemplate::factory()->create([
        'location_id' => $location->id, 'price_book_id' => $book->id, 'created_by' => $rep->id,
        'name' => 'Bedrooms and hallway',
    ]);

    $index = $this->actingAs($rep)->get(route('estimates.index'))->assertOk()->getContent();
    $openNewEstimate = renderedUpdate($this, $index, 'pages::leads.estimates', 'openNewEstimate');
    $interior = $this->postJson(route('default-livewire.update'), [
        'components' => [[
            'snapshot' => $openNewEstimate['components'][0]['snapshot'],
            'updates' => ['estimateType' => EstimateType::ResidentialInterior->value],
            'calls' => [],
        ]],
    ], ['X-Livewire' => 'true'])->assertOk()->json();
    $start = sendLivewireAction(json_decode($interior['components'][0]['snapshot'], true), 'start')->assertOk()->json();

    $reviewDraft = renderedUpdate($this, $index, 'pages::leads.estimates', 'reviewDraft', [$estimate->id, 'delete']);
    $reviewBulk = renderedUpdate($this, $index, 'pages::leads.estimates', 'reviewBulk', [[$estimate->id], 'archive']);
    checkRenderedPage($this->chrome, 'directory', $index, compact('openNewEstimate', 'interior', 'start', 'reviewDraft', 'reviewBulk'));

    $this->flushHeaders();
    $context = [$lead, $estimate, 'appointment' => $lead->appointments()->sole()->id, 'from' => 'estimates', 'status' => 'draft', 'page' => 2];
    $this->get(route('leads.estimate', $context))->assertOk()->assertSee(route('leads.estimate.present', $context));
    $this->get(route('leads.estimate.present', $context))->assertOk()->assertSee(route('leads.estimate', $context));
});

test('the estimating workspace opens the optional item chooser and a homeowner can add work on a tablet', function () {
    $this->travelTo('2026-10-07 14:00:00');
    $location = Location::factory()->create(['name' => 'ABQ']);
    $manager = User::factory()->withRoleAt(Role::LocationManager, $location)->create();
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $lead = bookableLead($location);
    bookAppointment($lead, $rep, $manager);
    $book = PriceBook::factory()->create();
    $doors = ProductionRate::factory()->create([
        'price_book_id' => $book->id, 'measure' => RateMeasure::Count, 'name' => 'Door rate',
        'rate_category_id' => RateCategory::factory()->create(['price_book_id' => $book->id])->id,
    ]);
    EstimateTemplate::factory()->create([
        'location_id' => $location->id, 'price_book_id' => $book->id, 'created_by' => $rep->id,
        'name' => 'Bedrooms and hallway',
    ]);
    $page = $this->actingAs($rep)->get(route('leads.show', $lead))->assertOk()->getContent();
    $open = renderedUpdate($this, $page, 'pages::leads.proposals', 'openNewEstimate');
    $interior = $this->postJson(route('default-livewire.update'), [
        'components' => [[
            'snapshot' => $open['components'][0]['snapshot'],
            'updates' => ['estimateType' => EstimateType::ResidentialInterior->value],
            'calls' => [],
        ]],
    ], ['X-Livewire' => 'true'])->assertOk()->json();
    checkRenderedPage($this->chrome, 'create', $page, [
        'openNewEstimate' => $open, 'interior' => $interior,
    ]);

    $lead->forceFill(['inquiry_email' => 'homeowner@example.org'])->save();
    config(['mail.customers.enabled' => true, 'mail.customers.test_domains' => ['example.org']]);
    $estimate = app(StartEstimate::class)->handle($lead->refresh(), EstimateType::ResidentialInterior->value, $rep);
    $option = $estimate->options->sole();
    $room = EstimateArea::factory()->for($option, 'option')->create(['name' => 'Bedroom', 'width' => '15', 'length' => '15']);
    EstimateSurface::factory()->for($room, 'area')->create([
        'rate' => (new RateSnapshot('Paint walls', RateMeasure::WallArea, RateCalculation::UnitsPerHour, ['160', null, null, null], true, hourlyRateCents: 30000, customerLabel: 'Paint walls'))->toArray(),
        'paint' => (new PaintSnapshot('Sample paint', 5650, '250', '400', '0.2'))->toArray(),
    ]);
    $extra = app(SaveEstimateLineItem::class)->handle($estimate, $option, null, [
        'name' => 'Paint doors', 'pricing' => 'price', 'price' => '290', 'scope_status' => 'optional',
    ], $rep);
    AgreementWording::factory()->create();
    $this->travelTo('2026-10-08 19:30:00');
    $html = $this->actingAs($rep)->get(route('leads.estimate', [$lead, $estimate]))->assertOk()->getContent();
    $chooseItem = renderedUpdate($this, $html, 'pages::leads.estimate', 'chooseItem', [true]);
    $newArea = sendLivewireAction(json_decode($chooseItem['components'][0]['snapshot'], true), 'newArea', [true])->assertOk()->json();
    $this->flushHeaders();
    $openEstimateContact = renderedUpdate($this, $html, 'pages::leads.estimate', 'openEstimateContact', ['edit']);
    $closeEstimateContact = sendLivewireAction(json_decode($openEstimateContact['components'][0]['snapshot'], true), 'closeEstimateContact')->assertOk()->json();
    $this->flushHeaders();
    $openEstimateSettings = renderedUpdate($this, $html, 'pages::leads.estimate', 'openEstimateSettings');
    checkRenderedPage($this->chrome, 'estimate', $html, compact('chooseItem', 'newArea', 'openEstimateContact', 'closeEstimateContact', 'openEstimateSettings'));

    checkRenderedPage($this->chrome, 'staff', $html, [
        'openStaffShare' => renderedUpdate($this, $html, 'pages::leads.estimate', 'openStaffShare'),
    ]);
    $chooseItem = renderedUpdate($this, $html, 'pages::leads.estimate', 'chooseItem', [false]);
    $newLineItem = sendLivewireAction(json_decode($chooseItem['components'][0]['snapshot'], true), 'newLineItem', [false])->assertOk()->json();
    $openLineMedia = sendLivewireAction(json_decode($newLineItem['components'][0]['snapshot'], true), 'openLineMedia')->assertOk()->json();
    $this->flushHeaders();
    checkRenderedPage($this->chrome, 'line', $html, compact('chooseItem', 'newLineItem', 'openLineMedia'));

    $openEstimateEmail = renderedUpdate($this, $html, 'pages::leads.estimate', 'openEstimateEmail');
    $chooseEmailRecipient = sendLivewireAction(json_decode($openEstimateEmail['components'][0]['snapshot'], true), 'chooseEmailRecipient')->assertOk()->json();
    $closeEstimateContact = sendLivewireAction(json_decode($chooseEmailRecipient['components'][0]['snapshot'], true), 'closeEstimateContact')->assertOk()->json();
    $this->flushHeaders();
    checkRenderedPage($this->chrome, 'send', $html, compact('openEstimateEmail', 'chooseEmailRecipient', 'closeEstimateContact'));

    checkRenderedPage($this->chrome, 'media-empty', $html, [
        'openEstimateMedia' => renderedUpdate($this, $html, 'pages::leads.estimate', 'openEstimateMedia'),
    ]);

    checkRenderedPage($this->chrome, 'template', $html, [
        'openSaveEstimateTemplate' => renderedUpdate($this, $html, 'pages::leads.estimate', 'openSaveEstimateTemplate', []),
    ]);

    $editArea = renderedUpdate($this, $html, 'pages::leads.estimate', 'editArea', [$room->id]);
    $editRoomDetails = sendLivewireAction(json_decode($editArea['components'][0]['snapshot'], true), 'editRoomDetails')->assertOk()->json();
    $this->flushHeaders();
    checkRenderedPage($this->chrome, 'room', $html, compact('editArea', 'editRoomDetails'));

    $addRoomSurface = sendLivewireAction(json_decode($editArea['components'][0]['snapshot'], true), 'addRoomSurface', [true])->assertOk()->json();
    $selectSurfaceRate = sendLivewireAction(json_decode($addRoomSurface['components'][0]['snapshot'], true), 'selectSurfaceRate', [$doors->id])->assertOk()->json();
    $stageRoomSurface = sendLivewireAction(json_decode($selectSurfaceRate['components'][0]['snapshot'], true), 'stageRoomSurface', [], ['surfaceForm.quantity' => '2'])->assertOk()->json();
    $this->flushHeaders();
    checkRenderedPage($this->chrome, 'quantity', $html, compact('editArea', 'addRoomSurface', 'selectSurfaceRate', 'stageRoomSurface'));

    $notes = $this->get(route('leads.estimate', [$lead, $estimate, 'view' => 'notes']))->assertOk()->getContent();
    checkRenderedPage($this->chrome, 'notes', $notes);

    $crew = $this->get(route('leads.estimate', [$lead, $estimate, 'view' => 'work-order']))->assertOk()->getContent();
    checkRenderedPage($this->chrome, 'crew', $crew, [
        'editEstimateNote' => renderedUpdate($this, $crew, 'pages::leads.estimate', 'editEstimateNote', ['crew_note']),
    ]);
    $this->flushHeaders();

    $preview = $this->get(route('leads.estimate.present', [$lead, $estimate]))->assertOk()->getContent();
    $add = renderedUpdate($this, $preview, 'pages::leads.estimate-present', 'chooseExtra', [$extra->scopeKey(), true]);
    $remove = $this->postJson(route('default-livewire.update'), [
        'components' => [[
            'snapshot' => $add['components'][0]['snapshot'],
            'updates' => [],
            'calls' => [['method' => 'chooseExtra', 'params' => [$extra->scopeKey(), false], 'path' => '']],
        ]],
    ], ['X-Livewire' => 'true'])->assertOk()->json();
    checkRenderedPage($this->chrome, 'preview', $preview, [
        'chooseExtra' => $add, 'removeExtra' => $remove,
    ]);
    expect($option->refresh()->total_cents)->toBe(100900);

    $visit = runAppointment($lead, $rep);
    $estimate->refresh()->forceFill(['appointment_id' => $visit->id])->save();
    $delivery = EstimateEmail::factory()->create([
        'sent_by' => $rep->id, 'estimate_id' => $estimate->id, 'to_address' => $lead->inquiry_email,
        'version' => EmailEstimate::version($estimate, $estimate->options->sole()),
        'message' => ['subject' => 'Your interior estimate', 'body' => 'Please review the bedroom options.',
            'total' => $option->total_cents, 'files' => []],
    ]);
    $activity = $this->get(route('leads.estimate', [$lead, $estimate]))->assertOk()->getContent();
    checkRenderedPage($this->chrome, 'activity', $activity);
    auth()->logout();
    $customer = $this->get($delivery->customerUrl())->assertOk()->getContent();
    $reviewAgreement = renderedUpdate($this, $customer, 'pages::leads.customer-estimate', 'reviewAgreement');
    $chooseReviewExtra = sendLivewireAction(json_decode($reviewAgreement['components'][0]['snapshot'], true), 'chooseReviewExtra', [$extra->scopeKey(), true])->assertOk()->json();
    $continueToSignature = sendLivewireAction(json_decode($chooseReviewExtra['components'][0]['snapshot'], true), 'continueToSignature')->assertOk()->json();
    $backToEstimate = sendLivewireAction(json_decode($continueToSignature['components'][0]['snapshot'], true), 'backToEstimate')->assertOk()->json();
    $backToOptions = sendLivewireAction(json_decode($continueToSignature['components'][0]['snapshot'], true), 'backToOptions')->assertOk()->json();
    $requestDecline = renderedUpdate($this, $customer, 'pages::leads.customer-estimate', 'requestDecline');
    $cancelDecline = sendLivewireAction(json_decode($requestDecline['components'][0]['snapshot'], true), 'cancelDecline')->assertOk()->json();
    checkRenderedPage($this->chrome, 'customer', $customer, compact(
        'reviewAgreement', 'chooseReviewExtra', 'continueToSignature', 'backToOptions', 'backToEstimate', 'requestDecline', 'cancelDecline',
    ));

    Storage::fake('files');
    $this->actingAs($rep);
    foreach (['first.pdf', 'second.pdf'] as $name) {
        app(AttachFile::class)->handle($estimate, EstimateMedia::kind($option, 'private'),
            UploadedFile::fake()->create($name, 100, 'application/pdf'), 'update', $rep);
    }
    $media = $this->get(route('leads.estimate', [$lead, $estimate]))->assertOk()->getContent();
    checkRenderedPage($this->chrome, 'media', $media, [
        'openEstimateMedia' => renderedUpdate($this, $media, 'pages::leads.estimate', 'openEstimateMedia'),
    ]);
});

test('a rep can review the affected work and add another product swap on a tablet', function () {
    $this->travelTo('2026-10-07 14:00:00');
    $location = Location::factory()->create(['name' => 'ABQ']);
    $manager = User::factory()->withRoleAt(Role::LocationManager, $location)->create();
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $lead = bookableLead($location, attributes: ['inquiry_name' => 'Backoffice Test 06']);
    bookAppointment($lead, $rep, $manager);
    $book = PriceBook::factory()->create();
    $rate = ProductionRate::factory()->create(['price_book_id' => $book->id]);
    $estimate = app(StartEstimate::class)->handle($lead->refresh(), EstimateType::ResidentialInterior->value, $rep);
    $room = EstimateArea::factory()->for($estimate->options->sole(), 'option')->create(['name' => 'Bedroom', 'width' => '12', 'length' => '12']);
    foreach (['Interior Premium', 'Trim Enamel'] as $index => $name) {
        $paint = PaintProduct::factory()->create(['price_book_id' => $book->id, 'name' => $name]);
        EstimateSurface::factory()->for($room, 'area')->create([
            'production_rate_id' => $rate->id,
            'paint_product_id' => $paint->id, 'paint' => PaintSnapshot::fromPaintProduct($paint->refresh())->toArray(),
            'scope_status' => $index === 0 ? 'included' : 'optional',
            'rate' => (new RateSnapshot($index === 0 ? 'Paint Walls' : 'Paint Trim', RateMeasure::WallArea, RateCalculation::UnitsPerHour, ['160', null, null, null], true, hourlyRateCents: 30000))->toArray(),
        ]);
    }

    $html = $this->actingAs($rep)->get(route('leads.estimate', [$lead, $estimate]))->assertOk()->getContent();
    $open = renderedUpdate($this, $html, 'pages::leads.estimate', 'openProductSwap');
    $choose = sendLivewireAction(json_decode($open['components'][0]['snapshot'], true), 'chooseSwapSource', [0, (string) $room->surfaces->firstOrFail()->paint_product_id])->assertOk()->json();
    $add = sendLivewireAction(json_decode($choose['components'][0]['snapshot'], true), 'addProductSwap')->assertOk()->json();
    checkRenderedPage($this->chrome, 'swap', $html, [
        'openProductSwap' => $open, 'chooseSwapSource' => $choose, 'addProductSwap' => $add,
    ]);
    $this->flushHeaders();
    $editArea = renderedUpdate($this, $html, 'pages::leads.estimate', 'editArea', [$room->id]);
    $editRoomSurface = sendLivewireAction(json_decode($editArea['components'][0]['snapshot'], true), 'editRoomSurface', [0])->assertOk()->json();
    $chooseSurfaceProduct = sendLivewireAction(json_decode($editRoomSurface['components'][0]['snapshot'], true), 'chooseSurfaceProduct',
        [$room->surfaces->last()->paint_product_id, null])->assertOk()->json();
    checkRenderedPage($this->chrome, 'products', $html, compact('editArea', 'editRoomSurface', 'chooseSurfaceProduct'));
});

test('line materials show whole dollar rows and round the combined price once on a tablet', function () {
    $location = Location::factory()->create(['name' => 'ABQ']);
    $manager = User::factory()->withRoleAt(Role::LocationManager, $location)->create();
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $lead = bookableLead($location);
    bookAppointment($lead, $rep, $manager);
    $book = PriceBook::factory()->create(['hourly_rate_cents' => 19600]);
    ProductionRate::factory()->create(['price_book_id' => $book->id]);
    $premium = PaintProduct::factory()->create(['price_book_id' => $book->id, 'name' => 'Interior Premium', 'price_cents' => 18700]);
    $enamel = PaintProduct::factory()->create(['price_book_id' => $book->id, 'name' => 'Interior Ultra Premium', 'price_cents' => 21900]);
    $estimate = app(StartEstimate::class)->handle($lead->refresh(), EstimateType::ResidentialInterior->value, $rep);
    $html = $this->actingAs($rep)->get(route('leads.estimate', [$lead, $estimate]))->assertOk()->getContent();
    $chooseItem = renderedUpdate($this, $html, 'pages::leads.estimate', 'chooseItem', [false]);
    $newLineItem = sendLivewireAction(json_decode($chooseItem['components'][0]['snapshot'], true), 'newLineItem', [false])->assertOk()->json();
    $first = sendLivewireAction(json_decode($newLineItem['components'][0]['snapshot'], true), 'chooseLineMaterial',
        [$premium->id, null], ['lineItemForm.hours' => '1'])->assertOk()->json();
    $second = sendLivewireAction(json_decode($first['components'][0]['snapshot'], true), 'chooseLineMaterial',
        [$enamel->id, null], ['lineItemForm.materials.0.quantity' => '0.5'])->assertOk()->json();
    $removeLineMaterial = sendLivewireAction(json_decode($second['components'][0]['snapshot'], true), 'removeLineMaterial',
        [1], ['lineItemForm.materials.1.quantity' => '0.5'])->assertOk()->json();
    checkRenderedPage($this->chrome, 'materials', $html, compact('chooseItem', 'newLineItem', 'first', 'second', 'removeLineMaterial'));
});

test('a saved custom line reopens with work hours and steps back to the adjacent room', function () {
    $location = Location::factory()->create();
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $manager = User::factory()->withRoleAt(Role::LocationManager, $location)->create();
    $lead = bookableLead($location);
    bookAppointment($lead, $rep, $manager);
    $estimate = estimateFor($lead->refresh(), $rep, []);
    $option = $estimate->options->sole();
    $room = EstimateArea::factory()->for($option, 'option')->create(['name' => 'Hall']);
    EstimateSurface::factory()->for($room, 'area')->create();
    $paint = PaintProduct::factory()->create(['price_book_id' => $estimate->price_book_id, 'price_cents' => 18700]);
    $primer = PaintProduct::factory()->create(['price_book_id' => $estimate->price_book_id, 'price_cents' => 21900]);
    $line = app(SaveEstimateLineItem::class)->handle($estimate, $option, null, [
        'name' => 'Prep', 'pricing' => 'price', 'price' => '100', 'work_order_hours' => '2.25',
        'materials' => [
            ['paint_product_id' => $paint->id, 'quantity' => '0.5'],
            ['paint_product_id' => $primer->id, 'quantity' => '0.5'],
        ],
    ], $rep);
    $html = $this->actingAs($rep)->get(route('leads.estimate', [$lead, $estimate]))->assertOk()->getContent();
    $editLineItem = renderedUpdate($this, $html, 'pages::leads.estimate', 'editLineItem', [$line->id]);
    $navigateWork = sendLivewireAction(json_decode($editLineItem['components'][0]['snapshot'], true), 'navigateWork', [true, -1])->assertOk()->json();
    $this->flushHeaders();
    checkRenderedPage($this->chrome, 'crew-cards', $this->get(route('leads.estimate', [$lead, $estimate, 'view' => 'work-order']))->assertOk()->getContent());
    checkRenderedPage($this->chrome, 'saved-line', $html, compact('editLineItem', 'navigateWork'));
});
