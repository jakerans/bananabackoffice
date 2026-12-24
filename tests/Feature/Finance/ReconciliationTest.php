<?php

use App\Actions\Projects\RecordPayments;
use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\AuditEvent;
use App\Models\Location;
use App\Models\Purchase;
use App\Models\ReconciliationSource;
use App\Models\User;
use App\Support\Reports\Reconciliation;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    $this->travelTo('2026-12-08 15:00:00');
    Http::preventStrayRequests();
    $this->main = Location::factory()->create(['name' => 'Albuquerque']);
    $this->other = Location::factory()->create(['name' => 'Four Corners']);
    $this->finance = User::factory()->withRoleEverywhere(Role::Finance)->create();
    $this->owner = User::factory()->withRoleEverywhere(Role::Owner)->create();
    $this->local = User::factory()->withRoleAt(Role::Finance, $this->main)->create();
    $this->ledger = app(Reconciliation::class);
});

function pilotStatement(string $rows): UploadedFile
{
    return UploadedFile::fake()->createWithContent('statement.csv', "\xEF\xBB\xBFdate,id,description,amount,reference\r\n".$rows);
}

test('the shared statement workspace and import actions require company finance access', function () {
    $this->actingAs($this->local)->get(route('finance.reconciliation'))->assertForbidden();
    $this->actingAs($this->local)->get(route('finance.reports'))->assertDontSee(route('finance.reconciliation'), false);
    $this->actingAs($this->owner)->get(route('finance.reconciliation'))->assertOk()->assertSee('Add source');
    Livewire::actingAs($this->local)->test('pages::finance.reconciliation')->assertForbidden();
    expect(fn () => $this->ledger->register($this->local, '2026-11', 'bank', 'Operating'))->toThrow(HttpException::class);
    expect(ReconciliationSource::query()->count())->toBe(0);
});

test('a historical pilot compares two offices and corporate without posting or duplicating a purchase', function () {
    $first = Purchase::factory()->create(['location_id' => $this->main->id, 'amount_cents' => 1250, 'state' => 'posted', 'spent_on' => '2026-11-08', 'reference' => 'A1']);
    Purchase::factory()->create(['location_id' => $this->other->id, 'amount_cents' => 1700, 'state' => 'ready', 'spent_on' => '2026-11-09', 'reference' => 'A2']);
    Purchase::factory()->create(['location_id' => $this->main->id, 'corporate' => true, 'amount_cents' => 1500, 'state' => 'ready', 'spent_on' => '2026-11-09', 'reference' => 'A3']);
    $page = Livewire::actingAs($this->finance)->test('pages::finance.reconciliation')
        ->call('template')->assertFileDownloaded('statement-template.csv')
        ->set('name', 'Relay operating')->call('register')->assertHasNoErrors()->assertSee('Missing statement')
        ->set('file', pilotStatement("2026-11-08,t1,\"Shop, one\",-12.50,A1\n2026-11-09,t2,Supply,-17,A2\n2026-11-09,t3,Overhead,-15,A3\n2026-11-09,t4,Unknown,-9,"))
        ->set('opening', '100')->set('closing', '46.50')->call('inspect')->assertHasNoErrors();
    expect(DB::table('reconciliation_entries')->count())->toBe(0);
    $page->call('importStatement')->assertHasNoErrors()->assertSee('Unknown')->assertSee('Albuquerque -$12.50')->assertSee('Four Corners -$17')->assertSee('Corporate -$15');
    expect(DB::table('reconciliation_entries')->where('status', 'matched')->count())->toBe(3)
        ->and(Purchase::query()->count())->toBe(3)
        ->and(AuditEvent::query()->where('action', AuditAction::StatementImported)->count())->toBe(1);
    $first->forceFill(['state' => 'void'])->save();
    $page->call('$refresh')->assertSee('Match changed')->assertSee('Shop, one');
    Http::assertNothingSent();
});

test('changed files, duplicate identifiers, incorrect months and balance gaps never silently replace evidence', function () {
    $id = ReconciliationSource::factory()->create()->id;
    $file = pilotStatement('2026-11-05,x,Example,-8.51,');
    $preview = $this->ledger->preview($this->finance, $id, '2026-11', $file, '10', '1.49');
    $this->ledger->save($this->finance, $preview, $file, '10', '1.49', '');
    expect(fn () => $this->ledger->preview($this->finance, $id, '2026-11', $file, '10', '1.49'))->toThrow(ValidationException::class);
    $corrected = pilotStatement('2026-11-05,x,Corrected,-8.50,');
    $new = $this->ledger->preview($this->finance, $id, '2026-11', $corrected, '10', '1.50');
    expect(fn () => $this->ledger->save($this->finance, $new, $corrected, '10', '1.50', ''))->toThrow(ValidationException::class)
        ->and(fn () => $this->ledger->save($this->finance, $preview, $corrected, '10', '1.50', 'Correction'))->toThrow(ValidationException::class);
    $this->ledger->save($this->finance, $new, $corrected, '10', '1.50', 'Corrected amount');
    expect(fn () => $this->ledger->save($this->finance, $new, $corrected, '10', '1.50', 'Stale preview'))->toThrow(ValidationException::class)
        ->and(DB::table('reconciliation_statements')->count())->toBe(2)
        ->and(DB::table('reconciliation_statements')->where('current_version', true)->sole()->closing)->toBe(150)
        ->and(DB::table('reconciliation_entries')->whereNotNull('external_key')->count())->toBe(1);
    foreach (["2026-11-05,x,One,-5,\n2026-11-07,x,Two,-5,", '2026-11-06,x,Off by one,-9.99,', '2026-11-31,x,Bad date,-10,', '2026-10-31,x,Other month,-10,', '2026-11-05,x,Precision,-10.001,', '2026-11-05,x,"unterminated,-10,'] as $bad) {
        expect(fn () => $this->ledger->preview($this->finance, $id, '2026-11', pilotStatement($bad), '10', '0'))->toThrow(ValidationException::class);
    }
});

test('ambiguous exact references need manual review and one expense cannot satisfy two bank charges', function () {
    $source = ReconciliationSource::factory()->create();
    $cost = Purchase::factory()->create(['location_id' => $this->main->id, 'amount_cents' => 1200, 'state' => 'ready', 'spent_on' => '2026-11-07', 'reference' => 'X']);
    $file = pilotStatement("2026-11-07,i1,Store,-12,X\n2026-11-07,i2,Store,-12,X");
    $this->ledger->save($this->finance, $this->ledger->preview($this->finance, $source->id, '2026-11', $file, '24', '0'), $file, '24', '0', '');
    $ids = DB::table('reconciliation_entries')->where('status', 'open')->pluck('id');
    $data = ['status' => 'matched', 'owner' => $this->owner->id, 'due' => '2026-12-10', 'office' => '', 'match' => 'bank:purchase:'.$cost->id, 'note' => 'Receipt checked'];
    $this->ledger->review($this->finance, $source->id, '2026-11', $ids[0], 0, $data);
    expect(fn () => $this->ledger->review($this->finance, $source->id, '2026-11', $ids[1], 0, $data))->toThrow(ValidationException::class)
        ->and(fn () => $this->ledger->review($this->finance, $source->id, '2026-11', $ids[0], 0, $data))->toThrow(ValidationException::class);
});

test('pending ACH stays open until verified and in-transit evidence keeps an owner and clearing date', function () {
    $job = soldProject($this->main, User::factory()->withRoleAt(Role::SalesConsultant, $this->main)->create());
    $record = app(RecordPayments::class);
    $invoice = $record->recordInvoice($job, 'final', 'F1', '1000', '2026-11-01', $this->finance);
    $pay = $record->recordPayment($job, $invoice->id, '300', 'ach', '2026-11-26', 'Example', null, $this->finance);
    $source = ReconciliationSource::factory()->create();
    $file = pilotStatement('2026-11-26,p1,Transfer,300,Example');
    $this->ledger->save($this->finance, $this->ledger->preview($this->finance, $source->id, '2026-11', $file, '0', '300'), $file, '0', '300', '');
    $entry = DB::table('reconciliation_entries')->sole();
    expect($entry->status)->toBe('open');
    Livewire::actingAs($this->finance)->test('pages::finance.reconciliation')
        ->call('edit', $entry->id)->set('status', 'matched')->set('match', 'bank:payment:'.$pay->id)
        ->set('note', 'Provider confirmation')->call('saveReview')->assertHasErrors('statement')
        ->set('status', 'transit')->set('office', (string) $this->main->id)->set('owner', $this->owner->id)
        ->set('due', '2026-12-09')->call('saveReview')->assertSee('2026-12-09');
    $this->travel(2)->days();
    Livewire::actingAs($this->owner)->test('pages::finance.reconciliation')->assertSee('Transit overdue');
    expect($pay->refresh()->settled_at)->toBeNull()->and(DB::table('reconciliation_entries')->sole()->owner_id)->toBe($this->owner->id);
});

test('posted customer receipts match once and a later reversal reopens the exception', function () {
    $job = soldProject($this->other, User::factory()->withRoleAt(Role::SalesConsultant, $this->other)->create());
    $record = app(RecordPayments::class);
    $invoice = $record->recordInvoice($job, 'final', 'F1', '1000', '2026-11-01', $this->finance);
    $pay = $record->recordPayment($job, $invoice->id, '100', 'card', '2026-11-10', 'CardTest', null, $this->finance);
    $file = pilotStatement('2026-11-10,in1,Deposit,100,CardTest');
    foreach (['Operating', 'Materials'] as $name) {
        $source = $this->ledger->register($this->owner, '2026-11', 'bank', $name);
        $this->ledger->save($this->owner, $this->ledger->preview($this->owner, $source->id, '2026-11', $file, '0', '100'), $file, '0', '100', '');
    }
    expect(DB::table('reconciliation_entries')->where('status', 'matched')->sole()->location_id)->toBe($this->other->id);
    $pay->forceFill(['reversed_at' => now()])->save();
    Livewire::actingAs($this->owner)->test('pages::finance.reconciliation')->assertSee('Match changed');
});

test('sources carry forward, zero-activity statements need controls and new reviews invalidate a replacement preview', function () {
    $source = $this->ledger->register($this->owner, '2026-10', 'bank', 'Operating');
    $empty = pilotStatement('');
    $this->ledger->save($this->owner, $this->ledger->preview($this->owner, $source->id, '2026-10', $empty, '5', '5'), $empty, '5', '5', '');
    Livewire::actingAs($this->owner)->test('pages::finance.reconciliation')->assertSee('Missing statement');
    $file = pilotStatement('2026-11-08,out1,Unknown,-10,');
    $this->ledger->save($this->owner, $this->ledger->preview($this->owner, $source->id, '2026-11', $file, '11', '1'), $file, '11', '1', '');
    $replacement = pilotStatement('2026-11-08,out1,Correction,-10,');
    $preview = $this->ledger->preview($this->owner, $source->id, '2026-11', $replacement, '11', '1');
    $entry = DB::table('reconciliation_entries')->sole();
    $data = ['status' => 'open', 'owner' => $this->local->id, 'due' => '2026-12-10', 'office' => '', 'match' => '', 'note' => 'Review the receipt'];
    expect(fn () => $this->ledger->review($this->owner, $source->id, '2026-11', $entry->id, 0, $data))->toThrow(ValidationException::class);
    $data['owner'] = $this->finance->id;
    $this->ledger->review($this->owner, $source->id, '2026-11', $entry->id, 0, $data);
    expect(fn () => $this->ledger->save($this->owner, $preview, $replacement, '11', '1', 'Replace statement'))->toThrow(ValidationException::class);
    Livewire::actingAs($this->owner)->test('pages::finance.reconciliation')->assertSee('Opening differs from prior closing balance')
        ->call('edit', $entry->id)->assertSee('Review the receipt');
});
