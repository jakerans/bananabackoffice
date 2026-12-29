<?php

use App\Actions\QuickBooks\ImportHistory;
use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\AuditEvent;
use App\Models\Location;
use App\Models\MonthlyClose;
use App\Models\Purchase;
use App\Models\QuickBooksHistory;
use App\Models\User;
use App\Support\Access\LocationContext;
use App\Support\Attention\MyWorkToday;
use App\Support\QuickBooks\HistoryFile;
use App\Support\Reports\CloseReview;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    $this->travelTo('2026-12-28 12:00:00');
    Http::preventStrayRequests();
    $this->main = Location::factory()->create();
    $this->other = Location::factory()->create();
    $this->finance = User::factory()->withRoleEverywhere(Role::Finance)->create();
    $this->local = User::factory()->withRoleAt(Role::Finance, $this->main)->create();
    $this->owner = User::factory()->withRoleEverywhere(Role::Owner)->create();
    $this->action = app(ImportHistory::class);
    $this->company = ['source' => 'west', 'expense_count' => 1, 'invoice_count' => 1, 'expense_cents' => 4250, 'invoice_cents' => 9000,
        'expenses' => [['id' => '15', 'date' => '2026-10-01', 'vendor' => 'Example paint', 'amount_cents' => 4250, 'payment_account' => 'Sample card']],
        'invoices' => [['id' => '15', 'date' => '2026-10-31', 'amount_cents' => 9000, 'number' => '12', 'due' => '2026-11-30', 'open_cents' => 2600]]];
    $this->file = fn (array $companies) => UploadedFile::fake()->createWithContent('history.json', json_encode([
        'format' => 'quickbooks-history-v1', 'from' => '2026-10-01', 'through' => '2026-12-28', 'currency' => 'USD', 'files' => $companies,
    ], JSON_THROW_ON_ERROR));
    $this->sample = ($this->file)([$this->company]);
    $this->code = ['type' => 'corporate', 'account' => 'Software', 'evidence' => 'Checked supplier receipt'];
    $this->tasks = fn (User $actor) => collect((new MyWorkToday($actor, LocationContext::forLocation($this->main)))->tasks())->firstWhere('action', 'Review classifications');
});

test('history is confined to company Finance on reports, daily work and each write', function () {
    $row = QuickBooksHistory::factory()->create();
    $this->actingAs($this->local)->get(route('finance.quickbooks-history'))->assertForbidden();
    $this->get(route('finance.reports'))->assertDontSee(route('finance.quickbooks-history'), false);
    $this->actingAs($this->owner)->get(route('finance.reports'))->assertSee(route('finance.quickbooks-history'), false);
    $this->get(route('finance.quickbooks-history'))->assertOk();
    $this->get(route('dashboard'))->assertOk()->assertSee('Review classifications')->assertSee(route('finance.quickbooks-history'), false);
    Livewire::actingAs($this->finance)->test('pages::finance.quickbooks-history')->call('example')->assertFileDownloaded('history-example.json');
    expect(($this->tasks)($this->local))->toBeNull()
        ->and(($this->tasks)($this->owner)['url'])->toBe(route('finance.quickbooks-history'))
        ->and(fn () => $this->action->preview($this->local, $this->sample))->toThrow(HttpException::class)
        ->and(fn () => $this->action->save($this->local, $this->sample, []))->toThrow(HttpException::class)
        ->and(fn () => $this->action->review($this->local, $row->id, 0, $this->code))->toThrow(HttpException::class);
    expect($row->refresh()->reviews)->toBeNull();
});

test('a preview imports distinct original company and transaction identities once without posting', function () {
    $east = ['source' => 'east'] + $this->company;
    $east['expenses'][0]['vendor'] = null;
    $upload = ($this->file)([$this->company, $east]);
    $page = Livewire::actingAs($this->finance)->test('pages::finance.quickbooks-history')
        ->set('file', $upload)->call('checkFile')->assertHasNoErrors()->assertSet('preview.new', 4)->assertSee('$42.50');
    expect(QuickBooksHistory::count())->toBe(0);
    $page->call('importFile')->assertHasNoErrors()->assertSee('Example paint')->assertSee('Vendor missing')->assertSee('4 pending')
        ->set('company', 'east')->set('kind', 'expense')->assertDontSee('Example paint')->assertDontSee('Invoice 12');
    $item = QuickBooksHistory::where('kind', 'expense')->where('source', 'west')->sole();
    $page->call('editEntry', $item->id)->assertSee('Same amount elsewhere');
    $again = $this->action->preview($this->finance, $upload);
    expect($again['new'])->toBe(0)
        ->and($this->action->save($this->finance, $upload, $again))->toBe(0)
        ->and(QuickBooksHistory::count())->toBe(4)
        ->and($item->getRawOriginal('original'))->not->toContain('Example paint')
        ->and(AuditEvent::where('action', AuditAction::HistoryImported)->count())->toBe(4)
        ->and(Purchase::count())->toBe(0);
    Http::assertNothingSent();
});

test('an altered file, stale preview or changed original never replaces existing evidence', function () {
    $preview = $this->action->preview($this->finance, $this->sample);
    $changed = $this->company;
    $changed['invoices'][0]['open_cents'] = 0;
    $other = ($this->file)([$changed]);
    expect(fn () => $this->action->save($this->finance, $other, $preview))->toThrow(ValidationException::class);
    $this->action->save($this->finance, $this->sample, $preview);
    expect(fn () => $this->action->save($this->finance, $this->sample, $preview))->toThrow(ValidationException::class)
        ->and(fn () => $this->action->preview($this->finance, $other))->toThrow(ValidationException::class)
        ->and(QuickBooksHistory::where('kind', 'invoice')->sole()->original['open_cents'])->toBe(2600);
});

test('history refuses invalid records and incomplete control totals', function (string $path, mixed $value) {
    $source = $this->company;
    data_set($source, $path, $value);
    expect(fn () => HistoryFile::upload(($this->file)([$source])))->toThrow(ValidationException::class);
})->with([['expense_count', 0], ['expense_cents', 1], ['expenses.0.date', '2026-09-30'], ['invoices.0.open_cents', 9001], ['expenses.0.amount_cents', '4250'], ['invoices.0.id', ''], ['expenses.0.unknown', 'no']]);

test('the same transaction cannot occur twice in a company and a closed month rolls back the entire batch', function () {
    $source = $this->company;
    $source['expenses'][] = $source['expenses'][0];
    $source['expense_count'] = 2;
    $source['expense_cents'] = 8500;
    expect(fn () => HistoryFile::upload(($this->file)([$source])))->toThrow(ValidationException::class);
    MonthlyClose::factory()->create(['month' => '2026-10', 'locked_at' => now()]);
    $source = $this->company;
    $source['expenses'][0]['date'] = '2026-11-01';
    $file = ($this->file)([$source]);
    $preview = $this->action->preview($this->finance, $file);
    expect(fn () => $this->action->save($this->finance, $file, $preview))->toThrow(ValidationException::class)
        ->and(QuickBooksHistory::count())->toBe(0)
        ->and(AuditEvent::where('action', AuditAction::HistoryImported)->count())->toBe(0);
});

test('coding an expense updates the daily task and close checks and protects stale reviews and locked periods', function () {
    $item = QuickBooksHistory::factory()->create(['posted_on' => '2026-11-23']);
    $trial = fn () => CloseReview::read($this->finance, '2026-11');
    $before = $trial();
    expect($before['issues'])->toContain('Review 1 unclassified records in QuickBooks history.')
        ->and(($this->tasks)($this->finance)['detail'])->toContain('1');
    $page = Livewire::actingAs($this->finance)->test('pages::finance.quickbooks-history')
        ->call('editEntry', $item->id)->set('type', 'transfer')->set('account', 'Counterpart A7')
        ->call('classify')->assertHasErrors('evidence')->set('evidence', 'Transfer advice 304')->call('classify')->assertHasNoErrors()
        ->assertSee('0 pending')->set('filter', 'reviewed')->assertSee('Transfer between accounts');
    $after = $trial();
    expect(($this->tasks)($this->finance))->toBeNull()
        ->and($after['stats']['QuickBooks records awaiting classification'])->toBe(0)
        ->and($after['columns'])->toBe($before['columns'])
        ->and($after['digest'])->not->toBe($before['digest'])
        ->and($item->refresh()->getRawOriginal('reviews'))->not->toContain('Transfer advice')
        ->and(fn () => $this->action->review($this->owner, $item->id, 0, $this->code))->toThrow(ValidationException::class);
    $page->call('editEntry', $item->id)->assertSee('Transfer advice 304')->set('type', 'reopen')->set('evidence', 'Check again')->call('classify')->assertHasNoErrors();
    expect(($this->tasks)($this->finance))->not->toBeNull()
        ->and($item->refresh()->reviews)->toHaveCount(2)
        ->and(AuditEvent::where('action', AuditAction::HistoryReviewed)->count())->toBe(2);
    MonthlyClose::factory()->create(['month' => '2026-11', 'locked_at' => now()]);
    expect(fn () => $this->action->review($this->finance, $item->id, 2, $this->code))->toThrow(ValidationException::class);
    Http::assertNothingSent();
});

test('an invoice can only be linked to a job at the selected location or an existing record', function () {
    $job = soldProject($this->main, User::factory()->withRoleAt(Role::SalesConsultant, $this->main)->create());
    $this->action->save($this->finance, $this->sample, $this->action->preview($this->finance, $this->sample));
    $item = QuickBooksHistory::where('kind', 'invoice')->sole();
    $code = ['type' => 'project', 'job' => $job->id, 'office' => $this->other->id] + $this->code;
    expect(fn () => $this->action->review($this->finance, $item->id, 0, $this->code))->toThrow(ValidationException::class)
        ->and(fn () => $this->action->review($this->finance, $item->id, 0, $code))->toThrow(ValidationException::class);
    $this->action->review($this->finance, $item->id, 0, ['office' => $this->main->id] + $code);
    expect($item->refresh()->reviews[0]['job'])->toBe($job->id);
});
