<?php

use App\Actions\Projects\ManagePurchases;
use App\Actions\Projects\RecordJobCosts;
use App\Actions\Projects\TakeProject;
use App\Actions\QuickBooks\ReadProfitAndLoss;
use App\Actions\QuickBooks\ShareQuickBooks;
use App\Actions\QuickBooks\SyncPurchase;
use App\Enums\Role;
use App\Models\Location;
use App\Models\Purchase;
use App\Models\QuickBooksConnection;
use App\Models\User;
use App\Support\Projects\JobCosting;
use App\Support\QuickBooks\QuickBooksUnavailable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('files');
    Http::preventStrayRequests();
    $this->main = Location::factory()->create(['name' => 'Albuquerque']);
    $this->office = Location::factory()->create(['name' => 'Four Corners']);
    $this->pm = User::factory()->withRoleAt(Role::ProductionManager, $this->office)->create();
    $this->gm = User::factory()->withRoleAt(Role::LocationManager, $this->office)->create();
    $this->other = User::factory()->withRoleAt(Role::LocationManager, $this->main)->create();
    $this->finance = User::factory()->withRoleAt(Role::Finance, $this->office)->create();
    $this->owner = User::factory()->withRoleEverywhere(Role::Owner)->create();
    $sales = User::factory()->withRoleAt(Role::SalesConsultant, $this->office)->create();
    $this->job = soldProject($this->office, $sales);
    completeHandoff($this->job, $sales);
    app(TakeProject::class)->handle($this->job, $this->pm);
    $this->job->refresh();
    $this->manage = app(ManagePurchases::class);
});

test('the assigned PM reserves budget and a real receipt replaces the order exactly once', function () {
    $initial = JobCosting::for($this->job)->remainingCents();
    $page = Livewire::actingAs($this->pm)->test('pages::finance.purchases', ['project' => $this->job])
        ->set('vendor', 'Paint shop')->set('amount', '300')->set('reason', 'Primer')->call('reserve')->assertHasNoErrors()->assertSee('Paint shop');
    $order = Purchase::query()->sole();
    expect($order->state)->toBe('reserved')->and(JobCosting::for($this->job)->remainingCents())->toBe($initial - 30000);
    $page->call('open', 'expense', $order->id)->set('amount', '250')->set('funding', 'Relay Materials')->set('reference', 'TEST-123')->set('receipt', UploadedFile::fake()->image('receipt.jpg'))->call('saveExpense')->assertHasNoErrors();
    expect($order->refresh()->funding_label)->toBe('Relay Materials')->and($order->state)->toBe('review')->and($order->cost->purchase_order)->toBe($order->number())->and($order->cost->receipts()->count())->toBe(1)
        ->and(JobCosting::for($this->job)->remainingCents())->toBe($initial - 25000);
    expect(fn () => $this->manage->decide($order->id, 'cancel', $this->pm, 'reserved'))->toThrow(ValidationException::class);
    $this->manage->decide($order->id, 'review', $this->finance, 'review');
    expect($order->refresh()->state)->toBe('ready');
});

test('reservations compete for the same budget and only an independent local GM can approve the excess', function () {
    $first = $this->manage->reserve($this->job, $this->pm, 'Store', '2800', 'materials', 'Walls');
    $second = $this->manage->reserve($this->job, $this->pm, 'Store', '100', 'materials', 'Trim');
    expect($second->state)->toBe('requested')->and($second->over_cents)->toBe(4813);
    foreach ([$this->pm, $this->other, $this->finance] as $user) {
        expect(fn () => $this->manage->decide($second->id, 'approve', $user, 'requested'))->toThrow(AuthorizationException::class);
    }
    Livewire::actingAs($this->gm)->test('pages::finance.purchases')->call('open', 'approve', $second->id)->assertSee('Over budget after purchase')->call('confirmDecision')->assertHasNoErrors();
    expect(JobCosting::for($this->job)->reservedCents)->toBe(290000);
    $this->manage->decide($first->id, 'cancel', $this->pm, 'reserved');
    expect(JobCosting::for($this->job)->reservedCents)->toBe(10000);
    Livewire::actingAs($this->other)->test('pages::finance.purchases')->assertDontSee('Store')->set('office', $this->office->id)->assertForbidden();
});

test('a charge already incurred stays on the job through a disputed overrun', function () {
    $cost = app(RecordJobCosts::class)->add($this->job, 'materials', '4000', 'Store', today()->subDay()->toDateString(), null, null, null, $this->pm);
    $p = Purchase::query()->sole();
    expect($p->state)->toBe('overrun');
    $this->manage->decide($p->id, 'decline', $this->gm, 'overrun');
    expect($cost->refresh()->isVoided())->toBeFalse()->and(JobCosting::for($this->job)->costsCents())->toBe(400000);
    $this->manage->decide($p->id, 'approve', $this->gm, 'disputed');
    expect($p->refresh()->state)->toBe('review');
});

test('a supplier bill requires documentation and rejects a duplicate or an unauthorized location', function () {
    $data = ['vendor' => 'Power company', 'kind' => 'utilities', 'amount' => '90.51', 'method' => 'bill', 'reference' => 'A34', 'spent' => today()->subDay()->toDateString(), 'due' => today()->addMonth()->toDateString()];
    expect(fn () => $this->manage->expense($this->office, $this->pm, $data, null))->toThrow(AuthorizationException::class);
    $p = $this->manage->expense($this->office, $this->gm, $data, null);
    expect(fn () => $this->manage->expense($this->office, $this->gm, $data, null))->toThrow(ValidationException::class);
    expect(fn () => $this->manage->decide($p->id, 'review', $this->finance, 'review'))->toThrow(ValidationException::class);
    Livewire::actingAs($this->gm)->test('pages::finance.purchases')->set('filter', 'bills')->assertSee('Power company')->assertSee('90.51');
});

test('shared company uses one credential, two tracking locations, filtered reports and one bill posting', function () {
    connectQuickBooksFor($this->main, '1001');
    $bill = null;
    Http::fake(function (Request $request) use (&$bill) {
        $query = $request['query'] ?? '';
        if (str_contains($query, 'Department')) {
            return Http::response(['QueryResponse' => ['Department' => [['Active' => true, 'Name' => 'North', 'Id' => '12'], ['Active' => true, 'Name' => 'South', 'Id' => '23']]]]);
        }
        if (str_contains($query, 'Vendor')) {
            return Http::response(['QueryResponse' => ['Vendor' => [['Id' => '1', 'DisplayName' => 'Supplier']]]]);
        }
        if (str_contains($query, 'Account')) {
            return Http::response(['QueryResponse' => ['Account' => [['Id' => '2', 'AccountType' => 'Expense', 'Name' => 'Paint']]]]);
        }
        if (str_contains($request->url(), 'ProfitAndLoss')) {
            return Http::response(quickBooksProfitAndLoss('100', '80', '10', '10'));
        }
        if ($request->method() === 'POST') {
            $bill = $request->data() + ['Id' => '77', 'TotalAmt' => 12, 'Balance' => 12];

            return Http::response(['Bill' => $bill]);
        }
        if (str_contains($request->url(), '/bill/77')) {
            return Http::response(['Bill' => array_replace($bill, ['Balance' => 0])]);
        }

        return Http::response(['QueryResponse' => []]);
    });
    $hash = hash('sha256', '1001');
    expect(fn () => app(ShareQuickBooks::class)->handle($this->main, $this->office, '12', '12', $this->owner, $hash))->toThrow(ValidationException::class);
    Livewire::actingAs($this->owner)->test('pages::settings.integrations')->call('openSharing', $this->main->id)->set('otherOffice', $this->office->id)->set('firstTag', '12')->set('secondTag', '23')->call('mapBooks')->assertHasNoErrors()->assertSee('Shared books');
    expect(QuickBooksConnection::query()->count())->toBe(1)->and(QuickBooksConnection::forOffice($this->office->id)->tags($this->office->id))->toBe(['DepartmentRef' => ['value' => '23']]);
    app(ReadProfitAndLoss::class)->handle($this->office, today()->format('Y-m'));
    Http::assertSent(fn (Request $request) => ($request['department'] ?? null) === '23');
    $p = Purchase::factory()->create(['location_id' => $this->office->id, 'method' => 'bill', 'state' => 'ready', 'due_on' => today()->addDays(5), 'vendor' => 'Supplier', 'reference' => 'test-invoice']);
    $data = ['vendor' => 'Store', 'amount' => '15', 'kind' => 'office', 'spent' => today()->subDay()->toDateString(), 'method' => 'card', 'reference' => 'Shop-123', 'funding' => 'Relay Office'];
    $this->manage->expense($this->main, $this->other, $data, null);
    expect(fn () => $this->manage->expense($this->office, $this->gm, $data, null))->toThrow(ValidationException::class);
    $sync = app(SyncPurchase::class);
    $sync->handle($p->id, $this->finance, '1', '2', '', $hash);
    expect($p->refresh()->balance_cents)->toBe(1200)->and($bill['DepartmentRef']['value'])->toBe('23');
    $sync->handle($p->id, $this->finance);
    expect($p->refresh()->balance_cents)->toBe(0)->and(Http::recorded(fn (Request $r) => $r->method() === 'POST')->count())->toBe(1);
});

test('a virtual card expense uses its funding account and a lost reply cannot duplicate it', function (string $method, string $type, string $paymentType) {
    connectQuickBooksFor($this->office, '1001');
    $p = Purchase::factory()->create(['location_id' => $this->office->id, 'state' => 'ready', 'method' => $method, 'reference' => 'unique-card-receipt', 'funding_label' => 'Relay materials']);
    $posted = null;
    Http::fake(function (Request $request) use (&$posted, $type) {
        if ($request->method() === 'POST') {
            $posted = $request->data() + ['Id' => '77', 'TotalAmt' => 12];

            return Http::response(['Fault' => ['type' => 'SERVICE']], 500);
        }
        $query = $request['query'] ?? '';
        if (str_contains($query, 'Vendor')) {
            return Http::response(['QueryResponse' => ['Vendor' => [['Id' => '5', 'DisplayName' => 'Store']]]]);
        }
        if (str_contains($query, 'Account')) {
            return Http::response(['QueryResponse' => ['Account' => [['Id' => '4', 'AccountType' => 'Expense', 'Name' => 'Supplies'], ['Id' => '2', 'AccountType' => $type, 'Name' => 'Relay materials']]]]);
        }

        return Http::response(['QueryResponse' => ['Purchase' => $posted ? [$posted] : []]]);
    });
    $sync = app(SyncPurchase::class);
    expect(fn () => $sync->handle($p->id, $this->finance, '5', '4', '2', hash('sha256', '1001')))->toThrow(QuickBooksUnavailable::class);
    expect($p->refresh()->state)->toBe('posting')->and($posted['PaymentType'])->toBe($paymentType);
    $sync->handle($p->id, $this->finance);
    expect($p->refresh()->quickbooks_id)->toBe('77')->and(Http::recorded(fn (Request $r) => $r->method() === 'POST')->count())->toBe(1);
})->with([['card', 'Credit Card', 'CreditCard'], ['bank', 'Bank', 'Cash']]);
