<?php

use App\Actions\Projects\ManagePurchases;
use App\Actions\QuickBooks\ReadProfitAndLoss;
use App\Actions\QuickBooks\SyncPurchase;
use App\Enums\Role;
use App\Models\Location;
use App\Models\Project;
use App\Models\ProjectJobCostingStep;
use App\Models\Purchase;
use App\Models\User;
use App\Support\Reports\ManagementProfit;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-11-19 15:00:00');
    $this->abq = Location::factory()->create(['name' => 'Albuquerque']);
    $this->four = Location::factory()->create(['name' => 'Four Corners']);
    $this->gm = User::factory()->withRoleAt(Role::LocationManager, $this->abq)->create();
    $this->local = User::factory()->withRoleAt(Role::Finance, $this->abq)->create();
    $this->finance = User::factory()->withRoleEverywhere(Role::Finance)->create();
    $this->owner = User::factory()->withRoleEverywhere(Role::Owner)->create();
    $this->sales = User::factory()->withRoleEverywhere(Role::SalesConsultant)->create();
    Http::preventStrayRequests();
});

function managementClose(Project $job, int $revenue, int $cost, string $day = '2026-11-10'): void
{
    ProjectJobCostingStep::query()->forceCreate([
        'project_id' => $job->id, 'created_at' => $day.' 16:00:00', 'kind' => 'closed',
        'revenue_cents' => $revenue, 'payouts_cents' => 100, 'costs_cents' => $cost, 'margin_cents' => $revenue - 100 - $cost,
    ]);
}

test('closed revenue allocates every cent monthly before filtering and a reclose counts just its change', function () {
    $job = soldProject($this->abq, $this->sales);
    managementClose($job, 20000, 1000, '2026-10-10');
    managementClose($job, 40000, 1500);
    managementClose(soldProject($this->four, $this->sales), 10000, 300);
    Purchase::factory()->create(['location_id' => $this->abq->id, 'amount_cents' => 500, 'project_id' => $job->id, 'state' => 'posted']);
    Purchase::factory()->create(['location_id' => $this->abq->id, 'amount_cents' => 800, 'state' => 'ready']);
    Purchase::factory()->create(['location_id' => $this->abq->id, 'amount_cents' => 2300, 'state' => 'posted', 'corporate' => true, 'vendor' => 'Shared expense']);
    Purchase::factory()->create(['location_id' => $this->abq->id, 'amount_cents' => 900, 'state' => 'posted', 'corporate' => true, 'spent_on' => '2026-10-01']);
    Purchase::factory()->create(['location_id' => $this->abq->id, 'amount_cents' => 999, 'state' => 'review']);
    Purchase::factory()->create(['location_id' => $this->abq->id, 'amount_cents' => 888, 'state' => 'void']);
    $report = new ManagementProfit(collect([$this->abq, $this->four]), ['2026-11'], true, $this->owner);
    expect($report->columns[$this->abq->id])->toMatchArray(['revenue' => 20000, 'costs' => 500, 'payouts' => 0, 'before' => 18700, 'allocated' => 1533, 'after' => 17167, 'review' => 999, 'unposted' => 800])
        ->and($report->columns[$this->four->id]['allocated'])->toBe(767)
        ->and($report->columns[0])->toMatchArray(['before' => 28300, 'after' => 26000, 'allocated' => 2300])
        ->and($report->previous)->toMatchArray(['revenue' => 20000, 'allocated' => 900, 'after' => 18000]);
    Livewire::actingAs($this->finance)->test('pages::finance.reports')->assertSee('Shared expense')->assertSee('$171.67')->assertSee('$260')
        ->set('locationId', (string) $this->abq->id)->assertSee('$171.67')->assertDontSee('Shared expense')->assertDontSee('$260');
    $page = Livewire::actingAs($this->gm)->test('pages::finance.profit')->set('locationId', (string) $this->four->id)
        ->assertSee('$171.67')->assertDontSee('Four Corners')->assertDontSee('Shared expense')->assertDontSee('QuickBooks accrual')
        ->call('exportManagement')->assertFileDownloaded();
    expect(base64_decode($page->effects['download']['content']))->toContain('171.67')->not->toContain('Four Corners', '260.00', 'Company');
    $this->actingAs($this->sales)->get(route('profitability'))->assertForbidden();
    $this->actingAs($this->gm)->get(route('profitability'))->assertOk();
});

test('only open commitments appear in the forecast and never reduce closed revenue', function () {
    $job = soldProject($this->abq, $this->sales);
    Purchase::factory()->create(['location_id' => $this->abq->id, 'project_id' => $job->id, 'state' => 'reserved', 'cap_cents' => 2300]);
    $report = new ManagementProfit(collect([$this->abq]), ['2026-11'], false, $this->gm);
    expect($report->forecast)->toMatchArray(['jobs' => 1, 'reserved' => 2300, 'margin' => $job->sold_cents - 2300])
        ->and($report->total()['after'])->toBe(0);
});

test('a month without positive revenue leaves overhead with the company even across a longer range', function () {
    managementClose(soldProject($this->abq, $this->sales), 5000, 200);
    Purchase::factory()->create(['location_id' => $this->abq->id, 'corporate' => true, 'state' => 'ready', 'spent_on' => '2026-10-31', 'amount_cents' => 900]);
    $report = new ManagementProfit(collect([$this->abq, $this->four]), ['2026-10', '2026-11'], true, $this->owner);
    expect($report->columns[0])->toMatchArray(['allocated' => 0, 'unallocated' => 900, 'after' => 3800])
        ->and($report->columns[$this->abq->id]['after'])->toBe(4700);
});

test('corporate overhead requires company access and separate review and keeps receipts private', function () {
    Storage::fake('files');
    Livewire::actingAs($this->owner)->test('pages::finance.purchases')->call('open', 'corporate')
        ->set('vendor', 'Shared vendor')->set('reference', 'Example')->set('amount', '40')
        ->set('receipt', UploadedFile::fake()->image('receipt.jpg'))->call('saveExpense')->assertHasNoErrors();
    $expense = Purchase::query()->sole();
    expect($expense->corporate)->toBeTrue();
    $manage = app(ManagePurchases::class);
    foreach ([$this->local, $this->gm] as $actor) {
        Livewire::actingAs($actor)->test('pages::finance.purchases')->assertDontSee('Shared vendor')->call('open', 'corporate')->assertForbidden();
        expect(fn () => $manage->decide($expense->id, 'review', $actor, 'review'))->toThrow(AuthorizationException::class);
        $this->actingAs($actor)->get(route('attachments.open', $expense->receipts->sole()))->assertForbidden();
    }
    expect(fn () => $manage->decide($expense->id, 'review', $this->owner, 'review'))->toThrow(ValidationException::class);
    $manage->decide($expense->id, 'review', $this->finance, 'review');
    expect($expense->refresh()->state)->toBe('ready');
});

test('one unfiltered read of shared books retains the difference and stays outside local views', function () {
    connectQuickBooksFor($this->abq, '1001');
    $hash = hash('sha256', '1001');
    foreach ([$this->abq, $this->four] as $location) {
        DB::table('quickbooks_locations')->insert(['location_id' => $location->id, 'owner_id' => $this->abq->id, 'realm_hash' => $hash, 'department_id' => (string) $location->id, 'department_name' => $location->name]);
    }
    Http::fake(function (Request $request) {
        if (str_contains($request->url(), 'ProfitAndLoss')) {
            return Http::response(quickBooksProfitAndLoss('100', '10', '10', isset($request['department']) ? '80' : '135'));
        }
        $query = $request['query'] ?? '';
        if (str_contains($query, 'Vendor')) {
            return Http::response(['QueryResponse' => ['Vendor' => [['Id' => '1', 'DisplayName' => 'Supplier']]]]);
        }
        if (str_contains($query, 'Account')) {
            return Http::response(['QueryResponse' => ['Account' => [['Id' => '2', 'Name' => 'Rent', 'AccountType' => 'Expense']]]]);
        }
        if ($request->method() === 'POST') {
            return Http::response(['Bill' => $request->data() + ['Id' => '77', 'TotalAmt' => 12, 'Balance' => 12]]);
        }

        return Http::response(['QueryResponse' => []]);
    });
    $read = app(ReadProfitAndLoss::class);
    $read->handle($this->abq, '2026-11');
    Livewire::actingAs($this->finance)->test('pages::finance.reports')->assertSee('Partial or missing data')->assertDontSee('-$25');
    $read->handle($this->four, '2026-11');
    Http::assertSentCount(3);
    Livewire::actingAs($this->finance)->test('pages::finance.reports')->assertSee('Shared company')->assertSee('$135')->assertSee('-$25')
        ->set('range', 'last_12_months')->assertSee('Company comparison unavailable');
    Livewire::actingAs($this->local)->test('pages::finance.reports')->assertDontSee('Shared company')->assertDontSee('$135');
    $bill = Purchase::factory()->create(['location_id' => $this->abq->id, 'method' => 'bill', 'corporate' => true, 'state' => 'ready', 'due_on' => today()->addDays(5)]);
    app(SyncPurchase::class)->handle($bill->id, $this->finance, '1', '2', '', $hash);
    Http::assertSent(fn (Request $request) => $request->method() === 'POST' && ! isset($request['DepartmentRef']));
});
