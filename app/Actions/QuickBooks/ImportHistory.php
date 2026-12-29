<?php

namespace App\Actions\QuickBooks;

use App\Actions\Audit\RecordAuditEvent;
use App\Enums\AuditAction;
use App\Models\Location;
use App\Models\MonthlyClose;
use App\Models\Project;
use App\Models\QuickBooksHistory;
use App\Models\User;
use App\Support\QuickBooks\HistoryFile;
use App\Support\Reports\Reconciliation;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** @phpstan-import-type Row from HistoryFile */
final class ImportHistory
{
    public function __construct(private RecordAuditEvent $audit) {}

    /** @return array<string,mixed> */
    public function preview(User $actor, UploadedFile $file): array
    {
        Reconciliation::authorize($actor);
        $data = HistoryFile::upload($file);

        return $data['summary'] + ['new' => count($this->unseen($data['rows']))];
    }

    /**
     * @param  list<Row>  $rows
     * @return list<Row>
     */
    private function unseen(array $rows): array
    {
        $fresh = [];
        foreach (array_chunk($rows, 400) as $chunk) {
            $existing = QuickBooksHistory::query()->whereIn('identity', array_column($chunk, 'identity'))->get()->keyBy('identity');
            foreach ($chunk as $row) {
                $item = $existing->get($row['identity']);
                if (! $item) {
                    $fresh[] = $row;
                } elseif ($item->original !== $row['original']) {
                    HistoryFile::reject("An existing {$item->source} {$item->kind} (#{$item->id}) differs from this export. Check the original before importing.");
                }
            }
        }

        return $fresh;
    }

    /** @param array<string,mixed> $preview */
    public function save(User $actor, UploadedFile $file, array $preview): int
    {
        Reconciliation::authorize($actor);
        $data = HistoryFile::upload($file);
        if (($preview['digest'] ?? null) !== $data['summary']['digest']) {
            HistoryFile::reject('The file changed. Preview it again.');
        }

        return DB::transaction(function () use ($data, $actor, $preview): int {
            $months = array_unique(array_map(fn (array $row): string => substr($row['posted_on'], 0, 7), $data['rows']));
            sort($months);
            foreach ($months as $month) {
                MonthlyClose::query()->firstOrCreate(['month' => $month]);
                MonthlyClose::locked($month);
            }
            $new = $this->unseen($data['rows']);
            if (count($new) !== ($preview['new'] ?? null)) {
                HistoryFile::reject('History changed. Preview it again.');
            }
            $checked = [];
            foreach ($new as $row) {
                $month = substr($row['posted_on'], 0, 7);
                if (! isset($checked[$month])) {
                    MonthlyClose::ensureOpen($month, 'history');
                    $checked[$month] = true;
                }
                $item = QuickBooksHistory::query()->forceCreate($row + ['imported_by' => $actor->id, 'amount_cents' => $row['original']['amount_cents']]);
                $this->audit->handle(AuditAction::HistoryImported, $item, $actor, after: ['kind' => $item->kind, 'batch' => $preview['digest']]);
            }

            return count($new);
        }, 3);
    }

    /** @param array<string,mixed> $input */
    public function review(User $actor, int $id, int $revision, array $input): void
    {
        Reconciliation::authorize($actor);
        DB::transaction(function () use ($actor, $id, $revision, $input): void {
            $item = QuickBooksHistory::query()->findOrFail($id);
            MonthlyClose::ensureOpen(substr($item->posted_on, 0, 7), 'history');
            $item->refreshForUpdate();
            if ($revision !== $item->revision) {
                HistoryFile::reject('This review changed. Open the latest version.');
            }
            $input['evidence'] = trim((string) ($input['evidence'] ?? ''));
            $input['account'] = trim((string) ($input['account'] ?? ''));
            $allowed = array_keys($item->options());
            if ($item->classification !== null) {
                $allowed[] = 'reopen';
            }
            $fields = validator($input, [
                'type' => ['required', 'string', Rule::in($allowed)],
                'office' => 'required_if:type,location,project|nullable|integer|min:1',
                'job' => 'required_if:type,project|nullable|integer|min:1',
                'account' => 'required_unless:type,reopen|nullable|string|max:120',
                'evidence' => 'required|string|min:5|max:500',
            ])->validate();
            $type = $fields['type'];
            $office = null;
            $job = null;
            if (in_array($type, ['location', 'project'], true)) {
                $office = Location::query()->active()->where('id', $fields['office'])->lockForUpdate()->first();
                if (! $office) {
                    HistoryFile::reject('Select an active location.');
                }
                if ($type === 'project') {
                    $job = Project::query()->standing()->where('location_id', $office->id)->where('id', $fields['job'])->lockForUpdate()->first();
                    if (! $job) {
                        HistoryFile::reject('Check the job number and location.');
                    }
                }
            }
            $before = $item->classification;
            $review = ['type' => $type, 'office' => $office?->id, 'job' => $job?->id, 'account' => $type === 'reopen' ? null : $fields['account'], 'evidence' => $fields['evidence'], 'actor' => $actor->id, 'at' => now()->toISOString()];
            $item->forceFill(['classification' => $type === 'reopen' ? null : $type, 'reviews' => [...($item->reviews ?? []), $review], 'revision' => $revision + 1])->save();
            $this->audit->handle(AuditAction::HistoryReviewed, $item, $actor, before: ['type' => $before], after: ['type' => $type, 'revision' => $revision + 1]);
        }, 3);
    }
}
