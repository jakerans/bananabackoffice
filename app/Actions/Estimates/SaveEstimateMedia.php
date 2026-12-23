<?php

namespace App\Actions\Estimates;

use App\Actions\Attachments\AttachFile;
use App\Actions\Attachments\RemoveAttachment;
use App\Actions\Audit\RecordAuditEvent;
use App\Enums\AuditAction;
use App\Models\Attachment;
use App\Models\Estimate;
use App\Models\EstimateArea;
use App\Models\EstimateLineItem;
use App\Models\EstimateOption;
use App\Models\User;
use App\Support\Attachments\EstimateMedia;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * @phpstan-type Label array{title: string, description: string}
 * @phpstan-type Draft array{uploads: array<int, UploadedFile>, audiences: array<string, string>, labels?: array<string, Label>, removals: array<int, string>}
 */
class SaveEstimateMedia
{
    public function __construct(
        private ChangeEstimate $change,
        private AttachFile $attach,
        private RemoveAttachment $remove,
        private RecordAuditEvent $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $labels
     * @return array<string, Label>
     */
    public static function labels(array $labels): array
    {
        $values = Validator::make(['mediaLabels' => $labels], [
            'mediaLabels.*' => ['required', 'array:title,description', 'required_array_keys:title,description'],
            'mediaLabels.*.title' => ['nullable', 'string', 'max:'.EstimateMedia::TITLE_LENGTH, 'not_regex:/[\x00-\x1F\x7F]/'],
            'mediaLabels.*.description' => ['nullable', 'string', 'max:'.EstimateMedia::DESCRIPTION_LENGTH],
        ], attributes: ['mediaLabels.*.title' => 'file title', 'mediaLabels.*.description' => 'file description'])->validate();

        return array_map(fn (array $label): array => [
            'title' => trim((string) $label['title']),
            'description' => trim((string) $label['description']),
        ], $values['mediaLabels'] ?? []);
    }

    /** @param Draft $draft */
    public function handle(Estimate $estimate, int $optionId, string $version, array $draft, User $actor): void
    {
        $this->change->handle($estimate, $actor, function (Estimate $locked) use ($optionId, $version, $draft, $actor): void {
            $option = $locked->options()->whereKey($optionId)->lockForUpdate()->first() ?? throw new AuthorizationException;
            $option->setRelation('estimate', $locked);
            if ($option->scopeVersion() !== $version) {
                throw ValidationException::withMessages(['attachment' => __('This estimate changed. Close the file window and review the latest work.')]);
            }

            $this->apply($option, null, $draft, $actor);
        });
    }

    /**
     * Called inside the locked estimate, room or line transaction.
     *
     * @param  Draft  $draft
     */
    public function apply(EstimateOption $option, EstimateArea|EstimateLineItem|null $part, array $draft, User $actor): void
    {
        $estimate = $option->estimate;
        Gate::forUser($actor)->authorize('update', $estimate);
        if ($part !== null && ($part->estimate_option_id !== $option->id || $part->scope_status === 'archived')) {
            throw new AuthorizationException;
        }

        $files = EstimateMedia::editor($option, $part)->lockForUpdate()->get();
        $labels = self::labels($draft['labels'] ?? []);
        $keys = [...$files->map(fn (Attachment $file): string => 'file-'.$file->id), ...array_map(EstimateMedia::uploadKey(...), $draft['uploads'])];
        if (array_diff(array_keys($draft['removals']), $files->modelKeys()) || array_diff(array_keys($labels), $keys)) {
            throw new AuthorizationException;
        }
        foreach ($files as $file) {
            if (isset($draft['removals'][$file->id])) {
                $this->remove->handle($file, $draft['removals'][$file->id], 'update', $actor);

                continue;
            }
            $key = 'file-'.$file->id;
            $to = $draft['audiences'][$key] ?? EstimateMedia::audience($file);
            $this->updateFile($option, $part, $file, $this->audience($to), $labels[$key] ?? null, $actor);
        }

        foreach ($draft['uploads'] as $upload) {
            $key = EstimateMedia::uploadKey($upload);
            $to = $this->audience($draft['audiences'][$key] ?? 'private');
            $added = $this->attach->handle($estimate, EstimateMedia::kind($part ?? $option, $to), $upload, 'update', $actor);
            DB::afterRollBack(static function () use ($added): void {
                Storage::disk($added->disk)->delete($added->path);
            });
            $this->updateFile($option, $part, $added, $to, $labels[$key] ?? null, $actor);
        }
    }

    /** @param Label|null $label */
    private function updateFile(EstimateOption $option, EstimateArea|EstimateLineItem|null $part, Attachment $file, string $to, ?array $label, User $actor): void
    {
        $from = EstimateMedia::audience($file);
        $file->kind = EstimateMedia::kind($part ?? $option, $to);
        if ($label !== null) {
            foreach (['title', 'description'] as $field) {
                $value = $label[$field] === '' ? null : $label[$field];
                if ($file->{'estimate_'.$field} !== $value) {
                    $file->{'estimate_'.$field} = $value;
                }
            }
        }
        if (! $file->isDirty()) {
            return;
        }

        $file->save();
        $estimate = $option->estimate;
        $this->audit->handle(AuditAction::LeadEstimateScopeChanged, $estimate->lead, actor: $actor,
            before: ['audience' => $from],
            after: ['estimate' => $estimate->id, 'option' => $option->id,
                ...($part instanceof EstimateLineItem ? ['line_item' => $part->id] : ['area' => $part?->id]),
                'attachment' => $file->id, 'audience' => $to,
                'title_changed' => $file->wasChanged('estimate_title'),
                'description_changed' => $file->wasChanged('estimate_description'),
            ], location: $estimate->location);
    }

    private function audience(string $audience): string
    {
        if (! isset(EstimateMedia::AUDIENCES[$audience])) {
            throw ValidationException::withMessages(['attachment' => __('Choose who can see this file.')]);
        }

        return $audience;
    }
}
