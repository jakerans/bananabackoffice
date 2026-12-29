<?php

use App\Actions\Compensation\ImportPayroll;
use App\Actions\Compensation\RunPayroll;
use App\Actions\Projects\ManagePurchases;
use App\Actions\Projects\RecordPayments;
use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\AuditEvent;
use App\Models\Location;
use App\Models\MonthlyClose;
use App\Models\ProjectCompletionStep;
use App\Models\ProjectJobCostingStep;
use App\Models\Purchase;
use App\Models\User;
use App\Support\Reports\CloseMonth;
use App\Support\Reports\CloseReview;
use App\Support\Reports\ManageAccruals;
use App\Support\Reports\ManagementProfit;
use App\Support\Reports\Reconciliation;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    $this->travelTo('2026-12-03 17:00:00');
    Http::preventStrayRequests();
    $this->main = Location::factory()->create(['name' => 'Albuquerque']);
    $this->other = Location::factory()->create(['name' => 'Four Corners']);
    $this->finance = User::factory()->withRoleEverywhere(Role::Finance)->create();
    $this->owner = User::factory()->withRoleEverywhere(Role::Owner)->create();
    $this->gm = User::factory()->withRoleAt(Role::LocationManager, $this->main)->create();
    $this->local = User::factory()->withRoleAt(Role::Finance, $this->main)->create();
    $this->offices = collect([$this->main, $this->other]);
    $this->ledger = app(Reconciliation::class);
    $this->action = app(CloseMonth::class);
    $this->source = $this->ledger->register($this->finance, '2026-11', 'bank', 'Test bank');
    $this->purchase = Purchase::factory()->create(['location_id' => $this->main->id, 'amount_cents' => 1200, 'state' => 'ready', 'spent_on' => '2026-11-08', 'reference' => 'ABC']);
    $this->statement = UploadedFile::fake()->createWithContent('bank.csv', "date,id,description,amount,reference\n2026-11-08,T1,Supplies,-12,ABC");
    $this->loadBank = function () {
        $preview = $this->ledger->preview($this->finance, $this->source->id, '2026-11', $this->statement, '12', '0');
        $this->ledger->save($this->finance, $preview, $this->statement, '12', '0', '');
    };
    $this->trial = fn () => CloseReview::read($this->finance, '2026-11');
    $this->check = function (string $step, array $fields = []) {
        $input = $fields + ['step' => $step, 'note' => 'Office report verified', 'due' => '2026-12-07', 'office' => 0, 'books' => '-12', 'explained' => '0', 'explanation' => '', 'noPayroll' => true];
        $this->action->review($this->finance, '2026-11', MonthlyClose::query()->value('revision') ?? 0, $input, ($this->trial)()['digest']);
    };
    $this->ready = function () {
        ($this->loadBank)();
        app(RunPayroll::class)->finalize('2026-11', $this->finance);
        foreach (array_keys(CloseMonth::STEPS) as $step) {
            ($this->check)($step);
        }
    };
});

test('a completed two-office trial freezes management results, prior comparisons and downloads without writing to the books', function () {
    $this->actingAs($this->owner)->get(route('finance.reports'))->assertSee(route('finance.monthly-close'), false);
    ($this->loadBank)();
    app(RunPayroll::class)->finalize('2026-11', $this->finance);
    $page = Livewire::actingAs($this->finance)->test('pages::finance.monthly-close')
        ->assertSee('Albuquerque')->assertSee('Four Corners')->assertSee('-$12.00')->assertSee('Preliminary');
    expect(MonthlyClose::query()->count())->toBe(0);
    foreach (array_keys(CloseMonth::STEPS) as $step) {
        $page->assertSet('step', $step)->set('note', 'Source confirmed '.$step);
        if ($step === 'profit') {
            $page->set('books', '-12.01')->set('noPayroll', true)->call('saveReview')->assertHasErrors(['close'])
                ->set('explained', '0.01')->set('explanation', 'Rounding on supplier statement');
        }
        $page->call('saveReview')->assertHasNoErrors();
    }
    $page->call('askLock')->assertHasNoErrors()->call('finalizeMonth')->assertHasNoErrors()->assertSee('Locked by Finance');
    $row = MonthlyClose::query()->sole();
    expect($row->locked_by)->toBe($this->finance->id)->and($row->getRawOriginal('reviews'))->not->toContain('Source confirmed')
        ->and($row->snapshot['columns'][0]['after'])->toBe(-1200)->and(AuditEvent::query()->where('action', AuditAction::MonthLocked)->count())->toBe(1)
        ->and(fn () => $row->delete())->toThrow(LogicException::class);
    $this->purchase->forceFill(['amount_cents' => 99999])->save();
    $profit = new ManagementProfit($this->offices, ['2026-12'], true, $this->owner);
    expect($profit->previous['after'])->toBe(-1200);
    $report = Livewire::actingAs($this->gm)->test('pages::finance.profit')->set('range', 'last_month')->assertSee('Final months')
        ->assertDontSee('Four Corners')->assertDontSee('Source confirmed')->call('exportManagement')->assertFileDownloaded();
    expect(base64_decode($report->effects['download']['content']))->toContain('Final management P&L', '-12.00')->not->toContain('999.99', 'Source confirmed');
    Http::assertNothingSent();
});

test('missing bank, changed matches, unfinished payroll and disputed purchases block the close', function () {
    expect(implode(' ', ($this->trial)()['issues']))->toContain('Missing statement', 'Finalize');
    ($this->loadBank)();
    app(RunPayroll::class)->finalize('2026-11', $this->finance);
    expect(($this->trial)()['issues'])->toBeEmpty();
    $this->purchase->forceFill(['state' => 'disputed'])->save();
    expect(implode(' ', ($this->trial)()['issues']))->toContain('changed', 'purchases');
    ($this->check)('cutoff');
    expect(fn () => $this->action->lock($this->finance, '2026-11', 1, ($this->trial)()['digest']))->toThrow(ValidationException::class)
        ->and(fn () => CloseReview::read($this->finance, '2026-12'))->toThrow(ValidationException::class);
});

test('a changed source after confirmation requires fresh checks and the lock cannot be repeated', function () {
    ($this->ready)();
    $review = ($this->trial)();
    $row = MonthlyClose::query()->sole();
    $this->purchase->forceFill(['amount_cents' => 1100])->save();
    expect(fn () => $this->action->lock($this->finance, '2026-11', $row->revision, $review['digest']))->toThrow(ValidationException::class)
        ->and($row->refresh()->locked_at)->toBeNull();
    $this->purchase->forceFill(['amount_cents' => 1200])->save();
    $this->action->lock($this->owner, '2026-11', $row->revision, $review['digest']);
    expect(fn () => $this->action->lock($this->owner, '2026-11', $row->revision, $review['digest']))->toThrow(ValidationException::class);
});

test('only company finance can lock and only the requested location manager can approve the exception', function () {
    ($this->check)('cutoff', ['note' => 'Finance only evidence']);
    ($this->check)('request', ['office' => $this->main->id, 'note' => 'Check timing of delivery']);
    $other = User::factory()->withRoleAt(Role::LocationManager, $this->other)->create();
    foreach ([$this->gm, $this->local, $other] as $actor) {
        $this->actingAs($actor)->get(route('finance.monthly-close'))->assertForbidden();
        expect(fn () => $this->action->lock($actor, '2026-11', 2, 'invalid'))->toThrow(HttpException::class);
    }
    Livewire::actingAs($other)->test('pages::finance.profit')->assertDontSee('Check timing of delivery');
    expect(fn () => $this->action->approveException($other, '2026-11', 1, 2, 'Verified delivery'))->toThrow(HttpException::class)
        ->and(fn () => ($this->check)('exceptions'))->toThrow(ValidationException::class);
    $row = MonthlyClose::query()->sole();
    Livewire::actingAs($this->gm)->test('pages::finance.profit')->assertSee('Check timing of delivery')->assertDontSee('Finance only evidence')
        ->call('consider', $row->id.'-1')->set('evidence', 'Checked delivery receipt')->call('approveException')->assertHasNoErrors()->assertDontSee('Check timing of delivery');
    expect(CloseMonth::pending($row->refresh()))->toBeEmpty();
});

test('a locked month rejects backdated accruals and statement changes but carries late approved overhead once', function () {
    Storage::fake('files');
    ($this->ready)();
    $this->action->lock($this->finance, '2026-11', 9, ($this->trial)()['digest']);
    expect(fn () => app(ManageAccruals::class)->approve($this->finance, ['scope' => 'office', 'target' => (string) $this->main->id, 'kind' => 'overhead', 'month' => '2026-11', 'amount' => '50', 'reference' => 'late', 'evidence' => 'Late invoice']))->toThrow(ValidationException::class)
        ->and(fn () => $this->ledger->register($this->finance, '2026-11', 'bank', 'Late bank'))->toThrow(ValidationException::class);
    $manage = app(ManagePurchases::class);
    $expense = $manage->expense($this->main, $this->owner, ['vendor' => 'Supplies', 'amount' => '20', 'kind' => 'office', 'spent' => '2026-11-14', 'method' => 'card', 'reference' => 'Late-B', 'funding' => 'Office card'], UploadedFile::fake()->image('receipt.jpg'));
    $manage->decide($expense->id, 'review', $this->finance, 'review');
    $report = new ManagementProfit($this->offices, ['2026-11', '2026-12'], true, $this->owner);
    expect($report->status())->toBe('Partially final')->and($report->monthly['2026-11']['after'])->toBe(-1200)
        ->and($report->monthly['2026-12']['after'])->toBe(-2000)->and($report->total()['after'])->toBe(-3200)
        ->and(DB::table('monthly_close_adjustments')->sole()->purchase_id)->toBe($expense->id);
});

test('unsettled ACH needs specific transit evidence with an active owner and an unexpired follow up date', function () {
    $project = soldProject($this->main, User::factory()->withRoleAt(Role::SalesConsultant, $this->main)->create());
    $record = app(RecordPayments::class);
    $invoice = $record->recordInvoice($project, 'final', 'F1', '1000', '2026-11-01', $this->finance);
    $record->recordPayment($project, $invoice->id, '300', 'ach', '2026-11-26', 'Example', null, $this->finance);
    ($this->loadBank)();
    app(RunPayroll::class)->finalize('2026-11', $this->finance);
    expect(implode(' ', ($this->trial)()['issues']))->toContain('Verify ACH');
    $source = $this->ledger->register($this->finance, '2026-11', 'processor', 'Test processor');
    $file = UploadedFile::fake()->createWithContent('transfer.csv', "date,id,description,amount,reference\n2026-11-26,p1,Transfer,300,Example");
    $this->ledger->save($this->finance, $this->ledger->preview($this->finance, $source->id, '2026-11', $file, '0', '300'), $file, '0', '300', '');
    $id = DB::table('reconciliation_entries')->where('status', 'open')->sole()->id;
    $this->ledger->review($this->finance, $source->id, '2026-11', $id, 0, ['status' => 'transit', 'office' => (string) $this->main->id, 'owner' => $this->owner->id, 'due' => '2026-12-04', 'match' => '', 'note' => 'Bank processing confirmed']);
    expect(($this->trial)()['issues'])->toBeEmpty();
    $this->travel(2)->days();
    expect(implode(' ', ($this->trial)()['issues']))->toContain('overdue', 'Verify ACH');
});

test('signed work missing approval blocks a trial and a late payroll run and reversal affect only the current month', function () {
    $person = User::factory()->withRoleAt(Role::SalesConsultant, $this->main)->create(['payroll_id' => 'EX1']);
    $project = soldProject($this->main, $person);
    ProjectCompletionStep::query()->forceCreate(['project_id' => $project->id, 'kind' => 'signoff', 'day' => '2026-11-10', 'person' => 'Test']);
    expect(implode(' ', ($this->trial)()['issues']))->toContain('Finish job costing');
    ProjectJobCostingStep::query()->forceCreate(['project_id' => $project->id, 'kind' => 'approved', 'revenue_cents' => 120000, 'payouts_cents' => 0, 'costs_cents' => 0, 'margin_cents' => 120000]);
    ($this->ready)();
    $this->action->lock($this->owner, '2026-11', 9, ($this->trial)()['digest']);
    $payroll = app(ImportPayroll::class);
    $run = ['provider' => 'quickbooks', 'reference' => 'Late-R', 'starts_on' => '2026-11-15', 'ends_on' => '2026-11-30', 'paid_on' => '2026-12-02', 'total' => '550'];
    $earnings = UploadedFile::fake()->createWithContent('earnings.csv', "payroll_id,earned_month,gross,employer_taxes,employer_benefits,variable_pay,variable_period\nEX1,2026-11,500,40,10,0,");
    $targets = UploadedFile::fake()->createWithContent('targets.csv', "payroll_id,earned_month,basis,target_id,hours_or_percent\nEX1,2026-11,office,{$this->main->id},100");
    $review = $payroll->preview($this->finance, $run, $earnings, $targets);
    $import = $payroll->approve($this->finance, $run, $earnings, $targets, $review['digest']);
    $profit = new ManagementProfit($this->offices, ['2026-12'], true, $this->owner);
    expect($profit->total()['after'])->toBe(-55000)->and($profit->previous['after'])->toBe(-1200);
    $payroll->reverse($this->owner, $import->id, 'Duplicate run corrected');
    expect((new ManagementProfit($this->offices, ['2026-12'], true, $this->owner))->total()['after'])->toBe(0);
});

test('internal expenses without direct bank matches require separate evidence', function () {
    ($this->loadBank)();
    $unlinked = Purchase::factory()->create(['location_id' => $this->other->id, 'method' => 'card', 'state' => 'ready', 'spent_on' => '2026-11-12', 'reference' => 'Grouped']);
    expect(fn () => ($this->check)('cash'))->toThrow(ValidationException::class);
    ($this->check)('cash', ['coverage' => ['bank-purchase-'.$unlinked->id => 'Settled on card, report C8']]);
    expect(CloseMonth::latest(MonthlyClose::query()->sole())['cash']['coverage'])->toContain('Settled on card, report C8');
});

test('November close rehearsal ties two jobs, payroll, bank activity and the corporate accrual to the shared QuickBooks snapshot', function () {
    ($this->loadBank)();
    app(RunPayroll::class)->finalize('2026-11', $this->finance);
    connectQuickBooksFor($this->main, '1001');
    $hash = hash('sha256', '1001');
    foreach ($this->offices as $index => $office) {
        $seller = User::factory()->withRoleAt(Role::SalesConsultant, $office)->create(['payroll_id' => 'X'.$index]);
        $job = soldProject($office, $seller);
        $revenue = $index ? 200000 : 400000;
        ProjectJobCostingStep::query()->forceCreate(['project_id' => $job->id, 'kind' => 'closed', 'created_at' => '2026-11-24 16:00:00', 'revenue_cents' => $revenue, 'payouts_cents' => 80000, 'costs_cents' => 20000, 'margin_cents' => $revenue - 100000]);
        DB::table('quickbooks_locations')->insert(['location_id' => $office->id, 'owner_id' => $this->main->id, 'realm_hash' => $hash, 'department_id' => (string) $office->id, 'department_name' => $office->name]);
    }
    $payroll = app(ImportPayroll::class);
    $run = ['provider' => 'gusto', 'reference' => 'NOV', 'starts_on' => '2026-11-01', 'ends_on' => '2026-11-30', 'paid_on' => '2026-12-02', 'total' => '780'];
    $earnings = UploadedFile::fake()->createWithContent('earnings.csv', "payroll_id,earned_month,gross,employer_taxes,employer_benefits,variable_pay,variable_period\nX0,2026-11,270,20,10,0,\nX1,2026-11,430,40,10,0,");
    $targets = UploadedFile::fake()->createWithContent('targets.csv', "payroll_id,earned_month,basis,target_id,hours_or_percent\nX0,2026-11,office,{$this->main->id},100\nX1,2026-11,office,{$this->other->id},100");
    $review = $payroll->preview($this->finance, $run, $earnings, $targets);
    $payroll->approve($this->finance, $run, $earnings, $targets, $review['digest']);
    app(ManageAccruals::class)->approve($this->finance, ['scope' => 'corporate', 'target' => '', 'kind' => 'overhead', 'month' => '2026-11', 'amount' => '600', 'reference' => 'Shared-N', 'evidence' => 'Service received before cutoff']);
    DB::table('company_profit_and_losses')->insert(['realm_hash' => $hash, 'month' => '2026-11', 'income_cents' => 600000, 'cost_of_goods_cents' => 200000,
        'expenses_cents' => 139200, 'net_operating_income_cents' => 260800, 'net_income_cents' => 260800, 'read_at' => now()]);
    $trial = ($this->trial)();
    expect($trial['issues'])->toBeEmpty()->and($trial['books'])->toBe(260800)
        ->and($trial['columns'][$this->main->id]['after'])->toBe(228800)->and($trial['columns'][$this->other->id]['after'])->toBe(32000);
    foreach (array_keys(CloseMonth::STEPS) as $step) {
        ($this->check)($step, ['noPayroll' => false, 'books' => '']);
    }
    $this->action->lock($this->finance, '2026-11', 9, $trial['digest']);
    $locked = MonthlyClose::query()->sole();
    expect($locked->snapshot['columns'][0]['after'])->toBe(260800)->and(CloseMonth::latest($locked)['profit']['difference'])->toBe(0);
    Http::assertNothingSent();
});
