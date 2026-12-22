<?php

namespace App\Actions\Estimates;

use App\Actions\Audit\RecordAuditEvent;
use App\Enums\AuditAction;
use App\Models\Agreement;
use App\Models\Estimate;
use App\Models\EstimateEmail;
use App\Models\EstimateOption;
use App\Models\Lead;
use App\Models\Proposal;
use App\Models\User;
use App\Support\Attachments\EstimateMedia;
use App\Support\Pricing\EstimatePricing;
use App\Support\Sales\VisitContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ManageEstimateDraft
{
    public function __construct(
        private StartEstimate $start,
        private EstimatePricing $pricing,
        private RecordAuditEvent $audit,
    ) {}

    /** Retiring a draft must never remove linked sales or accounting work. */
    public static function removable(Estimate $estimate): bool
    {
        return $estimate->archived_at === null
            && $estimate->quickbooks_tax_at === null
            && ! self::hasLinkedWork([$estimate->id]);
    }

    /** @param array<int, int> $ids */
    private static function hasLinkedWork(array $ids): bool
    {
        return self::linkedEstimateIds($ids) !== [];
    }

    /**
     * Include corrected presentations that the active proposal relation omits.
     *
     * @param  array<int, int>  $ids
     * @return list<int>
     */
    public static function linkedEstimateIds(array $ids): array
    {
        if (! $ids) {
            return [];
        }

        return array_values(EstimateOption::query()->select('estimate_id')->whereIn('estimate_id', $ids)
            ->whereNotNull('quickbooks_estimate_id')
            ->union(Proposal::query()->select('estimate_id')->whereIn('estimate_id', $ids))
            ->union(Agreement::query()->select('estimate_id')->whereIn('estimate_id', $ids))
            ->toBase()->pluck('estimate_id')->map(fn ($id): int => (int) $id)->all());
    }

    public static function version(Estimate $estimate): string
    {
        $estimate->loadMissing(['options.areas.surfaces', 'options.lineItems']);

        return self::fingerprint(
            $estimate,
            EstimateMedia::versions([$estimate->id])[$estimate->id] ?? [],
            EstimateEmail::query()->where('estimate_id', $estimate->id)->max('id'),
        );
    }

    /** @param array<int, string> $media */
    private static function fingerprint(Estimate $estimate, array $media, ?int $lastEmail): string
    {
        return hash('sha256', json_encode([
            Arr::except($estimate->getAttributes(), ['options_max_total_cents', 'proposal_max_sold_cents']),
            $estimate->options->map(fn (EstimateOption $option): string => $option->setRelation('estimate', $estimate)->scopeVersionWithMedia($media)),
            $lastEmail,
        ], JSON_THROW_ON_ERROR));
    }

    public function handle(Estimate $estimate, string $action, int $optionId, string $version, ?int $visitId, User $actor): ?Estimate
    {
        Gate::forUser($actor)->authorize('update', $estimate);
        abort_unless(in_array($action, ['duplicate', 'archive', 'delete'], true), 404);

        return DB::transaction(function () use ($estimate, $action, $optionId, $version, $visitId, $actor): ?Estimate {
            $lead = Lead::query()->lockForUpdate()->findOrFail($estimate->lead_id);
            $locked = $lead->estimates()->where('location_id', $lead->location_id)->lockForUpdate()->findOrFail($estimate->id);
            $locked->setRelation('lead', $lead);
            Gate::forUser($actor)->authorize('update', $locked);
            if (self::version($locked) !== $version) {
                throw ValidationException::withMessages(['draftAction' => __('This estimate changed. Close this window and review it again.')]);
            }

            if ($action === 'duplicate') {
                return $this->duplicate($locked, $locked->options->findOrFail($optionId), $visitId, $actor);
            }

            if (! self::removable($locked)) {
                throw ValidationException::withMessages(['draftAction' => __('Only a draft without a recorded presentation or QuickBooks estimate can be removed.')]);
            }

            $this->changeStatus($locked, $action, $actor);

            return null;
        });
    }

    public function restore(Lead $lead, int $estimateId, int $revision, User $actor): void
    {
        Gate::forUser($actor)->authorize('create', [Estimate::class, $lead]);

        DB::transaction(function () use ($lead, $estimateId, $revision, $actor): void {
            $lead = Lead::query()->lockForUpdate()->findOrFail($lead->id);
            Gate::forUser($actor)->authorize('create', [Estimate::class, $lead]);
            $draft = Estimate::query()->whereBelongsTo($lead)->where('location_id', $lead->location_id)
                ->whereNotNull('archived_at')->where('draft_revision', '>', 0)
                ->lockForUpdate()->findOrFail($estimateId);
            abort_unless($draft->draft_revision === $revision, 409);

            $draft->setRelation('lead', $lead);
            self::authorizeArchived($draft, $actor);
            abort_unless($draft->quickbooks_tax_at === null && ! self::hasLinkedWork([$draft->id]), 409);
            $this->changeStatus($draft, 'unarchive', $actor);
        });
    }

    private static function authorizeArchived(Estimate $draft, User $actor): void
    {
        $active = clone $draft;
        $active->forceFill(['archived_at' => null, 'draft_deleted' => false]);
        Gate::forUser($actor)->authorize('update', $active);
    }

    private function changeStatus(Estimate $draft, string $action, User $actor): void
    {
        $before = $draft->draft_deleted ? 'deleted' : ($draft->archived_at ? 'archived' : 'active');
        [$after, $event] = match ($action) {
            'unarchive' => ['active', AuditAction::LeadEstimateRestored],
            'archive' => ['archived', AuditAction::LeadEstimateArchived],
            'delete' => ['deleted', AuditAction::LeadEstimateDeleted],
            default => abort(404),
        };
        $draft->forceFill([
            'archived_at' => $after === 'active' ? null : ($draft->archived_at ?? now()),
            'draft_deleted' => $after === 'deleted',
            'draft_revision' => $draft->draft_revision + 1,
        ])->save();
        $this->audit->handle(
            $event,
            $draft->lead,
            actor: $actor,
            before: ['estimate' => $draft->id, 'status' => $before],
            after: ['estimate' => $draft->id, 'status' => $after],
            location: $draft->location,
        );
    }

    /**
     * @param  Collection<int, Estimate>  $drafts
     * @return array<int, array{lead: int, revision: int, version: string}>
     */
    public static function reviewSelection(Collection $drafts, string $action, User $actor): array
    {
        abort_unless(in_array($action, ['archive', 'unarchive', 'delete', 'edit', 'duplicate'], true), 404);
        if (in_array($action, ['edit', 'duplicate'], true)) {
            abort_unless($drafts->count() === 1 && $drafts->sole()->archived_at !== null, 409);
        }
        if ($drafts->contains(fn (Estimate $estimate): bool => $estimate->quickbooks_tax_at !== null)
            || self::hasLinkedWork($drafts->modelKeys())) {
            throw ValidationException::withMessages(['bulkAction' => __('Choose drafts without a recorded presentation, agreement or QuickBooks estimate.')]);
        }
        $drafts->loadMissing(['lead.location', 'location', 'discounts', 'options.areas.surfaces', 'options.lineItems']);
        $media = EstimateMedia::versions($drafts->modelKeys());
        $emails = EstimateEmail::query()->whereIn('estimate_id', $drafts->modelKeys())
            ->selectRaw('estimate_id, max(id) as latest_id')->groupBy('estimate_id')->pluck('latest_id', 'estimate_id');
        $items = [];
        foreach ($drafts as $draft) {
            $archived = $draft->archived_at !== null;
            abort_unless($draft->lead->location_id === $draft->location_id, 404);
            if ($draft->draft_deleted || ($archived && $draft->draft_revision === 0) || $draft->options->count() !== 1
                || ($archived && $action === 'archive') || (! $archived && $action === 'unarchive')) {
                throw ValidationException::withMessages(['bulkAction' => __('This action is no longer available for all selected estimates.')]);
            }
            if ($archived) {
                Gate::forUser($actor)->authorize('create', [Estimate::class, $draft->lead]);
                self::authorizeArchived($draft, $actor);
            } else {
                Gate::forUser($actor)->authorize('update', $draft);
            }
            $items[$draft->id] = [
                'lead' => $draft->lead_id,
                'revision' => $draft->draft_revision,
                'version' => self::fingerprint($draft, $media[$draft->id] ?? [], $emails->get($draft->id)),
            ];
        }
        ksort($items);

        return $items;
    }

    /**
     * @param  Builder<Lead>  $visibleLeads
     * @param  array<int, array{lead: int, revision: int, version: string}>  $items
     */
    public function applySelection(Builder $visibleLeads, array $items, string $action, User $actor): ?Estimate
    {
        return DB::transaction(function () use ($visibleLeads, $items, $action, $actor): ?Estimate {
            $leadIds = array_unique(array_column($items, 'lead'));
            $leads = $visibleLeads->whereKey($leadIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            abort_unless($leads->count() === count($leadIds), 403);
            $drafts = Estimate::query()->whereKey(array_keys($items))->whereIn('lead_id', $leadIds)
                ->orderBy('id')->lockForUpdate()->get();
            foreach ($drafts as $draft) {
                $draft->setRelation('lead', $leads->get($draft->lead_id));
            }
            if ($items !== self::reviewSelection($drafts, $action, $actor)) {
                throw ValidationException::withMessages(['bulkAction' => __('An estimate changed. Review the selection again.')]);
            }
            if ($action === 'duplicate') {
                $source = clone $drafts->sole();
                $source->forceFill(['archived_at' => null]);

                return $this->duplicate($source, $source->options->sole(), null, $actor);
            }
            foreach ($drafts as $draft) {
                $this->changeStatus($draft, $action === 'edit' ? 'unarchive' : $action, $actor);
            }

            return $action === 'edit' ? $drafts->sole() : null;
        });
    }

    /** Copy only active work on this lead. A fresh draft has no delivery, agreement, media or accounting identity. */
    private function duplicate(Estimate $source, EstimateOption $option, ?int $visitId, User $actor): Estimate
    {
        $visit = VisitContext::estimateVisit($source->lead, $source, $visitId);
        abort_if($visitId !== null && $visitId !== $visit, 409);
        $copy = $this->start->handle($source->lead, $source->estimate_type->value, $actor, $visit);
        if ($copy->price_book_id !== $source->price_book_id) {
            throw ValidationException::withMessages(['draftAction' => __('The price book changed. Reprice the estimate before duplicating it.')]);
        }

        $terms = $source->only(['hourly_rate_cents', 'deposit_percent', 'deposit_flat_cents', 'priced_at']);
        if (! $source->taxIsFromQuickBooks()) {
            $terms += $source->only(['tax_name', 'tax_percent']);
        }
        $copy->forceFill($terms)->save();
        $copy->discounts()->delete();
        foreach ($source->discounts as $discount) {
            $copy->discounts()->save($discount->replicate());
        }

        $target = $copy->options()->sole();
        $target->forceFill($option->only(['name', 'description', 'closets_out']))->save();
        foreach ($option->areas as $area) {
            if ($area->scope_status === 'archived') {
                continue;
            }
            $room = $area->replicate(['crew_note', 'client_note'])->unsetRelations();
            $target->areas()->save($room);
            foreach ($area->surfaces as $surface) {
                if ($surface->scope_status !== 'archived') {
                    $rate = $surface->rate;
                    unset($rate['details']['crew_note']);
                    $room->surfaces()->save($surface->replicate()->forceFill(['rate' => $rate]));
                }
            }
        }
        foreach ($option->lineItems as $item) {
            if ($item->scope_status !== 'archived') {
                $target->lineItems()->save($item->replicate(['crew_note', 'client_note']));
            }
        }
        $this->pricing->refreshTotals($copy);
        $this->audit->handle(
            AuditAction::LeadEstimateDuplicated,
            $source->lead,
            actor: $actor,
            before: ['estimate' => $source->id, 'option' => $option->id],
            after: ['estimate' => $copy->id, 'option' => $target->id, 'total_cents' => $target->refresh()->total_cents],
            location: $source->location,
        );

        return $copy;
    }
}
