<?php

namespace App\Actions\Estimates;

use App\Actions\Attachments\AttachFile;
use App\Actions\Attachments\RemoveAttachment;
use App\Actions\Audit\RecordAuditEvent;
use App\Enums\AuditAction;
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
use Illuminate\Validation\ValidationException;

/**
 * @phpstan-type Draft array{uploads: array<int, UploadedFile>, audiences: array<string, string>, removals: array<int, string>}
 */
class SaveEstimateMedia
{
    public function __construct(
        private ChangeEstimate $change,
        private AttachFile $attach,
        private RemoveAttachment $remove,
        private RecordAuditEvent $audit,
    ) {}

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
        if (array_diff(array_keys($draft['removals']), $files->modelKeys())) {
            throw new AuthorizationException;
        }
        foreach ($files as $file) {
            if (isset($draft['removals'][$file->id])) {
                $this->remove->handle($file, $draft['removals'][$file->id], 'update', $actor);

                continue;
            }
            $from = EstimateMedia::audience($file);
            $to = $draft['audiences']['file-'.$file->id] ?? $from;
            if ($from !== $to) {
                $file->forceFill(['kind' => EstimateMedia::kind($part ?? $option, $this->audience($to))])->save();
                $this->audit->handle(AuditAction::LeadEstimateScopeChanged, $estimate->lead, actor: $actor,
                    before: ['audience' => $from],
                    after: ['estimate' => $estimate->id, 'option' => $option->id,
                        ...($part instanceof EstimateLineItem ? ['line_item' => $part->id] : ['area' => $part?->id]),
                        'attachment' => $file->id, 'audience' => $to], location: $estimate->location);
            }
        }

        foreach ($draft['uploads'] as $upload) {
            $to = $this->audience($draft['audiences'][EstimateMedia::uploadKey($upload)] ?? 'private');
            $added = $this->attach->handle($estimate, EstimateMedia::kind($part ?? $option, $to), $upload, 'update', $actor);
            DB::afterRollBack(static function () use ($added): void {
                Storage::disk($added->disk)->delete($added->path);
            });
        }
    }

    private function audience(string $audience): string
    {
        if (! isset(EstimateMedia::AUDIENCES[$audience])) {
            throw ValidationException::withMessages(['attachment' => __('Choose who can see this file.')]);
        }

        return $audience;
    }
}
