<?php

namespace App\Actions\Estimates;

use App\Actions\Audit\RecordAuditEvent;
use App\Enums\AuditAction;
use App\Enums\RateCalculation;
use App\Enums\RateMeasure;
use App\Models\Estimate;
use App\Models\EstimateArea;
use App\Models\EstimateSurface;
use App\Models\PaintProduct;
use App\Models\ProductionRate;
use App\Models\User;
use App\Support\Money;
use App\Support\Pricing\Decimal;
use App\Support\Pricing\EstimateText;
use App\Support\Pricing\PaintSnapshot;
use App\Support\Pricing\RateSnapshot;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Add a piece of work to an area of an estimate, or change it
 * (docs/slice-31-estimating-plan.md, step 31c): the production rate, the
 * coats where the rate uses them, how many for a rate that counts items,
 * the paint and the prep hours.
 *
 * The surface keeps a copy of the rate and the paint as they are now. A copy
 * already kept is not replaced when the same rate or paint is chosen again,
 * so the estimate keeps the prices it was built with (decision 197, question
 * 4); repricing the estimate takes today's.
 *
 * @phpstan-import-type ProductRow from EstimateSurface
 */
class SaveEstimateSurface
{
    public function __construct(private ChangeEstimate $changeEstimate, private RecordAuditEvent $audit) {}

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function handle(Estimate $estimate, EstimateArea $area, ?EstimateSurface $surface, array $input, User $actor): EstimateSurface
    {
        return $this->changeEstimate->handle($estimate, $actor, function (Estimate $estimate) use ($area, $surface, $input, $actor): EstimateSurface {
            ChangeEstimate::ensureBelongs($estimate, $area);

            if ($surface !== null && $surface->estimate_area_id !== $area->id) {
                throw new AuthorizationException;
            }

            if ($surface) {
                $surface = $area->surfaces()->whereKey($surface->id)->lockForUpdate()->first() ?? throw new AuthorizationException;
            }
            $prepared = $this->prepare($estimate, $area->refresh(), $surface ? clone $surface : null, $input, $actor);
            $prepared->save();
            $this->auditHourlyChange($estimate, $surface, $prepared, $actor);

            return $prepared;
        });
    }

    /** @param array<string, mixed> $input */
    public function prepare(Estimate $estimate, EstimateArea $area, ?EstimateSurface $surface, array $input, User $actor): EstimateSurface
    {
        $values = Validator::make($input, [
            'scope_status' => ['sometimes', 'string', 'in:included,optional,added'],
            'production_rate_id' => ['required', 'integer'],
            'coats' => ['nullable', 'integer', 'min:1', 'max:'.ProductionRate::VALUES],
            'quantity' => ['nullable', ...ChangeEstimate::MEASUREMENT_RULES],
            'paint_product_id' => ['nullable', 'integer'],
            'additional_products' => ['sometimes', 'array', 'list'],
            'additional_products.*' => ['array:paint_product_id,color'],
            'additional_products.*.paint_product_id' => ['required', 'integer'],
            'additional_products.*.color' => ['nullable', 'string', 'max:150'],
            'visibility' => ['sometimes', 'array:'.implode(',', array_keys(EstimateSurface::VISIBILITY))],
            'visibility.*' => ['boolean'],
            'use_custom_hourly_rate' => ['sometimes', 'boolean'],
            'custom_hourly_rate' => ['nullable', 'string', 'max:20'],
            'prep_hours' => ['nullable', ...ChangeEstimate::MEASUREMENT_RULES],
            'details' => ['sometimes', 'array:internal_label,client_label,color,area_description,substrate_description,crew_note'],
            'details.internal_label' => ['nullable', 'string', 'max:255'],
            'details.client_label' => ['nullable', 'string', 'max:255'],
            'details.color' => ['nullable', 'string', 'max:150'],
            'details.area_description' => EstimateText::rules(5000),
            'details.substrate_description' => EstimateText::rules(5000),
            'details.crew_note' => EstimateText::rules(500),
        ], attributes: ['production_rate_id' => 'rate', 'paint_product_id' => 'paint', 'prep_hours' => 'prep hours'])->validate();

        $rate = $this->rate($estimate, (int) $values['production_rate_id'], $surface);
        $saved = $surface !== null && $surface->production_rate_id === $rate->id ? $surface->rate : RateSnapshot::fromProductionRate($rate)->toArray();
        $snapshot = RateSnapshot::fromArray($saved);
        $products = $snapshot->calculation === RateCalculation::PricePerUnit ? [] : $this->products($estimate, $surface, $values);
        $visibility = array_map(boolval(...), $values['visibility'] ?? []) + ($surface?->visibility() ?? EstimateSurface::VISIBILITY);
        if ($visibility != EstimateSurface::VISIBILITY) {
            $saved['visibility'] = $visibility;
        } else {
            unset($saved['visibility']);
        }

        $current = $surface?->rate['custom_hourly_cents'] ?? null;
        $override = $current;
        if (isset($values['use_custom_hourly_rate'])) {
            $override = $values['use_custom_hourly_rate']
                ? Money::toCents($values['custom_hourly_rate'] ?? null) ?? throw ValidationException::withMessages(['custom_hourly_rate' => __('Give a positive hourly rate in dollars.')])
                : null;
        }
        if ($override !== $current && Gate::forUser($actor)->denies('changeHourlyRate', $estimate)) {
            throw ValidationException::withMessages(['custom_hourly_rate' => __('Only a manager changes the hourly rate.')]);
        }
        if ($override !== null) {
            $saved['custom_hourly_cents'] = $override;
        } else {
            unset($saved['custom_hourly_cents']);
        }

        if (isset($values['details'])) {
            $details = $values['details'] + ($saved['details'] ?? []);
            $internal = trim($details['internal_label'] ?? '');
            $client = trim($details['client_label'] ?? '');
            $overrides = array_filter([
                'internal_label' => $internal === $snapshot->name ? null : $internal,
                'client_label' => $client === $snapshot->customerLabel ? null : $client,
                'color' => $products[0]['color'] ?? null,
                'area_description' => EstimateText::optional($details['area_description'] ?? null),
                'substrate_description' => EstimateText::optional($details['substrate_description'] ?? null),
                'crew_note' => EstimateText::optional($details['crew_note'] ?? null),
            ], filled(...));
            unset($saved['details']);
            if ($overrides !== []) {
                $saved['details'] = $overrides;
            }
        }
        $quantity = Decimal::normalize($values['quantity'] ?? null);

        if ($snapshot->measure === RateMeasure::Count && ($quantity === null || (float) $quantity <= 0)) {
            throw ValidationException::withMessages(['quantity' => __('Say how many.')]);
        }

        if ($surface === null && ($values['scope_status'] ?? 'included') !== 'included' && $area->scope_status !== 'included') {
            throw ValidationException::withMessages(['scope_status' => __('Move the area back into the estimate before offering an individual surface.')]);
        }

        $surface ??= new EstimateSurface;
        $surface->forceFill([
            'scope_status' => $surface->exists ? $surface->scope_status : ($values['scope_status'] ?? 'included'),
            'estimate_area_id' => $area->id,
            'production_rate_id' => $rate->id,
            'rate' => $saved,
            ...EstimateSurface::productAttributes($products),
            'coats' => $snapshot->coatsFor((int) ($values['coats'] ?? $rate->default_coats)),
            'quantity' => $snapshot->measure === RateMeasure::Count ? $quantity : '1',
            'prep_hours' => Decimal::normalize($values['prep_hours'] ?? null),
            'sort_order' => $surface->exists ? $surface->sort_order : (int) EstimateSurface::query()->where('estimate_area_id', $area->id)->max('sort_order') + 1,
        ]);

        return $surface;
    }

    /**
     * A rate from the estimate's price book, offered for its type; the one it already has is always allowed.
     *
     * @throws ValidationException
     */
    private function rate(Estimate $estimate, int $id, ?EstimateSurface $surface): ProductionRate
    {
        $rate = ProductionRate::query()->where('price_book_id', $estimate->price_book_id)->find($id);

        $kept = $surface !== null && $surface->production_rate_id === $id;

        if ($rate === null || (! $kept && (! $rate->is_active || ! in_array($estimate->estimate_type->value, $rate->estimate_types, true)))) {
            throw ValidationException::withMessages(['production_rate_id' => __('Choose a rate from this estimate\'s price book.')]);
        }

        return $rate;
    }

    /**
     * Match saved coverage and costs from the original rows, even after
     * reordering. New choices only accept active catalog IDs, never prices.
     *
     * @param  array<string, mixed>  $input
     * @return list<ProductRow>
     */
    private function products(Estimate $estimate, ?EstimateSurface $surface, array $input): array
    {
        $additional = $input['additional_products'] ?? $surface?->editorSettings()['additional_products'] ?? [];
        if (blank($input['paint_product_id'] ?? null)) {
            if ($additional !== []) {
                throw ValidationException::withMessages(['paint_product_id' => __('Select the first product or remove it.')]);
            }

            return [];
        }

        $rows = [[
            'paint_product_id' => $input['paint_product_id'],
            'color' => $input['details']['color'] ?? '',
        ], ...$additional];
        $originals = $surface?->productRows() ?? [];
        $catalog = PaintProduct::query()->where('price_book_id', $estimate->price_book_id)
            ->whereKey(array_column($rows, 'paint_product_id'))->get()->keyBy('id');
        $products = [];
        foreach ($rows as $index => $row) {
            $id = (int) $row['paint_product_id'];
            $kept = ($originals[$index]['paint_product_id'] ?? null) === $id
                ? $index : array_find_key($originals, fn (array $original): bool => $original['paint_product_id'] === $id);
            $paint = $catalog->get($id);
            if ($paint === null || ($kept === null && (! $paint->is_active || ! in_array($estimate->estimate_type->value, $paint->estimate_types, true)))) {
                $field = $index === 0 ? 'paint_product_id' : 'additional_products.'.($index - 1).'.paint_product_id';
                throw ValidationException::withMessages([$field => __('Choose a paint from this estimate\'s price book.')]);
            }

            $products[] = [
                'paint_product_id' => $id,
                'paint' => $kept === null ? PaintSnapshot::fromPaintProduct($paint)->toArray() : $originals[$kept]['paint'],
                'color' => filled($row['color'] ?? null) ? trim($row['color']) : null,
            ];
            if ($kept !== null) {
                unset($originals[$kept]);
            }
        }

        return $products;
    }

    public function auditHourlyChange(Estimate $estimate, ?EstimateSurface $before, EstimateSurface $after, User $actor): void
    {
        $previous = $before?->rate['custom_hourly_cents'] ?? null;
        $current = $after->rate['custom_hourly_cents'] ?? null;
        if ($previous === $current) {
            return;
        }

        $context = ['estimate' => $estimate->id, 'surface' => $after->id];
        $this->audit->handle(
            AuditAction::LeadEstimateHourlyRateChanged,
            $estimate->lead,
            actor: $actor,
            before: $context + ['hourly_rate' => $previous === null ? null : Money::format($previous)],
            after: $context + ['hourly_rate' => $current === null ? null : Money::format($current)],
            location: $estimate->location,
        );
    }
}
