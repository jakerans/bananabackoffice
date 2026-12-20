<?php

namespace App\Actions\Estimates;

use App\Actions\Audit\RecordAuditEvent;
use App\Enums\AuditAction;
use App\Models\Estimate;
use App\Models\EstimateOption;
use App\Models\PaintProduct;
use App\Models\User;
use App\Support\Pricing\PaintSnapshot;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class SwapEstimateProducts
{
    public function __construct(private ChangeEstimate $changeEstimate, private RecordAuditEvent $audit) {}

    /**
     * The saved paint name stays available even when the original product is retired.
     *
     * @return array<int, array{name: string, rows: array<int, string>}>
     */
    public static function sources(EstimateOption $option): array
    {
        $option->loadMissing('areas.surfaces');
        $sources = [];
        foreach ($option->areas as $area) {
            if ($area->scope_status === 'archived') {
                continue;
            }

            foreach ($area->surfaces as $surface) {
                $id = $surface->paint_product_id;
                if ($surface->scope_status === 'archived' || $id === null || $surface->paint === null) {
                    continue;
                }

                $sources[$id] ??= ['name' => $surface->paint['name'], 'rows' => []];
                $sources[$id]['rows'][$surface->id] = $area->name.' · '.$surface->rateSnapshot()->name;
            }
        }

        return $sources;
    }

    public static function productVersion(PaintProduct $product): string
    {
        return hash('sha256', json_encode(PaintSnapshot::fromPaintProduct($product)->toArray(), JSON_THROW_ON_ERROR));
    }

    /**
     * @param  list<int>  $surfaceIds
     */
    public function handle(Estimate $estimate, int $optionId, int $sourceId, int $replacementId, array $surfaceIds, string $scopeVersion, string $productVersion, User $actor): int
    {
        return $this->changeEstimate->handle($estimate, $actor, function (Estimate $locked) use ($optionId, $sourceId, $replacementId, $surfaceIds, $scopeVersion, $productVersion, $actor): int {
            Gate::forUser($actor)->authorize('update', $locked);
            $option = $locked->options()->whereKey($optionId)->with([
                'areas' => fn (Relation $areas) => $areas->lockForUpdate(),
                'areas.surfaces' => fn (Relation $surfaces) => $surfaces->lockForUpdate(),
            ])->lockForUpdate()->first() ?? throw new AuthorizationException;
            $option->setRelation('estimate', $locked);

            $source = self::sources($option)[$sourceId] ?? null;
            if ($source === null || array_keys($source['rows']) !== $surfaceIds || $option->scopeVersion() !== $scopeVersion) {
                throw ValidationException::withMessages(['productSwap' => __('The estimate changed. Close and reopen Swap Products to review the affected surfaces.')]);
            }

            $products = PaintProduct::query()->where('price_book_id', $locked->price_book_id)
                ->whereKey([$sourceId, $replacementId])->orderBy('id')->lockForUpdate()->get();
            $replacement = $products->find($replacementId);
            if ($products->count() !== 2 || $replacement === null || ! $replacement->is_active
                || ! in_array($locked->estimate_type->value, $replacement->estimate_types, true)) {
                throw ValidationException::withMessages(['swapReplacement' => __('Choose a different active product for this estimate.')]);
            }
            if (self::productVersion($replacement) !== $productVersion) {
                throw ValidationException::withMessages(['productSwap' => __('The replacement product changed. Close and reopen Swap Products to review it again.')]);
            }

            $snapshot = PaintSnapshot::fromPaintProduct($replacement)->toArray();
            foreach ($option->areas as $area) {
                foreach ($area->surfaces as $surface) {
                    if (isset($source['rows'][$surface->id])) {
                        $surface->forceFill(['paint_product_id' => $replacementId, 'paint' => $snapshot])->save();
                    }
                }
            }

            $option->forceFill(['quickbooks_synced_at' => null])->save();
            $context = ['estimate' => $locked->id, 'option' => $optionId, 'surfaces' => $surfaceIds];
            $this->audit->handle(
                AuditAction::LeadEstimateProductsSwapped,
                $locked->lead,
                actor: $actor,
                before: $context + ['product' => $sourceId, 'name' => $source['name']],
                after: $context + ['product' => $replacementId, 'name' => $replacement->name],
                location: $locked->location,
            );

            return count($surfaceIds);
        });
    }
}
