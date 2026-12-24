<?php

use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\Accrual;
use App\Models\AuditEvent;
use App\Models\Location;
use App\Models\PayrollImport;
use App\Models\ProjectJobCostingStep;
use App\Models\Purchase;
use App\Models\User;
use App\Support\Projects\JobCosting;
use App\Support\Reports\ManageAccruals;
use App\Support\Reports\ManagementProfit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    $this->travelTo('2026-12-10 17:00:00');
    Http::preventStrayRequests();
    $this->abq = Location::factory()->create(['name' => 'Albuquerque']);
    $this->four = Location::factory()->create(['name' => 'Four Corners']);
    $this->offices = collect([$this->abq, $this->four]);
    $this->finance = User::factory()->withRoleEverywhere(Role::Finance)->create();
    $this->owner = User::factory()->withRoleEverywhere(Role::Owner)->create();
    $this->sales = User::factory()->withRoleEverywhere(Role::SalesConsultant)->create();
    $this->ledger = app(ManageAccruals::class);
    $this->input = ['month' => '2026-11', 'scope' => 'office', 'target' => (string) $this->abq->id, 'kind' => 'overhead',
        'amount' => '300', 'reference' => 'A-1', 'evidence' => 'November work completed, invoice due'];
});

test('Finance previews, approves and offsets an estimate in the actual bill month, retaining both entries', function () {
    $this->actingAs($this->finance)->get(route('finance.reports'))->assertSee(route('finance.accruals'), false);
    $page = Livewire::actingAs($this->finance)->test('pages::finance.accruals')->assertSet('month', '2026-11');
    foreach ($this->input as $field => $value) {
        $page->set($field, $value);
    }
    $page->call('inspect')->assertHasNoErrors()->assertSee('Albuquerque')->assertSee('$300.00');
    expect(Accrual::query()->count())->toBe(0);
    $page->call('approve')->assertHasNoErrors()->assertSee('A-1');
    $entry = Accrual::query()->sole();
    expect($entry->getRawOriginal('evidence'))->not->toContain('November work');
    $report = new ManagementProfit($this->offices, ['2026-11'], true, $this->finance);
    expect($report->openAccruals)->toBe(1)->and($report->total())->toMatchArray(['gross' => 0, 'office_accrual' => 30000, 'after' => -30000]);
    Purchase::factory()->create(['state' => 'ready', 'spent_on' => '2026-12-08', 'location_id' => $this->abq->id, 'amount_cents' => 31500, 'reference' => 'A-1']);
    $page->call('$refresh')->assertSee('Matching reference in 2026-12')
        ->call('askReverse', $entry->id)->set('offset', '2026-12')->set('reason', 'Bill A-1 arrived')->call('reverse')
        ->assertHasNoErrors()->assertSee('Reversed')->assertSee('Bill A-1 arrived')->assertSee('-$300.00');
    $profit = new ManagementProfit($this->offices, ['2026-12'], true, $this->finance);
    expect($profit->previous['after'])->toBe(-30000)->and($profit->total())->toMatchArray(['office_accrual' => -30000, 'local' => 31500, 'after' => -1500])
        ->and($profit->openAccruals)->toBe(0)
        ->and((new ManagementProfit($this->offices, ['2026-11', '2026-12'], true, $this->owner))->total()['after'])->toBe(-31500)
        ->and($entry->refresh()->getRawOriginal('reversal_evidence'))->not->toContain('Bill A-1')
        ->and(AuditEvent::query()->whereIn('action', [AuditAction::AccrualApproved, AuditAction::AccrualReversed])->count())->toBe(2);
    Http::assertNothingSent();
});

test('a project accrual changes gross profit without mutating costing and reverses against the job close', function () {
    $project = soldProject($this->four, $this->sales);
    $input = array_replace($this->input, ['scope' => 'job', 'target' => (string) $project->id, 'kind' => 'materials']);
    $entry = $this->ledger->approve($this->finance, $input);
    expect(JobCosting::for($project)->costsCents())->toBe(0)->and($entry->location_id)->toBe($this->four->id);
    ProjectJobCostingStep::query()->forceCreate(['project_id' => $project->id, 'kind' => 'closed', 'revenue_cents' => 100000, 'payouts_cents' => 0, 'costs_cents' => 31000, 'margin_cents' => 69000]);
    $this->ledger->reverse($this->owner, $entry->id, '2026-12', 'Job costing complete');
    $report = new ManagementProfit($this->offices, ['2026-11', '2026-12'], true, $this->finance);
    expect($report->monthly['2026-11']['gross'])->toBe(-30000)->and($report->monthly['2026-12']['gross'])->toBe(99000)
        ->and($report->total()['after'])->toBe(69000)->and($report->columns[$this->abq->id]['after'])->toBe(0);
    $input['reference'] = 'B-2';
    expect(fn () => $this->ledger->preview($this->finance, $input))->toThrow(ValidationException::class);
    $input['month'] = '2026-12';
    expect($this->ledger->preview($this->finance, $input)['material'])->toBeTrue();
    $input['kind'] = 'payout';
    expect(fn () => $this->ledger->preview($this->finance, $input))->toThrow(ValidationException::class);
});

test('corporate credits preserve the full odd cent and share before filtering even when the original month had no revenue', function () {
    $input = array_replace($this->input, ['scope' => 'corporate', 'target' => '', 'amount' => '100.01']);
    $entry = $this->ledger->approve($this->finance, $input);
    $this->ledger->reverse($this->owner, $entry->id, '2026-12', 'Supplier credit');
    foreach ($this->offices as $office) {
        $job = soldProject($office, $this->sales);
        ProjectJobCostingStep::query()->forceCreate(['project_id' => $job->id, 'kind' => 'closed', 'revenue_cents' => 100000, 'payouts_cents' => 0, 'costs_cents' => 0, 'margin_cents' => 100000]);
    }
    $company = new ManagementProfit($this->offices, ['2026-12'], true, $this->owner);
    expect($company->previous['unallocated'])->toBe(10001)->and($company->previous['after'])->toBe(-10001)
        ->and($company->corporateAccrualCents)->toBe(-10001)->and($company->total()['allocated'])->toBe(-10001)
        ->and($company->columns[$this->abq->id]['allocated'])->toBe(-5001)
        ->and($company->columns[$this->four->id]['allocated'])->toBe(-5000);
    $partial = new ManagementProfit(collect([$this->abq]), ['2026-12'], false, $this->finance);
    expect($partial->total()['allocated'])->toBe(-5001)->and($partial->corporateAccrualCents)->toBe(0);
});

test('stale approvals, duplicate sources, invalid periods and second reversals cannot change profit', function () {
    $digest = ManageAccruals::digest($this->ledger->preview($this->owner, $this->input));
    expect(fn () => $this->ledger->approve($this->owner, array_replace($this->input, ['amount' => '500']), $digest))->toThrow(ValidationException::class);
    foreach ([['month' => '2026-13'], ['month' => '2027-01'], ['kind' => 'materials'], ['target' => '99999'], ['evidence' => ''], ['reference' => ' '], ['amount' => '-40']] as $change) {
        expect(fn () => $this->ledger->approve($this->owner, array_replace($this->input, $change)))->toThrow(ValidationException::class);
    }
    $entry = $this->ledger->approve($this->finance, $this->input);
    expect(fn () => $this->ledger->approve($this->owner, array_replace($this->input, ['reference' => ' a-1 '])))->toThrow(ValidationException::class);
    foreach ([['2026-10', 'Too early'], ['2027-01', 'Future entry'], ['2026-12', ' ']] as [$month,$reason]) {
        expect(fn () => $this->ledger->reverse($this->finance, $entry->id, $month, $reason))->toThrow(ValidationException::class);
    }
    $this->ledger->reverse($this->finance, $entry->id, '2026-11', 'Estimate withdrawn');
    expect(fn () => $this->ledger->reverse($this->owner, $entry->id, '2026-12', 'Second try'))->toThrow(ValidationException::class)
        ->and(fn () => $entry->refresh()->forceFill(['amount_cents' => 1])->save())->toThrow(LogicException::class)
        ->and(fn () => $entry->delete())->toThrow(LogicException::class)
        ->and((new ManagementProfit($this->offices, ['2026-11'], true, $this->owner))->total()['after'])->toBe(0);
});

test('approved unpaid overhead appearing after preview prevents a second expense', function () {
    $preview = $this->ledger->preview($this->finance, $this->input);
    Purchase::factory()->create(['reference' => 'A-1', 'method' => 'bill', 'state' => 'ready', 'location_id' => $this->abq->id, 'spent_on' => '2026-11-09']);
    expect(fn () => $this->ledger->approve($this->finance, $this->input, ManageAccruals::digest($preview)))->toThrow(ValidationException::class)
        ->and(Accrual::query()->count())->toBe(0);
});

test('only company Finance and Owner manage evidence, while the management report and export include scoped totals', function () {
    $entry = $this->ledger->approve($this->owner, $this->input);
    $gm = User::factory()->withRoleAt(Role::LocationManager, $this->abq)->create();
    $local = User::factory()->withRoleAt(Role::Finance, $this->abq)->create();
    foreach ([$gm, $local, $this->sales] as $actor) {
        $this->actingAs($actor)->get(route('finance.accruals'))->assertForbidden();
        expect(fn () => $this->ledger->approve($actor, $this->input))->toThrow(HttpException::class)
            ->and(fn () => $this->ledger->reverse($actor, $entry->id, '2026-12', 'Not allowed'))->toThrow(HttpException::class);
    }
    $page = Livewire::actingAs($gm)->test('pages::finance.profit')->assertDontSee('November work completed')->assertDontSee('A-1')
        ->assertSee('Open accruals')->call('exportManagement')->assertFileDownloaded();
    expect(base64_decode($page->effects['download']['content']))->toContain('Location accruals less reversals', '-300.00')->not->toContain('November work', 'Four Corners');
});

test('a payroll estimate clears in the earned month when approved payroll arrives later', function () {
    $input = array_replace($this->input, ['kind' => 'payroll', 'reference' => 'RUN-NOV', 'amount' => '400']);
    $entry = $this->ledger->approve($this->finance, $input);
    $run = PayrollImport::factory()->create(['reference' => 'RUN-NOV', 'starts_on' => '2026-11-20', 'ends_on' => '2026-11-30', 'paid_on' => '2026-12-03', 'total_cents' => 39000]);
    DB::table('payroll_allocations')->insert(['payroll_import_id' => $run->id, 'earned_month' => '2026-11', 'location_id' => $this->abq->id, 'amount_cents' => 39000]);
    Livewire::actingAs($this->finance)->test('pages::finance.accruals')->assertSee('Matching reference in 2026-11');
    $this->ledger->reverse($this->finance, $entry->id, '2026-11', 'RUN-NOV imported');
    $report = new ManagementProfit($this->offices, ['2026-12'], true, $this->finance);
    expect($report->previous)->toMatchArray(['payroll' => 39000, 'office_accrual' => 0, 'after' => -39000])
        ->and($report->total()['after'])->toBe(0)->and($report->openAccruals)->toBe(0);
    $other = PayrollImport::factory()->create(['reference' => 'RUN-OTHER']);
    DB::table('payroll_allocations')->insert(['payroll_import_id' => $other->id, 'earned_month' => '2026-11', 'location_id' => $this->abq->id, 'amount_cents' => 10000]);
    expect(fn () => $this->ledger->approve($this->finance, array_replace($input, ['reference' => 'RUN-OTHER'])))->toThrow(ValidationException::class);
});

test('a single later purchase can be offset on approval only after Finance confirms both months', function () {
    $bill = Purchase::factory()->create(['reference' => 'A-1', 'method' => 'bill', 'state' => 'ready', 'location_id' => $this->abq->id, 'spent_on' => '2026-12-03', 'amount_cents' => 30500]);
    $page = Livewire::actingAs($this->finance)->test('pages::finance.accruals');
    foreach ($this->input as $field => $value) {
        $page->set($field, $value);
    }
    $page->call('inspect')->assertHasNoErrors()->assertSee('Approve both entries')->assertSee('$305.00');
    $bill->forceFill(['amount_cents' => 31000])->save();
    $page->call('approve')->assertHasErrors(['accrual']);
    expect(Accrual::query()->count())->toBe(0);
    $page->call('inspect')->assertSee('$310.00')->call('approve')->assertHasNoErrors()->assertSee('Matched purchase #'.$bill->id);
    $company = new ManagementProfit($this->offices, ['2026-11', '2026-12'], true, $this->finance);
    expect($company->openAccruals)->toBe(0)->and($company->monthly['2026-11']['after'])->toBe(-30000)
        ->and($company->monthly['2026-12']['after'])->toBe(-1000)->and($company->total()['after'])->toBe(-31000);
});
