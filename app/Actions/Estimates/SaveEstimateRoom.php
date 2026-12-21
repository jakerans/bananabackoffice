<?php

namespace App\Actions\Estimates;

use App\Actions\Audit\RecordAuditEvent;
use App\Enums\AuditAction;
use App\Models\Estimate;
use App\Models\EstimateOption;
use App\Models\EstimateSurface;
use App\Models\User;
use App\Support\Pricing\EstimateText;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Commit the reviewed room as a single change. A draft snapshot is used to
 * check the preview, never as a source of prices or a list of writable fields.
 *
 * @phpstan-import-type Draft from SaveEstimateMedia
 *
 * @phpstan-type Row array{origin: ?int, attributes: array<string, mixed>, input: ?array<string, mixed>}
 */
class SaveEstimateRoom
{
    public function __construct(
        private ChangeEstimate $change,
        private SaveEstimateArea $areas,
        private SaveEstimateMedia $media,
        private SaveEstimateSurface $surfaces,
        private RecordAuditEvent $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array{client_note: ?string, crew_note: ?string}
     */
    public static function notes(array $input): array
    {
        $notes = Validator::make($input, [
            'client_note' => EstimateText::rules(5000),
            'crew_note' => EstimateText::rules(500),
        ])->validate();

        return [
            'client_note' => EstimateText::optional($notes['client_note'] ?? null),
            'crew_note' => EstimateText::optional($notes['crew_note'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $details
     * @param  list<Row>  $rows
     * @param  Draft|null  $media
     */
    public function handle(Estimate $estimate, EstimateOption $option, array $details, array $rows, string $version, User $actor, ?array $media = null): void
    {
        $this->change->handle($estimate, $actor, function (Estimate $locked) use ($option, $details, $rows, $version, $actor, $media): void {
            Gate::forUser($actor)->authorize('update', $locked);
            $current = $locked->options()->whereKey($option->id)->lockForUpdate()->first() ?? throw new AuthorizationException;
            $current->setRelation('estimate', $locked);
            if ($current->scopeVersion() !== $version) {
                throw ValidationException::withMessages(['room' => __('The estimate changed. Close this area and reopen it to review the latest work and prices.')]);
            }

            $area = isset($details['id']) ? ($current->areas->firstWhere('id', $details['id']) ?? throw new AuthorizationException) : null;
            if ($area?->scope_status === 'archived') {
                throw new AuthorizationException;
            }

            $originals = $area?->surfaces->keyBy('id');
            $area = $this->areas->prepare($locked, $current, $area, $details);
            if (isset($details['notes'])) {
                $area->forceFill(self::notes($details['notes']));
            }
            $area->save();

            $work = [$area->scopeKey() => $area->scope_status];
            $position = (int) $originals?->max('sort_order');
            foreach ($rows as $row) {
                $source = $row['origin'] === null ? null : ($originals?->get($row['origin']) ?? throw new AuthorizationException);
                $status = $row['attributes']['scope_status'];
                $existing = isset($row['attributes']['id']);
                if ($source?->scope_status === 'archived' || ($existing && $row['attributes']['id'] !== $source?->id)) {
                    throw new AuthorizationException;
                }

                if ($status === 'deleted') {
                    if ($source && $existing) {
                        $work[$source->scopeKey()] = 'deleted';
                        (clone $source)->delete();
                    }

                    continue;
                }

                if (! in_array($status, ['included', 'optional', 'added', 'archived'], true)
                    || (in_array($status, ['optional', 'added'], true) && $area->scope_status !== 'included')) {
                    throw ValidationException::withMessages(['room' => __('Move the area back into the estimate before offering an individual substrate.')]);
                }

                $surface = $source === null ? null : clone $source;
                if ($row['input'] !== null) {
                    $surface = $this->surfaces->prepare($locked, $area, $surface, $row['input'], $actor);
                    $preview = (new EstimateSurface)->setRawAttributes($row['attributes']);
                    if ($surface->rate != $preview->rate || $surface->paint != $preview->paint) {
                        throw ValidationException::withMessages(['room' => __('A rate or paint changed. Edit the substrate to review its new price.')]);
                    }
                }

                if (! $surface) {
                    throw new AuthorizationException;
                }
                if (! $existing) {
                    $surface = $surface->replicate();
                    $surface->sort_order = ++$position;
                }
                $surface->scope_status = $status;
                if ($surface->isDirty()) {
                    $surface->save();
                    $this->surfaces->auditHourlyChange($locked, $source, $surface, $actor);
                    $work[$surface->scopeKey()] = $status;
                }
            }

            if ($media !== null) {
                $this->media->apply($current, $area, $media, $actor);
            }

            $current->forceFill(['quickbooks_synced_at' => null])->save();
            $this->audit->handle(
                AuditAction::LeadEstimateScopeChanged,
                $locked->lead,
                actor: $actor,
                after: ['estimate' => $locked->id, 'option' => $current->id, 'work' => $work],
                location: $locked->location,
            );
        });
    }
}
