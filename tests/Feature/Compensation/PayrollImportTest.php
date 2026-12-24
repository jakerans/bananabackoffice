<?php

use App\Actions\Compensation\ImportPayroll;
use App\Actions\Compensation\ManagePay;
use App\Actions\Compensation\RunPayroll;
use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\AuditEvent;
use App\Models\Location;
use App\Models\PayrollImport;
use App\Models\ProjectCost;
use App\Models\ProjectJobCostingStep;
use App\Models\User;
use App\Support\Compensation\PayrollFiles;
use App\Support\Projects\JobCosting;
use App\Support\Reports\ManagementProfit;
use App\Support\Reports\Reconciliation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-12-10 17:00:00');
    Http::preventStrayRequests();
    $this->abq = Location::factory()->create(['name' => 'Albuquerque']);
    $this->four = Location::factory()->create(['name' => 'Four Corners']);
    $this->finance = User::factory()->withRoleEverywhere(Role::Finance)->create();
    $this->local = User::factory()->withRoleAt(Role::Finance, $this->abq)->create();
    $this->gm = User::factory()->withRoleAt(Role::LocationManager, $this->abq)->create();
    $this->person = User::factory()->withRoleAt(Role::SalesConsultant, $this->abq)->create(['payroll_id' => '001', 'name' => 'Private Payroll']);
    $this->run = ['provider' => 'gusto', 'reference' => 'Run-A', 'starts_on' => '2026-11-16', 'ends_on' => '2026-11-30', 'paid_on' => '2026-12-02', 'total' => '1100'];
    $this->import = app(ImportPayroll::class);
    $this->earnings = payrollSheet('earnings', '001,2026-11,1000,90,10,0,');
    $this->office = payrollSheet('allocation', "001,2026-11,office,{$this->abq->id},60\n001,2026-11,office,{$this->four->id},40");
});

function payrollSheet(string $type, string $data): UploadedFile
{
    return UploadedFile::fake()->createWithContent($type.'.csv', implode(',', PayrollFiles::HEADERS[$type])."\r\n".$data);
}

test('Finance reviews and reverses employee expenses by earned month without issuing payroll', function (string $provider) {
    $page = Livewire::actingAs($this->finance)->test('pages::finance.payroll-imports')
        ->call('template', 'earnings')->assertFileDownloaded('payroll-earnings.csv')
        ->set('provider', $provider)->set('reference', 'Example-1')->set('start', '2026-11-16')->set('end', '2026-11-30')
        ->set('paid', '2026-12-02')->set('total', '1100')->set('earnings', $this->earnings)->set('allocation', $this->office)
        ->call('inspect')->assertHasNoErrors()->assertSee('$660.00')->assertSee('$440.00');
    expect(PayrollImport::query()->count())->toBe(0);
    $page->call('approve')->assertHasNoErrors()->assertSee('Approved');
    $saved = PayrollImport::query()->sole();
    expect($saved->provider)->toBe($provider)->and($saved->getRawOriginal('breakdown'))->not->toContain('Private Payroll');
    $profit = new ManagementProfit(collect([$this->abq, $this->four]), ['2026-11'], true, $this->finance);
    expect($profit->columns[$this->abq->id]['before'])->toBe(-66000)->and($profit->columns[0]['after'])->toBe(-110000);
    $page->call('askReverse', $saved->id)->set('reason', 'Correct source')->call('reverse')->assertHasNoErrors()->assertSee('Reversed');
    expect(PayrollImport::allocations()->count())->toBe(0)->and(PayrollImport::query()->count())->toBe(1)
        ->and(AuditEvent::query()->whereIn('action', [AuditAction::PayrollImported, AuditAction::PayrollImportVoided])->count())->toBe(2);
    Http::assertNothingSent();
})->with(['gusto', 'quickbooks']);

test('only company payroll managers may see imports, employee IDs or approve a run', function () {
    $this->actingAs($this->finance)->get(route('finance.payroll'))->assertSee(route('finance.payroll.imports'), false);
    foreach ([$this->local, $this->gm, $this->person] as $actor) {
        $this->actingAs($actor)->get(route('finance.payroll.imports'))->assertForbidden();
        expect(fn () => $this->import->approve($actor, $this->run, $this->earnings, $this->office, 'invalid'))->toThrow(AuthorizationException::class);
    }
    Livewire::actingAs($this->gm)->test('pages::finance.profit')->assertDontSee('Private Payroll');
});

test('gross plus employer costs follows actual job hours with exact cents and costing locks survive payroll', function () {
    $a = soldProject($this->abq, $this->person);
    $b = soldProject($this->four, User::factory()->withRoleAt(Role::SalesConsultant, $this->four)->create());
    $split = payrollSheet('allocation', "001,2026-11,job,{$a->id},20\n001,2026-11,job,{$b->id},40");
    $review = $this->import->preview($this->finance, $this->run, $this->earnings, $split);
    $import = $this->import->approve($this->finance, $this->run, $this->earnings, $split, $review['digest']);
    expect(JobCosting::for($a)->costsCents())->toBe(36666)->and(JobCosting::for($b)->costsCents())->toBe(73334);
    $report = new ManagementProfit(collect([$this->abq, $this->four]), ['2026-11'], true, $this->finance);
    expect($report->forecast['costs'])->toBe(110000)->and($report->total()['after'])->toBe(0);
    ProjectJobCostingStep::query()->forceCreate(['project_id' => $a->id, 'kind' => 'closed', 'revenue_cents' => 100000, 'payouts_cents' => 0, 'costs_cents' => 36666, 'margin_cents' => 63334]);
    $closed = new ManagementProfit(collect([$this->abq, $this->four]), ['2026-12'], true, $this->finance);
    expect($closed->total()['after'])->toBe(63334)->and($closed->forecast['costs'])->toBe(73334)
        ->and(fn () => $this->import->reverse($this->finance, $import->id, 'Wrong run'))->toThrow(ValidationException::class);
});

test('manual labor is offset once and conflicting estimates need Finance review', function () {
    $job = soldProject($this->abq, $this->person);
    $split = payrollSheet('allocation', "001,2026-11,job,{$job->id},32");
    $cost = ProjectCost::query()->forceCreate(['project_id' => $job->id, 'kind' => 'labour', 'vendor' => 'Crew', 'spent_on' => '2026-11-18', 'amount_cents' => 100000, 'after_submission' => false, 'by_finance' => false]);
    $preview = $this->import->preview($this->finance, $this->run, $this->earnings, $split);
    expect($preview['manual'])->toBe(100000);
    $run = $this->import->approve($this->finance, $this->run, $this->earnings, $split, $preview['digest']);
    expect(JobCosting::for($job)->costsCents())->toBe(110000)
        ->and(PayrollImport::covers($job->id, '2026-11-21'))->toBeTrue();
    $this->import->reverse($this->finance, $run->id, 'Allocations incorrect');
    $this->run['total'] = '1000.01';
    $wrong = payrollSheet('earnings', '001,2026-11,900.01,90,10,0,');
    expect(fn () => $this->import->preview($this->finance, $this->run, $wrong, $split))->toThrow(ValidationException::class);
});

test('project commissions remain in the ledger and unlinked bonuses count once with office pay', function () {
    $job = soldProject($this->abq, $this->person);
    $this->travelTo('2026-11-17 12:00:00');
    app(ManagePay::class)->adjust($this->person, 'add', '200', $job->id, 'Job bonus', $this->finance);
    app(ManagePay::class)->adjust($this->person, 'add', '50', null, 'Office bonus', $this->finance);
    $this->travelTo('2026-12-10 17:00:00');
    $period = app(RunPayroll::class)->finalize('2026-11', $this->finance);
    $earnings = payrollSheet('earnings', '001,2026-11,1000,90,10,250,2026-11');
    $review = $this->import->preview($this->finance, $this->run, $earnings, $this->office);
    expect($review['linked'])->toBe(20000);
    $this->import->approve($this->finance, $this->run, $earnings, $this->office, $review['digest']);
    $report = new ManagementProfit(collect([$this->abq, $this->four]), ['2026-11'], true, $this->finance);
    expect($report->total())->toMatchArray(['pay' => 20000, 'payroll' => 90000, 'after' => -110000])
        ->and($period->refresh()->paid_at)->toBeNull();
});

test('the same work cannot be imported under a new provider or a new employee mapping after preview', function () {
    $preview = $this->import->preview($this->finance, $this->run, $this->earnings, $this->office);
    $this->person->forceFill(['payroll_id' => 'NEW'])->save();
    expect(fn () => $this->import->approve($this->finance, $this->run, $this->earnings, $this->office, $preview['digest']))->toThrow(ValidationException::class);
    $this->person->forceFill(['payroll_id' => '001'])->save();
    $this->import->approve($this->finance, $this->run, $this->earnings, $this->office, $preview['digest']);
    expect(fn () => $this->import->approve($this->finance, $this->run, $this->earnings, $this->office, $preview['digest']))->toThrow(ValidationException::class);
    $this->run['provider'] = 'quickbooks';
    expect(fn () => $this->import->preview($this->finance, $this->run, $this->earnings, $this->office))->toThrow(ValidationException::class)
        ->and(PayrollImport::query()->count())->toBe(1);
});

test('control totals, invalid splits, unmatched variable pay and wrong months fail before approval', function () {
    foreach (['001,2026-11,office,1,95', '001,2026-11,job,1,0', '001,2026-11,corporate,1,100', '002,2026-11,corporate,,100', '001,2026-10,corporate,,100'] as $line) {
        expect(fn () => $this->import->preview($this->finance, $this->run, $this->earnings, payrollSheet('allocation', $line)))->toThrow(ValidationException::class);
    }
    $wrong = payrollSheet('earnings', '001,2026-11,1000,90,10,15,2026-11');
    expect(fn () => $this->import->preview($this->finance, $this->run, $wrong, $this->office))->toThrow(ValidationException::class);
    $this->run['total'] = '1099.99';
    expect(fn () => $this->import->preview($this->finance, $this->run, $this->earnings, $this->office))->toThrow(ValidationException::class)
        ->and(PayrollImport::query()->count())->toBe(0);
});

test('earned months stay separate and only corporate pay follows company revenue', function () {
    $this->run['ends_on'] = '2026-12-01';
    $earnings = payrollSheet('earnings', "001,2026-11,500,45,5,0,\n001,2026-12,500,45,5,0,");
    $allocation = payrollSheet('allocation', "001,2026-11,office,{$this->abq->id},100\n001,2026-12,corporate,,100");
    $preview = $this->import->preview($this->finance, $this->run, $earnings, $allocation);
    $this->import->approve($this->finance, $this->run, $earnings, $allocation, $preview['digest']);
    $offices = collect([$this->abq, $this->four]);
    $report = new ManagementProfit($offices, ['2026-11', '2026-12'], true, $this->finance);
    expect($report->monthly['2026-11'])->toMatchArray(['payroll' => 55000, 'after' => -55000])
        ->and($report->monthly['2026-12'])->toMatchArray(['payroll' => 0, 'unallocated' => 55000, 'after' => -55000]);
    foreach ($offices as $index => $office) {
        $job = soldProject($office, User::factory()->withRoleAt(Role::SalesConsultant, $office)->create());
        $amount = $index ? 300000 : 100000;
        ProjectJobCostingStep::query()->forceCreate(['project_id' => $job->id, 'kind' => 'closed', 'revenue_cents' => $amount, 'payouts_cents' => 0, 'costs_cents' => 0, 'margin_cents' => $amount]);
    }
    $report = new ManagementProfit($offices, ['2026-11', '2026-12'], true, $this->finance);
    expect($report->columns[$this->abq->id]['allocated'])->toBe(13750)
        ->and($report->columns[$this->four->id]['allocated'])->toBe(41250)
        ->and($report->total()['after'])->toBe(290000);
});

test('statement comparisons surface the difference for each matching source without adjusting payroll', function () {
    $preview = $this->import->preview($this->finance, $this->run, $this->earnings, $this->office);
    $run = $this->import->approve($this->finance, $this->run, $this->earnings, $this->office, $preview['digest']);
    $this->travelTo('2027-01-10 17:00:00');
    $ledger = app(Reconciliation::class);
    foreach (['payroll' => 1100, 'books' => 1095] as $kind => $total) {
        $source = $ledger->register($this->finance, '2026-12', $kind, $kind);
        $file = UploadedFile::fake()->createWithContent('statement.csv', "date,id,description,amount,reference\n2026-12-02,ref,Cost,-{$total},Run-A\n2026-12-02,other,Other,-5,Run-B");
        $balance = (string) ($total + 5);
        $review = $ledger->preview($this->finance, $source->id, '2026-12', $file, $balance, '0');
        $ledger->save($this->finance, $review, $file, $balance, '0', '');
    }
    Livewire::actingAs($this->finance)->test('pages::finance.payroll-imports')->call('showRun', $run->id)
        ->assertSee('Difference $0.00')->assertSee('Difference -$5.00');
    expect($run->refresh()->total_cents)->toBe(110000);
});
