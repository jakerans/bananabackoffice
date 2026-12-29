<?php

use App\Actions\Projects\HandleAmbassadorObligation;
use App\Actions\Projects\ReconcileJobCosts;
use App\Actions\Projects\RecordAmbassadorPackage;
use App\Actions\Projects\RecordJobCosts;
use App\Actions\Projects\RecordPayments;
use App\Enums\AppointmentState;
use App\Enums\LeadStatus;
use App\Enums\ProjectProductionState;
use App\Enums\ProposalResult;
use App\Enums\Role;
use App\Models\Appointment;
use App\Models\Location;
use App\Models\Project;
use App\Models\Proposal;
use App\Models\Subcontractor;
use App\Models\User;
use App\Support\Access\CurrentLocation;
use App\Support\Projects\JobJourneyStep;

test('guests are redirected to the login page', function () {
    $response = $this->get(route('dashboard'));
    $response->assertRedirect(route('login'));
});

test('upcoming crews are a dated schedule preview and leave both Home task slots available', function () {
    $this->travelTo('2026-12-11 16:00:00');
    $location = Location::factory()->create(['timezone' => 'America/New_York']);
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $pm = User::factory()->withRoleAt(Role::ProductionManager, $location)->create();
    $otherPm = User::factory()->withRoleAt(Role::ProductionManager, $location)->create();
    $crew = Subcontractor::factory()->create();
    $schedule = function (string $name, string $day, User $owner) use ($location, $rep, $crew): void {
        $job = soldProject($location, $rep, ['production_manager_id' => $owner->id, 'production_state' => ProjectProductionState::Scheduled]);
        completeHandoff($job, $rep);
        $package = $job->workPackages()->forceCreate(['position' => 1, 'name' => $name, 'scope' => 'Paint walls.', 'working_days' => 1,
            'minimum_crew' => 1, 'scheduled_first_day' => $day, 'scheduled_last_day' => $day, 'payout_cents' => 80000]);
        $package->awards()->forceCreate(['subcontractor_id' => $crew->id, 'first_day' => $day, 'last_day' => $day, 'payout_cents' => 80000,
            'accepted_by' => 'Crew lead', 'acceptance_method' => 'phone', 'accepted_on' => '2026-12-10']);
    };
    $schedule('Later package beyond preview', '2026-12-18', $pm);
    $schedule('Second upcoming package', '2026-12-15', $pm);
    $schedule('Earliest upcoming package', '2026-12-14', $pm);
    $schedule('Other manager package', '2026-12-14', $otherPm);
    foreach (['Due first', 'Due second'] as $name) {
        $job = soldProject($location, $rep, ['title' => $name, 'production_manager_id' => $pm->id, 'production_state' => ProjectProductionState::PreProduction]);
        completeHandoff($job, $rep);
    }

    $this->actingAs($pm)->get(route('dashboard'))->assertOk()->assertSeeTextInOrder([
        'Next customer tasks', 'Due first', 'Prepare welcome call', 'Due second', 'Prepare welcome call',
        'Upcoming crew starts', 'Earliest upcoming package', 'Crew starts Mon, Dec 14', 'Second upcoming package', 'Crew starts Tue, Dec 15',
    ])->assertDontSee('Later package beyond preview')->assertDontSee('Other manager package')->assertDontSee('Confirm crew started')
        ->assertDontSee($crew->business_name);
    $crew->locations()->attach($location);
    $schedule('Newer job starting now', '2026-12-11', $pm);
    $schedule('Another manager starting now', '2026-12-11', $otherPm);
    $this->get(route('dashboard'))->assertOk()->assertSeeTextInOrder([
        'Today’s schedule', $crew->business_name, 'Newer job starting now', 'My work today', $crew->business_name, 'Scheduled',
        'Confirm crew started', 'Due first', 'Prepare welcome call', 'Upcoming crew starts', 'Earliest upcoming package',
    ])->assertDontSee('Due second')->assertDontSee('Another manager starting now');
    $this->actingAs($rep)->get(route('dashboard'))->assertOk()->assertDontSee('Upcoming crew starts')->assertDontSee($crew->business_name);
});

test('Home separates logged updates from crews still due and resets on the location’s next day', function () {
    $this->travelTo('2026-12-12 07:59:00');
    $location = Location::factory()->create(['timezone' => 'America/Los_Angeles']);
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $pm = User::factory()->withRoleAt(Role::ProductionManager, $location)->create();
    $colleague = User::factory()->withRoleAt(Role::ProductionManager, $location)->create();
    $job = soldProject($location, $rep, ['production_manager_id' => $pm->id, 'production_state' => ProjectProductionState::InProgress]);
    completeHandoff($job, $rep);
    $crew = Subcontractor::factory()->create();
    $underway = function (string $name, int $position) use ($job, $crew) {
        $package = $job->workPackages()->forceCreate(['name' => $name, 'position' => $position, 'payout_cents' => 80000,
            'scope' => 'Paint walls.', 'working_days' => 3, 'minimum_crew' => 1, 'work_started_on' => '2026-12-10',
            'scheduled_first_day' => '2026-12-10', 'scheduled_last_day' => '2026-12-14']);
        $package->awards()->forceCreate(['subcontractor_id' => $crew->id, 'first_day' => '2026-12-10', 'last_day' => '2026-12-14',
            'payout_cents' => 80000, 'accepted_by' => 'Crew lead', 'acceptance_method' => 'phone', 'accepted_on' => '2026-12-09']);

        return $package;
    };
    $kitchen = $underway('Kitchen', 1);
    $hall = $underway('Hall', 2);
    $log = ['work_done' => 'Patched the walls.', 'recorded_by' => $pm->id, 'recorded_by_name' => $pm->name, 'work_day' => '2026-12-11'];
    $kitchen->dailyUpdates()->forceCreate($log);
    $home = fn () => $this->actingAs($pm)->get(route('dashboard'));
    $finish = fn ($package): string => route('customers.journey', ['account' => $job->account_id, 'project' => $job->id,
        'stage' => 'production', 'finish_package' => $package->id, 'queue' => 'home']).'#work-progress-'.$package->id;

    $home()->assertSee('daily_update='.$hall->id.'&amp;queue=home#work-progress-'.$hall->id, false)
        ->assertSeeInOrder([$hall->name, 'Log daily update', $finish($hall), 'Mark crew work finished',
            'Crew updates logged today', $kitchen->name, 'Updated today by '.$pm->name, 'View daily update', $finish($kitchen), 'Mark crew work finished']);
    $hall->dailyUpdates()->forceCreate($log);
    $home()->assertDontSee('Log daily update')->assertSee('Updated today by '.$pm->name);
    $this->actingAs($colleague)->get(route('dashboard'))->assertDontSee('Crew updates logged today')->assertDontSee('Mark crew work finished');

    $hall->forceFill(['work_finished_on' => '2026-12-11'])->save();
    $home()->assertDontSee($finish($hall))->assertSee($finish($kitchen));

    $this->travel(1)->minute();
    $home()->assertSee('Log daily update')->assertSee($finish($kitchen))->assertDontSee('Crew updates logged today');
});

test('Home offers branch handoffs for review alongside the PM’s own work', function () {
    $here = Location::factory()->create();
    $elsewhere = Location::factory()->create();
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $here)->create();
    $pm = User::factory()->withRoleAt(Role::ProductionManager, $here)->withRoleAt(Role::ProductionManager, $elsewhere)->create();
    $ready = soldProject($here, $rep, ['title' => 'Unclaimed interior']);
    $held = soldProject($here, $rep, ['awaiting_deposit' => true]);
    $missing = soldProject($here, $rep);
    $cancelled = soldProject($here, $rep);
    $other = soldProject($elsewhere, User::factory()->withRoleAt(Role::SalesConsultant, $elsewhere)->create());
    $own = soldProject($here, $rep, ['production_manager_id' => $pm->id, 'production_manager_name' => $pm->name]);
    foreach ([$ready, $held, $cancelled, $own] as $job) {
        completeHandoff($job, $rep);
    }
    completeHandoff($other, $other->lead->assignee);
    $cancelled->forceFill(['cancelled_at' => now()])->save();
    $link = fn (Project $job): string => JobJourneyStep::reviewHandoffUrl($job, ['queue' => 'home']);
    $page = $this->actingAs($pm)->withSession([CurrentLocation::SESSION_KEY => $here->id])->get(route('dashboard'))->assertOk()
        ->assertSee('Prepare welcome call')->assertSee($ready->account->display_name)->assertSee($ready->title)->assertSee($link($ready));
    $page->assertSeeInOrder([$link($held), $held->account->display_name, $link($held)])
        ->assertDontSee(route('customers.journey', ['account' => $held->account_id, 'project' => $held->id]))
        ->assertSee('Review handoff')->assertSee('Finance');
    foreach ([$missing, $cancelled, $other, $own] as $unavailable) {
        $page->assertDontSee($link($unavailable));
    }
    $this->withSession([CurrentLocation::SESSION_KEY => $elsewhere->id])->get(route('dashboard'))->assertOk()
        ->assertSee($link($other))->assertDontSee($link($ready));
    $this->get($link($other))->assertOk()->assertSeeHtml('href="'.route('dashboard').'"')->assertSessionHas(CurrentLocation::SESSION_KEY, $elsewhere->id);
    $this->get(route('dashboard'))->assertOk()->assertSee($link($other))->assertDontSee($link($ready));
});

test('Home puts a handoff the PM can take ahead of two newer deposit holds', function () {
    $location = Location::factory()->create();
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $pm = User::factory()->withRoleAt(Role::ProductionManager, $location)->create();
    $ready = soldProject($location, $rep);
    $latestHold = soldProject($location, $rep, ['awaiting_deposit' => true]);
    $earlierHold = soldProject($location, $rep, ['awaiting_deposit' => true]);

    completeHandoff($ready, $rep);
    $this->travel(1)->minutes();
    completeHandoff($earlierHold, $rep);
    $this->travel(1)->minutes();
    completeHandoff($latestHold, $rep);

    $this->actingAs($pm)->get(route('dashboard'))->assertOk()
        ->assertSeeTextInOrder([$ready->account->display_name, 'Ready to take', $latestHold->account->display_name, 'Finance'])
        ->assertDontSee(JobJourneyStep::reviewHandoffUrl($earlierHold, ['queue' => 'home']));
});

test('authenticated users can visit the dashboard', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $response = $this->get(route('dashboard'));
    $response->assertOk();
});

test('every role can open Home in an active location', function (Role $role) {
    $location = Location::factory()->create();
    $user = User::factory()->withRoleEverywhere($role)->create();

    $this->actingAs($user)->get(route('dashboard'))->assertOk()
        ->assertSee('My work today')->assertSee($location->name)->assertDontSee('No access assigned yet');
})->with(Role::cases());

test('a staff member with no grants is told no access has been assigned', function () {
    Location::factory()->create();

    $this->actingAs(User::factory()->create())
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('No access assigned yet')
        ->assertDontSee('Coming soon');
});

test('an owner is prompted to add the first location when none exist', function () {
    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create();

    $this->actingAs($owner)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('Add your first location')
        ->assertDontSee('No access assigned yet');
});

test('home prioritizes the salesperson’s daily work and leaves the center directory in navigation', function () {
    $location = Location::factory()->create();

    $user = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('My work today')
        ->assertSee('Open today’s sales visits')
        ->assertSee(route('sales.home'), false)
        ->assertSee('Color Studio')
        ->assertDontSeeHtml('id="centers-heading"')
        ->assertDontSeeHtml('id="external-heading"')
        ->assertDontSee('Finance Center')
        ->assertDontSee('Marketing Center');
});

test('the location switcher lists only authorized locations', function () {
    $lakeview = Location::factory()->create(['name' => 'Lakeview']);
    $riverside = Location::factory()->create(['name' => 'Riverside']);
    Location::factory()->create(['name' => 'Northside']);

    $user = User::factory()
        ->withRoleAt(Role::SalesConsultant, $lakeview)
        ->withRoleAt(Role::SalesConsultant, $riverside)
        ->create();

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('Lakeview')
        ->assertSee('Riverside')
        ->assertDontSee('Northside')
        ->assertDontSee('All Locations');
});

test('my work today offers the jobs the person can do in the selected location', function () {
    $north = Location::factory()->create();
    $south = Location::factory()->create();
    $person = User::factory()->withRoleAt(Role::CallCenterAgent, $north)->withRoleAt(Role::ProductionManager, $south)->create();

    $this->actingAs($person)->withSession([CurrentLocation::SESSION_KEY => $north->id])->get(route('dashboard'))
        ->assertSee('My work today')->assertSee('Work the call queue')->assertSee('Find a customer or start an inquiry')
        ->assertDontSee('Open production jobs')->assertDontSee('Review customer receivables');
    $this->withSession([CurrentLocation::SESSION_KEY => $south->id])->get(route('dashboard'))
        ->assertSee('Open production jobs')->assertSeeHtml(route('production.workspace', ['location' => $south->id]))
        ->assertDontSee('Work the call queue')->assertDontSee('Find a customer or start an inquiry');
});

test('the location switcher offers all locations only with a company-wide grant', function () {
    Location::factory()->create(['name' => 'Lakeview']);

    $agent = User::factory()->withRoleEverywhere(Role::CallCenterAgent)->create();

    $this->actingAs($agent)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('All Locations');
});

test('an unfinished first visit stays on Home until the assigned rep records the outcome', function () {
    $this->travelTo('2026-12-01 14:00:00');
    $branch = Location::factory()->create();
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $branch)->create();
    $other = User::factory()->withRoleAt(Role::SalesConsultant, $branch)->create();
    $lead = bookableLead($branch);
    $visit = bookAppointment($lead, $rep, User::factory()->withRoleAt(Role::LocationManager, $branch)->create())->appointment;
    $report = route('leads.report', [$lead, $visit]);
    $this->travelTo($visit->ends_at);
    $this->actingAs($other)->get(route('dashboard'))->assertOk()->assertDontSee($report);
    $this->actingAs($rep)->get(route('dashboard'))->assertOk()->assertSeeInOrder(['Report due', $report, 'Finish visit report']);
    $this->travel(1)->day();
    $this->get(route('dashboard'))->assertOk()->assertSee($report);
    runAppointment($lead->refresh(), $rep);
    $this->get(route('dashboard'))->assertOk()->assertDontSee($report);
});

test('Finance sees deposits that need an invoice before older unpaid invoices fill Home', function () {
    $this->travelTo('2026-12-02 14:00:00');
    $location = Location::factory()->create();
    $finance = User::factory()->withRoleAt(Role::Finance, $location)->create();
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    foreach (['D100', 'D101'] as $number) {
        $older = soldProject($location, $rep, ['awaiting_deposit' => true, 'sold_at' => now()->subDay()]);
        app(RecordPayments::class)->recordInvoice($older, 'deposit', $number, '2,500', '2026-12-02', $finance);
    }
    $new = soldProject($location, $rep, ['awaiting_deposit' => true, 'sold_at' => now()]);

    $this->actingAs($finance)->get(route('dashboard'))->assertOk()
        ->assertSee(route('customers.journey', ['account' => $new->account_id, 'project' => $new, 'panel' => 'payments', 'queue' => 'home']).'#project-step-payments')
        ->assertSeeInOrder(['Prepare deposit invoice', 'Check deposit balance']);
});

test('Finance sees outstanding deposits only in the active location and without a competing approval', function () {
    $this->travelTo('2026-12-02 14:00:00');
    [$north, $south] = Location::factory()->count(2)->create();
    $finance = User::factory()->withRoleAt(Role::Finance, $north)->withRoleAt(Role::Finance, $south)->create();
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $north)->create();
    $manager = User::factory()->withRoleAt(Role::LocationManager, $north)->create();
    $job = soldProject($north, $rep, ['awaiting_deposit' => true]);
    $elsewhere = soldProject($south, User::factory()->withRoleAt(Role::SalesConsultant, $south)->create(), ['awaiting_deposit' => true]);
    $target = fn (Project $project) => route('customers.journey', ['account' => $project->account_id, 'project' => $project, 'panel' => 'payments', 'queue' => 'home']);
    $url = $target($job).'#project-step-payments';
    $this->actingAs($rep)->get(route('dashboard'))->assertOk()->assertDontSee($url);
    $this->actingAs($finance)->withSession([CurrentLocation::SESSION_KEY => $north->id])->get(route('dashboard'))
        ->assertOk()->assertSee($url)->assertSee('Prepare deposit invoice')->assertDontSee($target($elsewhere));
    $record = app(RecordPayments::class);
    $invoice = $record->recordInvoice($job, 'deposit', 'D100', '2,500', '2026-12-02', $finance);
    $this->get(route('dashboard'))->assertSee('Check deposit balance')->assertSee($target($job).'#invoice-'.$invoice->id);
    $receipt = $record->recordPayment($job, $invoice->id, '2,500', 'card', '2026-12-02', 'test-card', null, $manager);
    $this->get(route('dashboard'))->assertOk()->assertSee($target($job).'#payment-'.$receipt->id)->assertDontSee($url);
});

test('today opens the salesperson’s exact visit and due callback at the selected location', function () {
    $this->travelTo('2026-12-02 14:00:00');
    $north = Location::factory()->create(['timezone' => 'America/New_York']);
    $south = Location::factory()->create();
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $north)->withRoleAt(Role::SalesConsultant, $south)->create();
    $lead = bookableLead($north, $rep, ['status' => LeadStatus::AppointmentBooked]);
    $visit = Appointment::factory()->forLead($lead)->with($rep)->at(now()->addHour())->create();
    $other = bookableLead($south, $rep, ['status' => LeadStatus::AppointmentBooked]);
    $elsewhere = Appointment::factory()->forLead($other)->with($rep)->at(now()->addHour())->create();
    $pending = bookableLead($north, $rep, ['status' => LeadStatus::AppointmentRun]);
    $callback = Proposal::factory()->forLead($pending)->create(['follow_up_on' => '2026-12-01', 'result' => ProposalResult::Pending]);
    $later = Proposal::factory()->forLead($pending)->create(['follow_up_on' => '2026-12-03', 'result' => ProposalResult::Pending]);
    $customerVisit = route('customers.journey', ['account' => $lead->account_id, 'lead' => $lead->id, 'appointment' => $visit->id, 'queue' => 'home']);
    $customerCallback = route('customers.journey', ['account' => $pending->account_id, 'lead' => $pending->id, 'stage' => 'estimate', 'queue' => 'home']);

    $this->actingAs($rep)->withSession([CurrentLocation::SESSION_KEY => $north->id])->get(route('dashboard'))->assertOk()
        ->assertSeeInOrder(['Today’s schedule', '10:00 AM EST', 'Estimate visit', $customerVisit, $lead->account->display_name, 'Review the visit and discovery', 'My work today',
            $customerCallback, $pending->account->display_name, 'Call about the estimate'])
        ->assertSee('Review the visit and discovery')->assertSee('appointment='.$visit->id.'#discovery')
        ->assertSee('Call about the estimate')->assertSee('#estimate-follow-up-'.$callback->id)
        ->assertDontSee('appointment='.$elsewhere->id.'#discovery')->assertDontSee('#estimate-follow-up-'.$later->id);
    $this->get($customerVisit)->assertOk()->assertSee($lead->property->summary())->assertSee('appointment='.$visit->id)->assertSee('My work today');
    $this->get($customerCallback)->assertOk()->assertSee('#estimate-follow-up-'.$callback->id);
});

test('Home groups local-day estimate callbacks beneath the customer’s return visit and keeps unrelated callbacks in the preview', function () {
    $this->travelTo('2026-12-03 01:00:00');
    $location = Location::factory()->create(['timezone' => 'America/New_York']);
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $lead = bookableLead($location, $rep, ['status' => LeadStatus::AppointmentBooked]);
    $lead->account->forceFill(['display_name' => 'Taylor Testhouse'])->save();
    $prior = Appointment::factory()->forLead($lead)->with($rep)->at(now()->subDays(2))->create(['state' => AppointmentState::Run]);
    $return = Appointment::factory()->forLead($lead)->with($rep)->at(now()->addHour())->create(['follows_appointment_id' => $prior->id]);
    $otherInquiry = bookableLead($location, $rep, [
        'account_id' => $lead->account_id, 'property_id' => $lead->property_id, 'contact_id' => $lead->contact_id, 'status' => LeadStatus::AppointmentRun,
    ]);
    $sameInquiryCallback = Proposal::factory()->forLead($lead)->create(['name' => 'Interior repaint', 'follow_up_on' => '2026-12-02']);
    $otherInquiryCallback = Proposal::factory()->forLead($otherInquiry)->create(['name' => 'Porch rails', 'follow_up_on' => '2026-12-02']);
    $unrelated = bookableLead($location, $rep, ['status' => LeadStatus::AppointmentRun]);
    $next = Proposal::factory()->forLead($unrelated)->create(['follow_up_on' => '2026-12-02']);
    $another = Proposal::factory()->forLead($unrelated)->create(['follow_up_on' => '2026-12-02']);

    $page = $this->actingAs($rep)->get(route('dashboard'))->assertOk()
        ->assertSeeInOrder(['Good evening', 'Wednesday, December 2, 2026', 'Today’s schedule', '9:00 PM EST', 'Return visit',
            'Taylor Testhouse', 'appointment='.$return->id.'#discovery', 'Call about Interior repaint', 'Call about Porch rails'])
        ->assertSee(route('customers.journey', ['account' => $lead->account_id, 'lead' => $lead, 'stage' => 'estimate']).'#estimate-follow-up-'.$sameInquiryCallback->id)
        ->assertSee(route('customers.journey', ['account' => $lead->account_id, 'lead' => $otherInquiry, 'stage' => 'estimate']).'#estimate-follow-up-'.$otherInquiryCallback->id)
        ->assertSee('#estimate-follow-up-'.$next->id)->assertSee('#estimate-follow-up-'.$another->id);
    expect(substr_count($page->getContent(), 'Taylor Testhouse'))->toBe(1);
});

test('Home keeps a callback separate when only the customer name, a different day, or a first visit matches', function (string $case) {
    $this->travelTo('2026-12-02 14:00:00');
    $location = Location::factory()->create(['timezone' => 'America/New_York']);
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $lead = bookableLead($location, $rep, ['status' => LeadStatus::AppointmentBooked]);
    $lead->account->forceFill(['display_name' => 'Morgan Testhouse'])->save();
    $prior = $case === 'first visit' ? null : Appointment::factory()->forLead($lead)->with($rep)->at(now()->subDays(2))->create(['state' => AppointmentState::Run]);
    Appointment::factory()->forLead($lead)->with($rep)->at(now()->addHour())->create(['follows_appointment_id' => $prior?->id]);
    $inquiry = $case === 'same name' ? bookableLead($location, $rep, ['status' => LeadStatus::AppointmentRun]) : $lead;
    $inquiry->account->forceFill(['display_name' => 'Morgan Testhouse'])->save();
    $callback = Proposal::factory()->forLead($inquiry)->create(['follow_up_on' => $case === 'different day' ? '2026-12-01' : '2026-12-02']);

    $page = $this->actingAs($rep)->get(route('dashboard'))->assertOk()
        ->assertSee('Call about the estimate')->assertSee('#estimate-follow-up-'.$callback->id);
    expect(substr_count($page->getContent(), 'Morgan Testhouse'))->toBe(2);
})->with(['same name', 'different day', 'first visit']);

test('production sees its released assigned work and finance can open final billing at the selected branch', function () {
    $location = Location::factory()->create();
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $pm = User::factory()->withRoleAt(Role::ProductionManager, $location)->create();
    $finance = User::factory()->withRoleAt(Role::Finance, $location)->create();
    $ready = soldProject($location, $rep, ['title' => 'Ready exterior', 'production_manager_id' => $pm->id, 'production_state' => ProjectProductionState::PreProduction, 'awaiting_deposit' => false]);
    completeHandoff($ready, $rep);
    $held = soldProject($location, $rep, ['title' => 'Held fence', 'production_manager_id' => $pm->id, 'awaiting_deposit' => true]);
    completeHandoff($held, $rep);
    $finished = soldProject($location, $rep, ['title' => 'Signed interior', 'production_state' => ProjectProductionState::SignedOff]);

    $customerJob = fn (Project $job): string => route('customers.journey', ['account' => $job->account_id, 'project' => $job->id, 'queue' => 'home']);
    $this->actingAs($pm)->get(route('dashboard'))->assertOk()->assertSeeInOrder([$customerJob($ready), $ready->account->display_name, 'Prepare welcome call'])
        ->assertSee('Ready exterior')->assertSee('#project-step-welcome')->assertDontSee('Held fence')->assertDontSee('Review final billing');
    $this->actingAs($finance)->get(route('dashboard'))->assertOk()->assertSeeInOrder([$customerJob($finished), $finished->account->display_name, 'Review final billing'])
        ->assertSee(route('customers.journey', ['account' => $finished->account_id, 'project' => $finished, 'panel' => 'payments', 'queue' => 'home']).'#project-step-payments')->assertDontSee('Prepare welcome call');
    $this->get($customerJob($finished))->assertOk()->assertSee($finished->title)->assertSee('My work today');
});

test('the complete costing list distinguishes jobs for one customer beyond the Home preview', function () {
    $location = Location::factory()->create();
    $other = Location::factory()->create();
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->withRoleAt(Role::SalesConsultant, $other)->create();
    $pm = User::factory()->withRoleAt(Role::ProductionManager, $location)->withRoleAt(Role::ProductionManager, $other)->create();
    $attributes = ['production_state' => ProjectProductionState::SignedOff, 'production_manager_id' => $pm->id, 'production_manager_name' => $pm->name];
    $first = soldProject($location, $rep, $attributes);
    $second = soldProject($location, $rep, ['account_id' => $first->account_id, ...$attributes]);
    $third = soldProject($location, $rep, ['account_id' => $first->account_id, ...$attributes]);
    $outside = soldProject($other, $rep, $attributes);
    $unassigned = soldProject($location, $rep, ['production_state' => ProjectProductionState::SignedOff]);
    foreach ([$first, $second, $third] as $job) {
        completeHandoff($job, $rep);
    }
    $this->actingAs($pm)->withSession([CurrentLocation::SESSION_KEY => $location->id]);
    $this->get(route('dashboard'))->assertOk()->assertSee($first->customerAndJobNumber())
        ->assertSee('View all jobs awaiting costs')->assertDontSee($third->customerAndJobNumber());

    $list = $this->get(route('production.awaiting-costs'))->assertOk()
        ->assertDontSee($outside->customerAndJobNumber())->assertDontSee($unassigned->customerAndJobNumber());
    foreach ([$first, $second, $third] as $job) {
        $url = route('customers.journey', ['account' => $job->account_id, 'project' => $job, 'panel' => 'costing', 'queue' => 'awaiting-costs']).'#project-step-costing';
        $list->assertSee($job->customerAndJobNumber())->assertSee($url);
    }
    $this->get($url)->assertOk()->assertSee('Job costing · Job #'.$third->id)->assertSee('Jobs awaiting costs')->assertSee(route('production.awaiting-costs'));
    app(RecordJobCosts::class)->submit($third, $pm);
    $this->get(route('production.awaiting-costs'))->assertOk()->assertDontSee($third->customerAndJobNumber());
});

test('Home keeps the right branch and owner on each job through financial close and reopening', function () {
    $this->travelTo('2026-12-11 17:00:00');
    $here = Location::factory()->create();
    $other = Location::factory()->create();
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $here)->create();
    $pm = User::factory()->withRoleAt(Role::ProductionManager, $here)->create();
    $finance = User::factory()->withRoleAt(Role::Finance, $here)->withRoleAt(Role::Finance, $other)->create();
    $job = soldProject($here, $rep, ['title' => 'Studio closeout', 'production_manager_id' => $pm->id, 'production_manager_name' => $pm->name]);
    app(RecordAmbassadorPackage::class)->correct($job, ['ambassadorTier' => 'bronze'], null, $rep);
    completeHandoff($job, $rep);
    $job->forceFill(['production_state' => ProjectProductionState::SignedOff])->save();
    $home = fn (User $viewer, Location $location) => $this->actingAs($viewer)->withSession([CurrentLocation::SESSION_KEY => $location->id])->get(route('dashboard'))->assertOk();

    $home($pm, $here)->assertSee('Enter job costs')->assertSee('#project-step-costing');
    $home($finance, $here)->assertSee('Review final billing')->assertDontSee('Enter job costs');
    $payments = app(RecordPayments::class);
    $final = $payments->recordInvoice($job, 'final', 'F101', '500', '2026-12-11', $finance);
    $payments->recordPayment($job, $final->id, '500', 'card', '2026-12-11', 'test-ref', null, $finance);
    $home($pm, $here)->assertSee('Enter job costs');
    app(RecordJobCosts::class)->submit($job, $pm);
    $home($pm, $here)->assertDontSee('Enter job costs')->assertDontSee('Approve final gross margin');
    $home($finance, $other)->assertDontSee('Studio closeout');
    $home($finance, $here)->assertSee('Approve final gross margin')->assertSee('Studio closeout');
    $reconcile = app(ReconcileJobCosts::class);
    $reconcile->approve($job, $finance);
    $home($finance, $here)->assertDontSee('Close job financially');
    $home($pm, $here)->assertSee('Review Brand Ambassador obligations')->assertSee('#project-step-ambassador');
    foreach ($job->ambassadorObligations as $obligation) {
        app(HandleAmbassadorObligation::class)->handle($job, $obligation->id, 'deferred', ['day' => '2026-12-14'], $pm);
    }
    $home($finance, $here)->assertSee('Close job financially');
    $reconcile->close($job, $finance);
    $home($finance, $here)->assertDontSee('Studio closeout');
    $reconcile->reopen($job, 'Review the corrected supplier receipt.', $finance);
    $home($finance, $here)->assertSee('Approve final gross margin')->assertSee('Studio closeout');
});

test('a deactivated location is not offered in the location switcher', function () {
    Location::factory()->create(['name' => 'Lakeview']);
    Location::factory()->inactive()->create(['name' => 'Closedville']);

    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create();

    $this->actingAs($owner)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertDontSee('Closedville');
});

test('a staff member lands on a named location rather than all locations', function () {
    Location::factory()->create(['name' => 'Lakeview']);

    $owner = User::factory()->withRoleEverywhere(Role::Owner)->create();

    $this->actingAs($owner)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('Working in Lakeview')
        ->assertSessionHas(CurrentLocation::SESSION_KEY, fn ($value) => $value !== CurrentLocation::ALL_LOCATIONS);
});
