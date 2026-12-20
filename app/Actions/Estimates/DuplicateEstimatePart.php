<?php

namespace App\Actions\Estimates;

use App\Actions\Audit\RecordAuditEvent;
use App\Enums\AuditAction;
use App\Models\Estimate;
use App\Models\EstimateArea;
use App\Models\EstimateOption;
use App\Models\EstimateSurface;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class DuplicateEstimatePart
{
    public function __construct(private ChangeEstimate $changeEstimate, private RecordAuditEvent $audit) {}

    /**
     * Replicate the saved snapshots, including retired rates and products.
     * The original sort order and new ID keep copies beside their source.
     */
    public function handle(Estimate $estimate, EstimateOption $option, string $key, User $actor, string $expectedVersion): void
    {
        $this->changeEstimate->handle($estimate, $actor, function (Estimate $locked) use ($option, $key, $actor, $expectedVersion): void {
            Gate::forUser($actor)->authorize('update', $locked);
            $current = $locked->options()->whereKey($option->id)->lockForUpdate()->first() ?? throw new AuthorizationException;
            $current->setRelation('estimate', $locked);
            if ($current->scopeVersion() !== $expectedVersion) {
                throw ValidationException::withMessages(['selection' => __('This estimate changed. Reload it and review the latest work and prices.')]);
            }

            $rows = $current->scopeRows();
            $source = $rows[$key] ?? throw new AuthorizationException;
            if ($source->scope_status === 'archived' || ($source instanceof EstimateSurface && $rows['area:'.$source->estimate_area_id]->scope_status === 'archived')) {
                throw ValidationException::withMessages(['selection' => __('Restore this work before duplicating it.')]);
            }

            $copy = $source->replicate()->unsetRelations();
            $copy->save();
            $work = [$copy->scopeKey() => $copy->scope_status];

            if ($source instanceof EstimateArea) {
                foreach ($source->surfaces as $surface) {
                    if ($surface->scope_status === 'archived') {
                        continue;
                    }

                    $child = $surface->replicate();
                    $child->forceFill(['estimate_area_id' => $copy->id])->save();
                    $work[$child->scopeKey()] = $child->scope_status;
                }
            }

            $current->forceFill(['quickbooks_synced_at' => null])->save();
            $this->audit->handle(
                AuditAction::LeadEstimateScopeChanged,
                $locked->lead,
                actor: $actor,
                before: ['estimate' => $locked->id, 'option' => $current->id, 'source' => $key],
                after: ['estimate' => $locked->id, 'option' => $current->id, 'duplicated_from' => $key, 'work' => $work],
                location: $locked->location,
            );
        });
    }
}
