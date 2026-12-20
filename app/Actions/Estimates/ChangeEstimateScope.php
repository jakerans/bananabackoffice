<?php

namespace App\Actions\Estimates;

use App\Actions\Audit\RecordAuditEvent;
use App\Enums\AuditAction;
use App\Models\Estimate;
use App\Models\EstimateArea;
use App\Models\EstimateOption;
use App\Models\EstimateSurface;
use App\Models\User;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ChangeEstimateScope
{
    public function __construct(private ChangeEstimate $changeEstimate, private RecordAuditEvent $audit) {}

    public function handle(Estimate $estimate, EstimateOption $option, string $key, string $status, User $actor, string $expectedVersion): void
    {
        $this->move($estimate, $option, [$key], $status, $actor, $expectedVersion);
    }

    /** @param array<mixed> $keys */
    public function move(Estimate $estimate, EstimateOption $option, array $keys, string $status, User $actor, string $expectedVersion): void
    {
        $this->save($estimate, $option, $actor, $expectedVersion, function (EstimateOption $current) use ($keys, $status): void {
            $rows = $current->scopeRows();
            if ($keys === [] || ! array_is_list($keys)) {
                throw ValidationException::withMessages(['selection' => __('Select work to move.')]);
            }
            if (! in_array($status, ['included', 'optional', 'added', 'archived'], true)) {
                throw ValidationException::withMessages(['selection' => __('Choose a valid status for this work.')]);
            }
            foreach ($keys as $key) {
                if (! is_string($key) || ! isset($rows[$key])) {
                    throw new AuthorizationException;
                }
                $row = $rows[$key];
                if ($row instanceof EstimateSurface && in_array('area:'.$row->estimate_area_id, $keys, true)) {
                    throw ValidationException::withMessages(['selection' => __('Choose the whole room or individual surfaces, not both.')]);
                }
                if (in_array($status, ['optional', 'added'], true)) {
                    if ($row instanceof EstimateSurface && $rows['area:'.$row->estimate_area_id]->scope_status !== 'included') {
                        throw ValidationException::withMessages(['selection' => __('Move the area back into the estimate before offering an individual surface.')]);
                    }

                    if ($row instanceof EstimateArea) {
                        foreach ($row->surfaces as $surface) {
                            if ($surface->scope_status !== 'archived') {
                                $surface->scope_status = 'included';
                            }
                        }
                    }
                }

                $row->scope_status = $status;
            }
        });
    }

    /** @param  array<mixed>  $selected */
    public function saveSelection(Estimate $estimate, EstimateOption $option, array $selected, User $actor, string $expectedVersion): void
    {
        $this->save($estimate, $option, $actor, $expectedVersion, function (EstimateOption $current) use ($selected): void {
            $current->previewExtras($selected);
        });
    }

    /** @param  Closure(EstimateOption): void  $change */
    private function save(Estimate $estimate, EstimateOption $option, User $actor, string $expectedVersion, Closure $change): void
    {
        $this->changeEstimate->handle($estimate, $actor, function (Estimate $locked) use ($option, $actor, $expectedVersion, $change): void {
            Gate::forUser($actor)->authorize('update', $locked);
            $current = $locked->options()->whereKey($option->id)->lockForUpdate()->first() ?? throw new AuthorizationException;
            $current->setRelation('estimate', $locked);
            if ($expectedVersion !== $current->scopeVersion()) {
                throw ValidationException::withMessages(['selection' => __('This estimate changed. Reload it and review the latest work and prices.')]);
            }

            $change($current);
            $before = $after = [];
            foreach ($current->scopeRows() as $key => $part) {
                if ($part->isDirty('scope_status')) {
                    $before[$key] = $part->getOriginal('scope_status');
                    $after[$key] = $part->scope_status;
                    $part->save();
                }
            }

            if ($after !== []) {
                $current->forceFill(['quickbooks_synced_at' => null])->save();
                $this->audit->handle(
                    AuditAction::LeadEstimateScopeChanged,
                    $locked->lead,
                    actor: $actor,
                    before: ['estimate' => $locked->id, 'option' => $current->id, 'work' => $before],
                    after: ['estimate' => $locked->id, 'option' => $current->id, 'work' => $after],
                    location: $locked->location,
                );
            }
        });
    }
}
