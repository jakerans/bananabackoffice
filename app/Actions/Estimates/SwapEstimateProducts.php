<?php

namespace App\Actions\Estimates;

use App\Actions\Audit\RecordAuditEvent;
use App\Enums\AuditAction;
use App\Models\Estimate;
use App\Models\EstimateLineItem;
use App\Models\EstimateOption;
use App\Models\EstimateSurface;
use App\Models\PaintProduct;
use App\Models\User;
use App\Support\Pricing\PaintSnapshot;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** @phpstan-type Source array{name: string, rows: array<int, string>, items: array<int, string>} */
class SwapEstimateProducts
{
    public function __construct(private ChangeEstimate $changeEstimate, private RecordAuditEvent $audit) {}

    /**
     * The saved paint name stays available even when the original product is retired.
     *
     * @param  list<string>|null  $selection  A room includes only its bundled surfaces. Options have their own keys.
     * @return array<int, Source>
     */
    public static function sources(EstimateOption $option, ?array $selection = null): array
    {
        $option->loadMissing(['areas.surfaces', 'lineItems']);
        $selected = $selection === null ? null : array_fill_keys($selection, true);
        $sources = [];
        foreach ($option->areas as $area) {
            if ($area->scope_status === 'archived') {
                continue;
            }

            foreach ($area->surfaces as $surface) {
                if ($surface->scope_status === 'archived') {
                    continue;
                }
                if ($selected !== null && ! isset($selected[$surface->scopeKey()])
                    && ! ($surface->scope_status === 'included' && isset($selected[$area->scopeKey()]))) {
                    continue;
                }

                foreach ($surface->productRows() as $row) {
                    $id = $row['paint_product_id'];
                    if ($id === null) {
                        continue;
                    }
                    $sources[$id] ??= ['name' => $row['paint']['name'], 'rows' => [], 'items' => []];
                    $sources[$id]['rows'][$surface->id] = $area->name.' · '.$surface->rateSnapshot()->name;
                }
            }
        }

        foreach ($option->lineItems as $item) {
            if ($item->scope_status === 'archived' || ($selected !== null && ! isset($selected[$item->scopeKey()]))) {
                continue;
            }
            foreach ($item->materials ?? [] as $material) {
                $id = $material['paint_product_id'];
                $sources[$id] ??= ['name' => $material['name'], 'rows' => [], 'items' => []];
                $sources[$id]['items'][$item->id] = $item->name;
            }
        }

        return $sources;
    }

    public static function productVersion(PaintProduct $product): string
    {
        return hash('sha256', json_encode(PaintSnapshot::fromPaintProduct($product)->toArray(), JSON_THROW_ON_ERROR));
    }

    /**
     * Each mapping uses the original surfaces and line items, even if the replacement
     * is itself the source of another swap in the same confirmation.
     *
     * @param  array<int, array{replacement: int, surfaces: list<int>, items?: list<int>, version: string}>  $swaps  Keyed by original product ID.
     * @param  list<string>|null  $selection
     */
    public function handle(Estimate $estimate, int $optionId, array $swaps, string $scopeVersion, User $actor, ?array $selection = null): int
    {
        return $this->changeEstimate->handle($estimate, $actor, function (Estimate $locked) use ($optionId, $swaps, $scopeVersion, $actor, $selection): int {
            Gate::forUser($actor)->authorize('update', $locked);
            $option = $locked->options()->whereKey($optionId)->with([
                'areas' => fn (Relation $areas) => $areas->lockForUpdate(),
                'areas.surfaces' => fn (Relation $surfaces) => $surfaces->lockForUpdate(),
                'lineItems' => fn (Relation $items) => $items->lockForUpdate(),
            ])->lockForUpdate()->first() ?? throw new AuthorizationException;
            $option->setRelation('estimate', $locked);

            $sources = self::sources($option, $selection);
            if ($swaps === [] || $option->scopeVersion() !== $scopeVersion) {
                throw ValidationException::withMessages(['productSwap' => __('The estimate changed. Close and reopen Swap Products to review the affected work.')]);
            }

            $productIds = array_unique([...array_keys($swaps), ...array_column($swaps, 'replacement')]);
            $products = PaintProduct::query()->where('price_book_id', $locked->price_book_id)
                ->whereKey($productIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $updates = $lineUpdates = [];
            foreach ($swaps as $sourceId => $swap) {
                $source = $sources[$sourceId] ?? null;
                if ($source === null || array_keys($source['rows']) !== $swap['surfaces'] || array_keys($source['items']) !== ($swap['items'] ?? [])) {
                    throw ValidationException::withMessages(['productSwap' => __('The affected work changed. Close and reopen Swap Products.')]);
                }

                $replacement = $products->get($swap['replacement']);
                if (! $products->has($sourceId) || $replacement === null || $replacement->id === $sourceId
                    || ! $replacement->is_active || ! in_array($locked->estimate_type->value, $replacement->estimate_types, true)) {
                    throw ValidationException::withMessages(['productSwap' => __('Choose a different active product for this estimate.')]);
                }
                if (self::productVersion($replacement) !== $swap['version']) {
                    throw ValidationException::withMessages(['productSwap' => __('A replacement product changed. Close and reopen Swap Products to review it again.')]);
                }

                $snapshot = PaintSnapshot::fromPaintProduct($replacement)->toArray();
                foreach ($swap['surfaces'] as $id) {
                    $updates[$id][$sourceId] = ['paint_product_id' => $replacement->id, 'paint' => $snapshot];
                }
                foreach ($swap['items'] ?? [] as $id) {
                    $lineUpdates[$id][$sourceId] = $replacement;
                }
            }

            foreach ($option->areas as $area) {
                foreach ($area->surfaces as $surface) {
                    if (isset($updates[$surface->id])) {
                        $rows = $surface->productRows();
                        foreach ($rows as $index => $row) {
                            if ($replacement = $updates[$surface->id][$row['paint_product_id']] ?? null) {
                                $rows[$index] = $replacement + ['color' => $row['color']];
                            }
                        }
                        $surface->forceFill(EstimateSurface::productAttributes($rows))->save();
                    }
                }
            }

            foreach ($option->lineItems as $item) {
                if (! isset($lineUpdates[$item->id])) {
                    continue;
                }
                $materials = $item->materials ?? [];
                foreach ($materials as $index => $material) {
                    if ($replacement = $lineUpdates[$item->id][$material['paint_product_id']] ?? null) {
                        $materials[$index] = EstimateLineItem::materialSnapshot($replacement, $material['quantity']) + array_intersect_key($material, ['color' => true]);
                    }
                }
                $item->forceFill(['materials' => $materials])->save();
            }

            $option->forceFill(['quickbooks_synced_at' => null])->save();
            foreach ($swaps as $sourceId => $swap) {
                $context = ['estimate' => $locked->id, 'option' => $optionId, 'surfaces' => $swap['surfaces'], 'line_items' => $swap['items'] ?? []];
                $this->audit->handle(
                    AuditAction::LeadEstimateProductsSwapped,
                    $locked->lead,
                    actor: $actor,
                    before: $context + ['product' => $sourceId, 'name' => $sources[$sourceId]['name']],
                    after: $context + ['product' => $swap['replacement'], 'name' => $products[$swap['replacement']]->name],
                    location: $locked->location,
                );
            }

            return count($updates) + count($lineUpdates);
        });
    }
}
