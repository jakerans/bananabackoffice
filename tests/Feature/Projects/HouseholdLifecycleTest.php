<?php

use App\Actions\Agreements\SignAgreement;
use App\Actions\Appointments\CloseOutAppointment;
use App\Actions\Compensation\ManagePay;
use App\Actions\Estimates\ChangeEstimateDiscounts;
use App\Actions\Projects\AwardWorkPackage;
use App\Actions\Projects\ChangeColorSpecification;
use App\Actions\Projects\ChangeWorkPackages;
use App\Actions\Projects\CompleteProject;
use App\Actions\Projects\LogDailyWorkUpdate;
use App\Actions\Projects\ManageWarrantyCases;
use App\Actions\Projects\ReconcileJobCosts;
use App\Actions\Projects\RecordBalanceAdjustments;
use App\Actions\Projects\RecordColorApproval;
use App\Actions\Projects\RecordJobCosts;
use App\Actions\Projects\RecordPayments;
use App\Actions\Projects\RecordWarrantyCosts;
use App\Actions\Projects\RecordWelcomeCall;
use App\Actions\Projects\RecordWork;
use App\Actions\Projects\ResolveWorkPackageBlocker;
use App\Actions\Projects\SaveHandoffDraft;
use App\Actions\Projects\SendWorkOrder;
use App\Actions\Projects\SetProjectTimeframe;
use App\Actions\Projects\TakeProject;
use App\Actions\Proposals\MarkLeadLost;
use App\Actions\Proposals\PresentProposalAgain;
use App\Actions\Proposals\RecordProposalResult;
use App\Actions\Queue\RunQueueTick;
use App\Actions\Subcontractors\ChangeSubcontractor;
use App\Actions\Subcontractors\RecordCompliance;
use App\Enums\AppointmentState;
use App\Enums\LeadStatus;
use App\Enums\ProjectProductionState;
use App\Enums\ProposalResult;
use App\Enums\Role;
use App\Mail\SignedAgreementCopy;
use App\Models\Account;
use App\Models\AgreementWording;
use App\Models\CompensationEntry;
use App\Models\ComplianceRequirement;
use App\Models\Discount;
use App\Models\Estimate;
use App\Models\Lead;
use App\Models\Location;
use App\Models\Objection;
use App\Models\Project;
use App\Models\Property;
use App\Models\SalesLossReason;
use App\Models\TaxRate;
use App\Models\User;
use App\Models\WorkPackage;
use App\Support\Projects\JobCosting;
use App\Support\Projects\Payments;
use App\Support\Reports\FinanceReport;
use App\Support\Scorecards\ScorecardNumbers;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

test('two signed jobs for one household reconcile separately across sales, production and financial close', function () {
    $this->travelTo('2026-09-23 14:00:00 UTC');
    Http::preventStrayRequests();
    Mail::fake();
    config(['mail.customers.enabled' => true, 'mail.customers.test_domains' => ['example.test']]);
    AgreementWording::factory()->create();
    $home = Account::factory()->withPrimaryContact()->create();
    $east = Location::factory()->create(['name' => 'Lakeview', 'timezone' => 'America/New_York']);
    $west = Location::factory()->create(['name' => 'Harbor', 'timezone' => 'America/Denver']);
    $finance = User::factory()->withRoleEverywhere(Role::Finance)->create();
    $manager = User::factory()->withRoleEverywhere(Role::LocationManager)->create();
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $east)->create();
    $otherRep = User::factory()->withRoleAt(Role::SalesConsultant, $west)->create();
    app(ManagePay::class)->setPlan($rep, 'sales_straight', '2026-10-01', 'First pay plan.', $finance);

    $inquiry = fn (Location $location): Lead => Lead::factory()->at($location)
        ->from($home, $home->primaryContact(), Property::factory()->of($home)->create())->qualified()->create(['inquiry_email' => 'pat@example.test']);
    $first = $inquiry($east);
    $second = $inquiry($west);
    $setter = User::factory()->withRoleEverywhere(Role::CallCenterAgent)->create();
    $otherEstimate = householdReturnVisit($second, $inquiry($east), $otherRep, $rep, $setter);
    $visit = bookAppointment($first, $rep, $setter)->appointment;
    $otherVisit = bookAppointment($second->refresh(), $otherRep, $setter)->appointment;
    expect($visit->starts_at->format('H:i'))->toBe('19:00');
    expect($otherVisit->starts_at->format('H:i'))->toBe('21:00');

    $this->travelTo('2026-10-08 19:15:00 UTC');
    $estimate = estimateFor($first->refresh(), $rep, ['Porch' => '2000', 'Exterior' => '10000']);
    $discount = Discount::factory()->create(['price_book_id' => $estimate->price_book_id, 'name' => 'Autumn', 'kind' => 'percentage', 'value' => '10']);
    $tax = TaxRate::factory()->create(['price_book_id' => $estimate->price_book_id, 'percent' => '5.5']);
    app(ChangeEstimateDiscounts::class)->handle($estimate, [$discount->id], $tax->id, $rep);
    $signature = [array_map(fn (int $point): array => [$point / 10, 0.5], range(0, 9))];
    $sale = app(SignAgreement::class)->handle($first->refresh(), $estimate->refresh(), $estimate->options->last(), 'Pat Customer', true, $signature, $rep);
    $job = $sale->proposal->project;
    expect($visit->refresh()->state)->toBe(AppointmentState::Run);
    expect($job->salesperson_id)->toBe($rep->id);
    expect($job->sold_cents)->toBe(900000);
    expect($sale->details)->toMatchArray(['tax_cents' => 49500, 'total_cents' => 949500, 'deposit_cents' => 450000]);
    $snapshot = $sale->fresh()->details;
    $discount->forceFill(['value' => '15'])->save();
    $tax->forceFill(['percent' => '7'])->save();

    $this->travelTo('2026-10-08 21:15:00 UTC');
    // A booking from rehash is a new issue. Explicitly present the pending bid at this visit.
    runAppointment($second->refresh(), $otherRep);
    app(PresentProposalAgain::class)->handle($second->refresh(), $otherEstimate->proposal, $otherVisit->id, $otherRep);
    $otherSale = app(SignAgreement::class)->handle($second->refresh(), $otherEstimate, $otherEstimate->options->sole(), 'Pat Customer', true, $signature, $otherRep, appointmentId: $otherVisit->id);
    expect($otherSale->appointment_id)->toBe($otherVisit->id);
    expect($otherSale->proposal->appointments)->toHaveCount(2);
    expect(Project::query()->count())->toBe(2);
    Mail::assertSent(SignedAgreementCopy::class, 2);
    foreach ([[$sale, $rep], [$otherSale, $otherRep]] as [$agreement, $seller]) {
        Mail::assertSent(SignedAgreementCopy::class, fn (SignedAgreementCopy $mail): bool => $mail->hasTo('pat@example.test')
            && $mail->agreement->is($agreement) && $mail->salesperson->is($seller));
    }
    $otherJob = $otherSale->proposal->project;
    expect($job->account_id)->toBe($home->id);
    expect($otherJob->account_id)->toBe($home->id);
    expect($otherJob->property_id)->not->toBe($job->property_id);
    expect($otherJob->sold_cents)->toBe(200000);

    $money = app(RecordPayments::class);
    app(SaveHandoffDraft::class)->handle($job, ['includedScope' => 'Exterior, two coats.'], $rep);
    expect($job->refresh()->handoff_draft['includedScope'])->toBe('Exterior, two coats.');
    expect(fn () => completeHandoff($otherJob, $rep))->toThrow(AuthorizationException::class);
    completeHandoff($job, $rep, ['includedScope' => $job->handoff_draft['includedScope']]);
    expect($job->refresh()->handoff_draft)->toBeNull();
    $money->changeDeposit($otherJob, '0', 'Repeat customer.', $manager);
    completeHandoff($otherJob, $otherRep);
    expect($job->refresh()->awaiting_deposit)->toBeTrue();
    expect($otherJob->refresh()->awaiting_deposit)->toBeFalse();
    $deposit = $money->recordInvoice($job, 'deposit', 'D-1', '4500', '2026-10-08', $finance);
    $money->recordPayment($job, $deposit->id, '4500', 'card', '2026-10-08', 'card-1', null, $finance);
    expect($job->refresh()->awaiting_deposit)->toBeFalse();
    expect(FinanceReport::payOwed()->get($rep->id)['open'])->toBe(33750);

    $october = CarbonImmutable::parse('2026-10-05');
    $sold = fn (Location $location): int => collect(ScorecardNumbers::for($location, $october))->firstWhere('kpi', ScorecardNumbers::SOLD)['actual'];
    expect($sold($east))->toBe(900000);
    expect($sold($west))->toBe(200000);

    $this->travelTo('2026-10-14 15:00:00 UTC');
    $production = User::factory()->withRoleAt(Role::ProductionManager, $east)->create();
    $otherProduction = User::factory()->withRoleAt(Role::ProductionManager, $west)->create();
    expect(fn () => app(TakeProject::class)->handle($otherJob, $production))->toThrow(AuthorizationException::class);
    $work = scheduleHouseholdWork($job, $production, 'Exterior', '3900');
    $otherWork = scheduleHouseholdWork($otherJob, $otherProduction, 'Porch', '800');

    $this->travelTo('2026-11-16 16:00:00 UTC');
    foreach ([[$job, $work, $production], [$otherJob, $otherWork, $otherProduction]] as [$project, $package, $owner]) {
        app(RecordWork::class)->start($project, $package->id, '2026-11-16', $owner);
    }
    $update = app(LogDailyWorkUpdate::class)->handle($job, $work->id, 'Primed trim.', 'Move hose reel.', null, $production);
    expect(fn () => app(ResolveWorkPackageBlocker::class)->handle($job, $work->id, $update->id, $otherProduction))->toThrow(AuthorizationException::class);
    app(ResolveWorkPackageBlocker::class)->handle($job, $work->id, $update->id, $production);

    $this->travelTo('2026-11-20 22:00:00 UTC');
    finishHouseholdWork($job, $work, $production);
    expect($otherJob->refresh()->production_state)->toBe(ProjectProductionState::InProgress);
    finishHouseholdWork($otherJob, $otherWork, $otherProduction);

    $costs = app(RecordJobCosts::class);
    $costs->add($job, 'materials', '400', 'Sample Paint', '2026-11-20', 'PO-1', null, null, $production);
    $costs->submit($job, $production);
    expect(fn () => app(ReconcileJobCosts::class)->approve($job, $finance))->toThrow(ValidationException::class, 'Resolve open purchases and budget exceptions before final approval.');
    approveMaterialOverrun($job);
    $costs->submit($otherJob, $otherProduction);
    expect(JobCosting::for($job)->missingReceipts())->toHaveCount(1);

    $review = app(ReconcileJobCosts::class);
    $adjustments = app(RecordBalanceAdjustments::class);
    $final = $money->recordInvoice($job, 'final', 'F-1', '4995', '2026-11-20', $finance);
    $credit = $adjustments->requestCredit($job, '100', 'Goodwill credit.', $production);
    $adjustments->approve($job, $credit->id, 'CM-1', $finance);
    $review->approve($job, $finance);
    $review->approve($otherJob, $finance);
    $otherFinal = $money->recordInvoice($otherJob, 'final', 'F-1', '2000', '2026-11-20', $finance);
    $mistake = $money->recordPayment($job, $final->id, '200', 'card', '2026-11-20', 'card-2', null, $finance);
    $money->reversePayment($job, $mistake->id, 'Card declined.', $finance);
    $money->recordPayment($job, $final->id, '2000', 'ach', '2026-11-20', 'ach-1', null, $finance);
    $money->recordPayment($otherJob, $otherFinal->id, '1850', 'ach', '2026-11-20', 'ach-2', null, $finance);
    expect(fn () => $review->close($job, $finance))->toThrow(ValidationException::class, 'It cannot close yet: payment in full.');

    $this->travelTo('2026-11-30 18:00:00 UTC');
    $report = FinanceReport::for(collect([$east, $west]), CarbonImmutable::parse('2026-10-01'), CarbonImmutable::parse('2026-12-31'));
    expect($report->aging()->get($east->id))->toMatchArray(['late' => 289500, 'jobs' => 1]);
    expect($report->aging()->get($west->id))->toMatchArray(['late' => 15000, 'jobs' => 1]);
    $clerk = User::factory()->withRoleAt(Role::Finance, $east)->create();
    $this->actingAs($clerk)->get(route('finance.receivables'))->assertSee('$2,895')->assertDontSee('$150');
    expect(fn () => $money->recordPayment($otherJob, $otherFinal->id, '150', 'card', '2026-11-30', 'card-3', null, $clerk))->toThrow(AuthorizationException::class);
    $money->recordPayment($job, $final->id, '2895', 'card', '2026-11-30', 'card-4', null, $clerk);
    $review->close($job, $finance);

    $this->travelTo('2026-12-21 18:00:00 UTC');
    expect($report->aging()->get($west->id))->toMatchArray(['collections' => 15000, 'jobs' => 1]);
    $loss = $adjustments->proposeWriteOff($otherJob, '150', 'Collections exhausted.', $finance);
    $adjustments->approve($otherJob, $loss->id, 'JE-1', $manager);
    $review->close($otherJob, $finance);
    $warranty = app(ManageWarrantyCases::class);
    $case = $warranty->open($job, 'Peeling trim.', 'Pat Customer', $rep);
    $warranty->approveBudget($case, '100', 'Supplies.', $manager);
    app(RecordWarrantyCosts::class)->add($case, 'materials', '90', 'Sample Paint', '2026-12-21', null, null, $production);

    expect(JobCosting::for($job->refresh())->state())->toBe(JobCosting::CLOSED);
    expect(JobCosting::for($otherJob->refresh())->state())->toBe(JobCosting::CLOSED);
    expect(Payments::for($job)->balanceCents())->toBe(0);
    expect(Payments::for($otherJob)->balanceCents())->toBe(0);
    expect($report->aging()->sum('total'))->toBe(0);
    expect($report->cashByMonth())->toBe([
        '2026-10' => ['cents' => 450000, 'payments' => 1],
        '2026-11' => ['cents' => 674500, 'payments' => 3],
        '2026-12' => ['cents' => 0, 'payments' => 0],
    ]);

    // Revenue excludes $495 tax and the $100 credit. The $90 repair reduces lifetime profit only.
    expect($report->jobCosts()->get($east->id))->toMatchArray(['jobs' => 1, 'revenue' => 890000, 'cost' => 430000, 'profit' => 460000]);
    expect(JobCosting::for($job->refresh())->lifetimeMarginCents())->toBe(451000);
    expect($report->jobCosts()->get($west->id))->toMatchArray(['jobs' => 1, 'revenue' => 200000, 'cost' => 80000, 'profit' => 120000]);
    expect(JobCosting::for($otherJob->refresh())->badDebtCents())->toBe(15000);

    // The 15% commission on $4,600 includes the October advance.
    expect(CompensationEntry::query()->where('user_id', $rep->id)->whereNotNull('period')->orderBy('id')->pluck('amount_cents', 'period')->all())
        ->toBe(['2026-10' => 33750, '2026-11' => 35250]);
    expect(FinanceReport::payOwed()->get($rep->id)['open'])->toBe(69000);
    expect($sale->refresh()->details)->toBe($snapshot);
});

function householdReturnVisit(Lead $west, Lead $lost, User $seller, User $otherSeller, User $setter): Estimate
{
    $missed = bookAppointment($west, $seller, $setter)->appointment;
    test()->travelTo('2026-09-24 22:00:00 UTC');
    app(CloseOutAppointment::class)->handle($west->refresh(), $missed, AppointmentState::NoShow->value, 'Nobody home.', $seller);
    $cancelled = bookAppointment($west->refresh(), $seller, $seller)->appointment;
    cancelAppointment($west->refresh(), $seller);
    expect($missed->refresh()->state)->toBe(AppointmentState::NoShow);
    expect($cancelled->refresh()->fellThrough())->toBeTrue();

    bookAppointment($west->refresh(), $seller, $seller, '2026-09-28');
    bookAppointment($lost, $otherSeller, $setter, '2026-09-28');
    test()->travelTo('2026-09-28 23:00:00 UTC');
    runAppointment($west->refresh(), $seller);
    runAppointment($lost->refresh(), $otherSeller);
    $estimate = estimateFor($west->refresh(), $seller, ['Porch' => '2000']);
    $proposal = presentEstimate($estimate, $seller);
    $declined = addProposal($lost->refresh(), $otherSeller);
    $thinking = Objection::query()->where('name', 'Wants to think it over')->sole();
    foreach ([[$west, $proposal, $seller], [$lost, $declined, $otherSeller]] as [$lead, $bid, $rep]) {
        app(RecordProposalResult::class)->handle($lead->refresh(), $bid, 'pending', ['objectionId' => $thinking->id], $rep);
    }

    test()->travelTo('2026-10-07 14:00:00 UTC');
    expect(app(RunQueueTick::class)->handle())->toMatchArray(['released' => 2, 'failed' => 0]);
    app(MarkLeadLost::class)->fromRehash($lost->refresh(), [
        'lossReasonId' => SalesLossReason::query()->where('name', 'Price')->sole()->id,
        'objectionId' => $thinking->id,
        'note' => 'Declined a third project.',
    ], $setter);
    expect($lost->refresh()->status)->toBe(LeadStatus::Lost);
    expect($declined->refresh()->result)->toBe(ProposalResult::Lost);
    expect($west->refresh()->isInRehash())->toBeTrue();
    expect($proposal->refresh()->result)->toBe(ProposalResult::Pending);

    return $estimate->refresh();
}

function scheduleHouseholdWork(Project $job, User $owner, string $scope, string $payout): WorkPackage
{
    app(TakeProject::class)->handle($job, $owner);
    expect($job->refresh()->production_manager_id)->toBe($owner->id);
    app(RecordWelcomeCall::class)->handle($job, '2026-10-14', null, $owner);
    app(SetProjectTimeframe::class)->handle($job, '2026-11-09', '2026-11-20', null, null, $owner);
    $packages = app(ChangeWorkPackages::class);
    $details = ['name' => $scope, 'scope' => $scope, 'workingDays' => '5', 'minimumCrew' => '3'];
    $package = $packages->addPackage($job, $details, $owner);
    $packages->setPayout($job, $package->id, $payout, null, $owner);
    $window = $packages->proposeWindow($job, $package->id, '2026-11-09', '2026-11-13', $owner);
    $roster = app(ChangeSubcontractor::class);
    $crew = $roster->add(['businessName' => $scope.' Crew', 'contactName' => 'Crew Lead', 'phone' => '505-555-0142', 'locationIds' => [(string) $job->location_id]], $owner);
    $roster->moveTo($crew, 'active', null, $owner);
    foreach (ComplianceRequirement::query()->whereNotNull('base_key')->get() as $requirement) {
        app(RecordCompliance::class)->handle($crew, $requirement->id, '2026-10-01', $requirement->expires ? '2027-09-30' : null, false, null, $owner);
    }
    app(ChangeColorSpecification::class)->addLine($job, [
        'area' => $scope, 'surface' => 'Trim', 'manufacturer' => 'Sample Paint', 'colorName' => 'Gray',
        'colorCode' => 'SG10', 'sheen' => 'satin', 'product' => 'Exterior', 'note' => '',
    ], $owner);
    app(RecordColorApproval::class)->handle($job, 'Pat Customer', 'phone', '2026-10-14', $owner);
    $awards = app(AwardWorkPackage::class);
    $original = $awards->award($job, $package->id, $crew->id, $window->id, 'Crew Lead', 'phone', '2026-10-14', $owner);
    $packages->confirmWindow($job, $window->id, 'Pat Customer', 'phone', '2026-10-14', $owner);
    $orders = app(SendWorkOrder::class);
    $firstCopy = $orders->handle($job, $package->id, 'email', '2026-10-14', $owner);
    $packages->changePackage($job, $package->id, [...$details, 'scope' => $scope.' including trim.', 'revisionReason' => 'Clarify coverage.'], $owner);
    $packages->reschedule($job, $package->id, '2026-11-16', '2026-11-20', 'Rain.', 'Pat Customer', 'phone', '2026-10-14', $owner);
    $awards->acceptAgain($job, $package->id, 'Crew Lead', 'phone', '2026-10-14', $owner);
    $latestCopy = $orders->handle($job, $package->id, 'email', '2026-10-14', $owner);
    expect($original->fresh()->isCurrent())->toBeFalse();
    expect($latestCopy->crew_copy_number)->toBeGreaterThan($firstCopy->crew_copy_number);

    return $package->refresh();
}

function finishHouseholdWork(Project $job, WorkPackage $work, User $owner): void
{
    app(RecordWork::class)->finish($job, $work->id, '2026-11-20', $owner);
    $finish = app(CompleteProject::class);
    $finish->inspect($job, '2026-11-20', $owner->name, null, $owner);
    $finish->walkthrough($job, '2026-11-20', $owner->name, null, null, $owner);
    $item = $finish->addPunchItem($job, 'Touch up trim.', 'subcontractor', $owner);
    $signOff = fn () => $finish->signOff($job, 'Pat Customer', 'phone', '2026-11-20', true, null, $owner);

    expect($signOff)->toThrow(ValidationException::class, 'Verify the 1 open repair before the customer signs off.');
    $finish->finishPunchItem($job, $item->id, '2026-11-20', $owner);
    $signOff();
    expect($job->refresh()->production_state)->toBe(ProjectProductionState::SignedOff);
}
