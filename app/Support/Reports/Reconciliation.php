<?php

namespace App\Support\Reports;

use App\Actions\Audit\RecordAuditEvent;
use App\Enums\AuditAction;
use App\Enums\Permission;
use App\Models\Location;
use App\Models\MonthlyClose;
use App\Models\ReconciliationSource;
use App\Models\User;
use App\Support\Compensation\PayPeriods;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use stdClass;

/** @phpstan-import-type Statement from StatementCsv */
final class Reconciliation
{
    public const array STATES = ['open' => 'Needs review', 'matched' => 'Matched', 'transit' => 'In transit', 'documented' => 'Documented'];

    public function __construct(private RecordAuditEvent $audit) {}

    public static function authorize(User $actor): void
    {
        abort_unless($actor->hasPermissionAcrossAllLocations(Permission::FinanceAccess), 403);
    }

    public static function month(string $month): string
    {
        if (! PayPeriods::isPeriod($month) || $month < '2000-01' || $month >= PayPeriods::now()) {
            StatementCsv::reject('Select a completed calendar month.');
        }

        return $month;
    }

    public function register(User $actor, string $month, string $kind, string $name): ReconciliationSource
    {
        self::authorize($actor);
        self::month($month);
        $name = trim($name);
        validator(compact('name', 'kind'), [
            'kind' => ['required', Rule::in(array_keys(ReconciliationSource::KINDS))],
            'name' => ['required', 'string', 'max:64', 'not_regex:/\d(?:[ -]?\d){5,}/', 'unique:reconciliation_sources,name'],
        ])->validate();

        return DB::transaction(function () use ($actor, $month, $kind, $name): ReconciliationSource {
            MonthlyClose::ensureOpen($month, 'month');
            $source = ReconciliationSource::query()->forceCreate(['kind' => $kind, 'name' => $name, 'first_month' => $month]);
            $this->audit->handle(AuditAction::SourceAdded, $source, $actor, after: $source->only('name', 'kind', 'first_month'));

            return $source;
        });
    }

    public static function source(int $sourceId, string $month): ReconciliationSource
    {
        return ReconciliationSource::query()->where('first_month', '<=', self::month($month))->findOrFail($sourceId);
    }

    public static function current(int $sourceId, string $month): ?stdClass
    {
        return DB::table('reconciliation_statements')->where('source_id', $sourceId)->where('month', $month)->where('current_version', true)->first();
    }

    /**
     * @return array{source:int,month:string,digest:string,prior:int,reviews:int,count:int,in:int,out:int,closing:int,opening:int}
     */
    public function preview(User $actor, int $sourceId, string $month, UploadedFile $file, string $opening, string $closing): array
    {
        self::authorize($actor);
        $source = self::source($sourceId, $month);
        $parsed = StatementCsv::read($file, $month, $opening, $closing);
        $prior = self::current($sourceId, $month);
        if ($prior && $parsed['digest'] === $prior->digest) {
            StatementCsv::reject('This statement is already imported.');
        }

        return ['source' => $source->id, 'month' => $month, 'digest' => $parsed['digest'], 'prior' => $prior->id ?? 0, 'reviews' => $prior ? (int) DB::table('reconciliation_entries')->where('statement_id', $prior->id)->sum('revision') : 0, 'count' => count($parsed['lines']),
            'in' => $parsed['in'], 'out' => $parsed['out'], 'closing' => $parsed['closing'], 'opening' => $parsed['opening']];
    }

    /** @param array{source:int,month:string,digest:string,prior:int,reviews:int} $preview */
    public function save(User $actor, array $preview, UploadedFile $file, string $opening, string $closing, string $reason): void
    {
        self::authorize($actor);
        $month = self::month($preview['month']);
        $parsed = StatementCsv::read($file, $month, $opening, $closing);
        if ($parsed['digest'] !== $preview['digest']) {
            StatementCsv::reject('The statement changed. Preview it again.');
        }
        if ($preview['prior'] && (mb_strlen(trim($reason)) < 5 || mb_strlen($reason) > 300)) {
            StatementCsv::reject('Give a reason for replacing the statement (5 to 300 characters).');
        }

        DB::transaction(function () use ($actor, $preview, $month, $parsed, $reason): void {
            MonthlyClose::ensureOpen($month, 'statement');
            $source = ReconciliationSource::query()->where('first_month', '<=', $month)->lockForUpdate()->findOrFail($preview['source']);
            $prior = self::current($source->id, $month);
            if (($prior->id ?? 0) !== $preview['prior']) {
                StatementCsv::reject('The active statement changed. Preview it again.');
            }
            if ($prior) {
                if ((int) DB::table('reconciliation_entries')->where('statement_id', $prior->id)->sum('revision') !== $preview['reviews']) {
                    StatementCsv::reject('The statement was reviewed after this preview. Check it again before replacing.');
                }
                DB::table('reconciliation_statements')->where('id', $prior->id)->update(['current_version' => null]);
                DB::table('reconciliation_entries')->where('statement_id', $prior->id)->update(['match_key' => null, 'external_key' => null]);
            }
            $statement = DB::table('reconciliation_statements')->insertGetId([
                'source_id' => $source->id, 'month' => $month, 'opening' => $parsed['opening'], 'closing' => $parsed['closing'],
                'digest' => $parsed['digest'], 'current_version' => true, 'imported_by' => $actor->id, 'imported_at' => now(),
            ]);
            $matches = new StatementMatches($month, $source->kind, true);
            $links = $matches->exact($parsed['lines']);
            $rows = [];
            foreach ($parsed['lines'] as $i => $line) {
                $key = $links[$i] ?? null;
                $record = $key ? $matches->records[$key] : null;
                $rows[] = [
                    'statement_id' => $statement, 'posted_on' => $line['date'], 'amount_cents' => $line['amount'],
                    'details' => Crypt::encrypt($line + ['original_match' => $key]), 'external_key' => hash('sha256', $source->id.'|'.$line['id']),
                    'status' => $key ? 'matched' : 'open', 'match_key' => $key, 'location_id' => $record['office'] ?? null,
                    'corporate' => $record && $record['office'] === null, 'owner_id' => $actor->id, 'due_on' => today()->addDay()->toDateString(),
                ];
            }
            foreach (array_chunk($rows, 75) as $chunk) {
                if (DB::table('reconciliation_entries')->whereIn('external_key', array_column($chunk, 'external_key'))->exists()) {
                    StatementCsv::reject('A transaction ID already appears in another month for this source.');
                }
                DB::table('reconciliation_entries')->insert($chunk);
            }
            $this->audit->handle(AuditAction::StatementImported, $source, $actor, after: [
                'statement' => $statement, 'month' => $month, 'previous' => $prior->id ?? null, 'entries' => count($rows), 'matched' => count($links),
                'opening' => $parsed['opening'], 'closing' => $parsed['closing'], 'digest' => $parsed['digest'],
            ], reason: $prior ? trim($reason) : null);
        }, 3);
    }

    /** @param array{status:string,owner:int,due:string,office:string,match:string,note:string} $data */
    public function review(User $actor, int $sourceId, string $month, int $entryId, int $revision, array $data): void
    {
        self::authorize($actor);
        self::month($month);
        $data['note'] = trim($data['note']);
        validator($data, [
            'status' => ['required', Rule::in(array_keys(self::STATES))],
            'owner' => ['required', 'integer'], 'due' => ['required', 'date_format:Y-m-d'],
            'note' => ['required', 'string', 'min:5', 'max:500'],
        ])->validate();
        DB::transaction(function () use ($actor, $sourceId, $month, $entryId, $revision, $data): void {
            $locked = MonthlyClose::locked($month);
            $source = ReconciliationSource::query()->lockForUpdate()->findOrFail($sourceId);
            $statement = self::current($sourceId, $month) ?? abort(404);
            $entry = DB::table('reconciliation_entries')->where('statement_id', $statement->id)->where('id', $entryId)->lockForUpdate()->first() ?? abort(404);
            if ((int) $entry->revision !== $revision) {
                StatementCsv::reject('Someone else reviewed this entry. Refresh and check the latest evidence.');
            }
            $owner = User::query()->findOrFail($data['owner']);
            if (! $owner->hasPermissionAcrossAllLocations(Permission::FinanceAccess) || $owner->invitationIsPending()) {
                StatementCsv::reject('Choose an active company Finance reviewer.');
            }
            $status = $data['status'];
            if ($locked && ($entry->status !== 'transit' || ! in_array($status, ['matched', 'documented'], true))) {
                StatementCsv::reject('This month is final. Only outstanding transit follow-up can be cleared.');
            }
            $office = $data['office'];
            $key = null;
            if ($status === 'matched') {
                $matches = new StatementMatches($month, $source->kind, true);
                $key = $data['match'];
                $record = $matches->options($entry->amount_cents, $entry->posted_on, $entryId)[$key] ?? null;
                if (! $record || $record['pending']) {
                    StatementCsv::reject('Choose an available matching transaction. Pending ACH must remain in transit.');
                }
                $office = (string) ($record['office'] ?? 'corporate');
            }
            if ($office !== '' && $office !== 'corporate' && (! ctype_digit($office) || ! Location::query()->active()->whereKey((int) $office)->exists())) {
                StatementCsv::reject('Check the location.');
            }
            if ($status !== 'open' && $office === '') {
                StatementCsv::reject('Assign the entry to a location or corporate.');
            }
            if ($status === 'transit' && $data['due'] <= $entry->posted_on) {
                StatementCsv::reject('Choose an expected clearing date after the transaction.');
            }
            $history = $entry->evidence ? Crypt::decrypt($entry->evidence) : [];
            $change = ['status' => $status, 'match_key' => $key, 'owner_id' => $owner->id, 'due_on' => $data['due'],
                'location_id' => ctype_digit($office) ? (int) $office : null, 'corporate' => $office === 'corporate', 'revision' => $revision + 1];
            $history[] = $change + ['actor' => $actor->id, 'at' => now()->toDateTimeString(), 'note' => trim($data['note'])];
            DB::table('reconciliation_entries')->where('id', $entryId)->update($change + ['evidence' => Crypt::encrypt($history)]);
            $this->audit->handle(AuditAction::EntryReviewed, $source, $actor, before: ['status' => $entry->status, 'match_key' => $entry->match_key],
                after: $change + ['entry' => $entryId, 'statement' => $statement->id]);
        }, 3);
    }
}
