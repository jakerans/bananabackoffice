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
use App\Support\Pricing\EstimatePricing;
use App\Support\Sales\VisitContext;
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
            && ! $estimate->options()->whereNotNull('quickbooks_estimate_id')->exists()
            && ! Proposal::query()->where('estimate_id', $estimate->id)->exists()
            && ! Agreement::query()->where('estimate_id', $estimate->id)->exists();
    }

    public static function version(Estimate $estimate): string
    {
        $estimate->loadMissing(['options.areas.surfaces', 'options.lineItems']);

        return hash('sha256', json_encode([
            $estimate->getAttributes(),
            $estimate->options->map(fn (EstimateOption $option): string => $option->setRelation('estimate', $estimate)->scopeVersion()),
            EstimateEmail::query()->where('estimate_id', $estimate->id)->max('id'),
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

            $locked->forceFill([
                'archived_at' => now(),
                'draft_deleted' => $action === 'delete',
                'draft_revision' => $locked->draft_revision + 1,
            ])->save();
            $this->audit->handle(
                $locked->draft_deleted ? AuditAction::LeadEstimateDeleted : AuditAction::LeadEstimateArchived,
                $lead,
                actor: $actor,
                before: ['estimate' => $locked->id, 'status' => 'active'],
                after: ['estimate' => $locked->id, 'status' => $locked->draft_deleted ? 'deleted' : 'archived'],
                location: $locked->location,
            );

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

            $status = $draft->draft_deleted ? 'deleted' : 'archived';
            $draft->forceFill(['archived_at' => null, 'draft_deleted' => false, 'draft_revision' => $revision + 1]);
            Gate::forUser($actor)->authorize('update', $draft);
            abort_unless(self::removable($draft), 409);
            $draft->save();

            $this->audit->handle(
                AuditAction::LeadEstimateRestored,
                $lead,
                actor: $actor,
                before: ['estimate' => $draft->id, 'status' => $status],
                after: ['estimate' => $draft->id, 'status' => 'active'],
                location: $draft->location,
            );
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
