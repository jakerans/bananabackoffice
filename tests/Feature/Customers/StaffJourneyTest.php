<?php

use App\Actions\Estimates\EmailEstimate;
use App\Actions\Estimates\SaveEstimateLineItem;
use App\Actions\Projects\RecordPayments;
use App\Enums\Role;
use App\Models\Account;
use App\Models\Agreement;
use App\Models\AgreementWording;
use App\Models\Appointment;
use App\Models\Contact;
use App\Models\Lead;
use App\Models\LeadChannel;
use App\Models\Location;
use App\Models\Project;
use App\Models\Property;
use App\Models\User;
use App\Support\Projects\JobJourneyStep;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Livewire\Drawer\Utils;
use Livewire\Livewire;

test('a returning customer can choose extra work and each team can pick up the same job from Home', function () {
    $this->travelTo('2026-10-07 14:00:00');
    Storage::fake('files');
    config([
        'mail.customers.enabled' => true,
        'mail.customers.to_anyone' => false,
        'mail.customers.test_domains' => ['example.org'],
        'mail.mailers.customers.transport' => 'array',
    ]);
    $branch = Location::factory()->create(['name' => 'Lakeview', 'deposit_percent' => 50]);
    $staff = fn (Role $role, string $name) => User::factory()->withRoleAt($role, $branch)->create(['name' => $name]);
    $setter = $staff(Role::CallCenterAgent, 'Casey Lee');
    $rep = $staff(Role::SalesConsultant, 'Sam Rivera');
    $finance = $staff(Role::Finance, 'Taylor Park');
    $pm = $staff(Role::ProductionManager, 'Riley Bell');
    $contact = Contact::factory()->named('Cameron', 'Lane')->create([
        'email' => 'cameron@example.org', 'email_normalized' => 'cameron@example.org',
        'phone' => '(505) 555-0121', 'phone_normalized' => '+15055550121',
    ]);
    $account = Account::factory()->withPrimaryContact($contact)->create();
    $property = Property::factory()->of($account)->create([
        'address' => '14 Oak Street, Lakeview, GA 30301', 'address_line1' => '14 Oak Street', 'address_postal_code' => '30301',
    ]);
    $original = Lead::factory()->at($branch)->from($account)->create();
    $this->actingAs($setter)->get(route('dashboard'))->assertOk()->assertSeeHtml(route('customers', ['intake' => 1]));
    Livewire::withQueryParams(['customer' => $account->id])->test('pages::leads.create')
        ->set('projectSizeId', projectSizeId())->set('serviceIds', oneService('Exterior Painting'))
        ->set('channelId', LeadChannel::query()->where('name', 'Phone Call')->sole()->id)
        ->call('save')->assertHasNoErrors();
    $lead = Lead::query()->whereKeyNot($original->id)->sole();
    Livewire::test('pages::leads.show', ['lead' => $lead])
        ->call('startWorking')->call('openQualify')->call('qualify')->assertHasNoErrors();
    appointmentCard($setter, $lead->refresh())->call('openBook')->set('appointmentDate', '2026-10-08')
        ->set('appointmentTime', '15:00')->call('book')->assertHasNoErrors()->assertSee($rep->name);
    $visit = Appointment::sole();
    $this->travelTo($visit->starts_at->copy()->addMinutes(15));
    $this->actingAs($rep)->get(route('dashboard'))->assertOk()->assertSee($account->display_name);
    $estimate = estimateFor($lead->refresh(), $rep, ['Exterior siding' => '1550']);
    $option = $estimate->options->sole();
    $extra = app(SaveEstimateLineItem::class)->handle($estimate, $option, null, [
        'name' => 'Garage doors', 'pricing' => 'price', 'price' => '290', 'scope_status' => 'optional',
    ], $rep);
    AgreementWording::factory()->create();
    $this->get(route('leads.estimate.present', [$lead, $estimate, 'appointment' => $visit->id]))->assertOk();
    runAppointment($lead, $rep);
    $estimate->refresh()->load('options');
    $invitation = app(EmailEstimate::class)->handle($estimate, $option->id,
        EmailEstimate::version($estimate, $estimate->options->sole()), 'Review your estimate', 'Thank you', $rep);

    Auth::logout();
    $customer = $this->get($invitation->customerUrl())->assertOk()->assertSee('Accept Estimate')->assertDontSee($finance->name);
    $snapshot = Utils::extractAttributeDataFromHtml($customer->getContent(), 'wire:snapshot');
    $add = sendLivewireAction($snapshot, 'chooseExtra', [$extra->scopeKey(), true])->assertOk();
    $review = sendLivewireAction(json_decode($add->json('components.0.snapshot'), true), 'reviewAgreement')->assertOk();
    $signing = sendLivewireAction(json_decode($review->json('components.0.snapshot'), true), 'continueToSignature')->assertOk();
    sendLivewireAction(json_decode($signing->json('components.0.snapshot'), true), 'signTyped', [], [
        'signerName' => 'Cameron Lane', 'agreed' => true,
    ])->assertOk();
    $this->flushHeaders();
    $job = Project::sole();
    expect(Agreement::sole()->total_cents)->toBe(184000)
        ->and($job->sold_cents)->toBe(184000)
        ->and($job->property_id)->toBe($property->id)
        ->and($job->lead_id)->toBe($lead->id)
        ->and($job->awaiting_deposit)->toBeTrue();
    $this->actingAs($rep)->get(route('dashboard'))->assertOk()->assertSee('Complete sales handoff');
    completeHandoff($job, $rep);
    $this->actingAs($pm)->get(route('dashboard'))->assertOk()->assertSee('Review signed scope');
    $this->get(JobJourneyStep::reviewHandoffUrl($job->refresh()))->assertOk()->assertDontSee('Take this job');
    $paymentUrl = route('customers.journey', ['account' => $job->account_id, 'project' => $job, 'panel' => 'payments', 'queue' => 'home']).'#project-step-payments';
    $this->actingAs($finance)->get(route('dashboard'))->assertOk()->assertSee($paymentUrl)->assertSee('Finance to prepare the $920 deposit invoice.');
    $this->get($paymentUrl)->assertOk()->assertSee('My work today')
        ->assertSeeInOrder(['Handoff complete', 'Deposit pending', 'Job stages', 'id="project-step-payments"', 'Record the deposit invoice'], false)
        ->assertDontSee('Where this job is')->assertDontSee('Ready to schedule?')->assertDontSee('Customer timeline');
    $billing = app(RecordPayments::class);
    $invoice = $billing->recordInvoice($job, 'deposit', 'D100', '920', '2026-10-08', $finance);
    $billing->recordPayment($job, $invoice->id, '920', 'card', '2026-10-08', 'test-receipt', null, $finance);
    expect($job->refresh()->awaiting_deposit)->toBeFalse();
    $this->get(route('dashboard'))->assertOk()->assertDontSee($paymentUrl);
    $this->actingAs($pm)->get(route('dashboard'))->assertOk()->assertSee(JobJourneyStep::reviewHandoffUrl($job, ['queue' => 'home']));
    $this->get(JobJourneyStep::reviewHandoffUrl($job))->assertOk()->assertSee('Garage doors')->assertSee('Take this job');
    $welcome = route('customers.journey', ['account' => $account, 'project' => $job, 'stage' => 'production', 'queue' => 'home']).'#project-step-welcome';
    Livewire::test('pages::projects.handoff-review', ['project' => $job, 'accountId' => $account->id, 'queueContext' => ['queue' => 'home']])
        ->call('take')->assertRedirect($welcome);
    $this->get($welcome)->assertOk()->assertSee('Prepare welcome call')->assertSee($pm->name);
    expect($job->refresh()->production_manager_id)->toBe($pm->id)
        ->and($original->fresh()->status)->toBe($original->status);
    $this->actingAs($rep)->get(route('customers.show', $account))->assertSee(route('leads.agreement', [$lead, Agreement::sole()]));
    $this->get(route('customers.workspace', ['account' => $account, 'section' => 'communications']))
        ->assertSee('Estimate sent')->assertSee('Opened')->assertSee('Copy sent');
});
