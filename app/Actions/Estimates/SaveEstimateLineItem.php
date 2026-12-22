<?php

namespace App\Actions\Estimates;

use App\Actions\Audit\RecordAuditEvent;
use App\Enums\AuditAction;
use App\Enums\LineItemPricing;
use App\Models\Estimate;
use App\Models\EstimateLineItem;
use App\Models\EstimateOption;
use App\Models\LineItemTemplate;
use App\Models\PaintProduct;
use App\Models\User;
use App\Support\Money;
use App\Support\Pricing\Decimal;
use App\Support\Pricing\EstimateText;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Add a line item to an option of an estimate, or change it
 * (docs/slice-31-estimating-plan.md, step 31c): from a line item template or
 * typed in, priced by hours, a set price or a quantity, as in PaintScout.
 *
 * A line item priced by hours uses the estimate's hourly rate, or the
 * template's own. Only a manager gives it another (decision 204, question 4).
 *
 * @phpstan-import-type Draft from SaveEstimateMedia
 * @phpstan-import-type Material from EstimateLineItem
 *
 * @phpstan-type MaterialInput array{paint_product_id: int|string, quantity: string, unit_price?: string|null, color?: string|null}
 */
class SaveEstimateLineItem
{
    public function __construct(
        private ChangeEstimate $changeEstimate,
        private SaveEstimateMedia $media,
        private RecordAuditEvent $audit,
    ) {}

    /**
     * @param  array{scope_status?: string, line_item_template_id?: int|string|null, name?: string, description?: string|null, client_note?: string|null, crew_note?: string|null, pricing?: string, hours?: string|null, work_order_hours?: string|null, price?: string|null, hourly_rate?: string|null, quantity?: string|null, hours_each?: string|null, price_each?: string|null, is_closet?: bool, hidden_on_work_order?: bool, materials?: list<MaterialInput>}  $input
     * @param  Draft|null  $media
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function handle(Estimate $estimate, EstimateOption $option, ?EstimateLineItem $item, array $input, User $actor, ?string $version = null, ?array $media = null): EstimateLineItem
    {
        return $this->changeEstimate->handle($estimate, $actor, function (Estimate $estimate) use ($option, $item, $input, $actor, $version, $media): EstimateLineItem {
            Gate::forUser($actor)->authorize('update', $estimate);
            $option = $estimate->options()->whereKey($option->id)->lockForUpdate()->first() ?? throw new AuthorizationException;
            $option->setRelation('estimate', $estimate);
            if (($media !== null && $version === null) || ($version !== null && $version !== $option->scopeVersion())) {
                throw ValidationException::withMessages(['attachment' => __('The estimate changed. Close this line item and reopen it to review the latest work.')]);
            }
            if ($item !== null) {
                $item = $option->lineItems()->whereKey($item->id)->lockForUpdate()->first() ?? throw new AuthorizationException;
            }
            if ($item?->scope_status === 'archived') {
                throw new AuthorizationException;
            }

            $values = Validator::make($input, [
                'scope_status' => ['sometimes', 'string', 'in:included,optional,added'],
                // A retired line item is offered no more; one already on the estimate keeps it (step 35b).
                'line_item_template_id' => ['nullable', Rule::exists('line_item_templates', 'id')->where('price_book_id', $estimate->price_book_id)
                    ->where(fn ($query) => $query->where(fn ($offered) => $offered->where('is_active', true)->orWhere('id', $item?->line_item_template_id)))],
                'name' => ['required', 'string', 'max:200'],
                'description' => EstimateText::rules(60000),
                'client_note' => EstimateText::rules(5000),
                'crew_note' => EstimateText::rules(500),
                'pricing' => ['required', Rule::enum(LineItemPricing::class)],
                'hours' => ['exclude_unless:pricing,hours', 'nullable', ...ChangeEstimate::MEASUREMENT_RULES],
                'work_order_hours' => ['exclude_unless:pricing,price', 'nullable', ...ChangeEstimate::MEASUREMENT_RULES],
                'price' => ['exclude_unless:pricing,price', 'nullable', 'string', 'max:20'],
                'hourly_rate' => ['exclude_unless:pricing,hours', 'nullable', 'string', 'max:20'],
                'quantity' => ['exclude_unless:pricing,quantity', 'nullable', ...ChangeEstimate::MEASUREMENT_RULES],
                'hours_each' => ['exclude_unless:pricing,quantity', 'nullable', ...ChangeEstimate::MEASUREMENT_RULES],
                'price_each' => ['exclude_unless:pricing,quantity', 'nullable', 'string', 'max:20'],
                'materials' => ['sometimes', 'array', 'list'],
                'materials.*' => ['array:paint_product_id,quantity,unit_price,color'],
                'materials.*.color' => ['nullable', 'string', 'max:150'],
                'materials.*.paint_product_id' => ['required', 'integer', 'min:1'],
                'materials.*.quantity' => ['required', ...ChangeEstimate::MEASUREMENT_RULES],
                'materials.*.unit_price' => ['nullable', 'string', 'max:20'],
                'is_closet' => ['nullable', 'boolean'],
                'hidden_on_work_order' => ['sometimes', 'boolean'],
            ], attributes: ['line_item_template_id' => 'line item', 'hourly_rate' => 'hourly rate', 'hours_each' => 'hours each', 'price_each' => 'price each'])->validate();

            $pricing = LineItemPricing::from($values['pricing']);
            $template = filled($values['line_item_template_id'] ?? null) ? LineItemTemplate::query()->findOrFail((int) $values['line_item_template_id']) : null;

            $attributes = [
                'hours' => null,
                'price_cents' => null,
                'hourly_rate_cents' => null,
                'quantity' => null,
                'hours_each' => null,
                'price_each_cents' => null,
            ];

            if ($pricing === LineItemPricing::Hours) {
                $attributes['hours'] = Decimal::normalize($values['hours'] ?? null) ?? throw ValidationException::withMessages(['hours' => __('Give the hours.')]);
                $attributes['hourly_rate_cents'] = $this->hourlyRate($estimate, $item, $template, $values['hourly_rate'] ?? null, $actor);
            } elseif ($pricing === LineItemPricing::Price) {
                $attributes['hours'] = Decimal::normalize($values['work_order_hours'] ?? null);
                $attributes['price_cents'] = $this->cents($values['price'] ?? null, 'price');
            } else {
                $attributes['quantity'] = Decimal::normalize($values['quantity'] ?? null) ?? throw ValidationException::withMessages(['quantity' => __('Say how many.')]);
                $attributes['hours_each'] = Decimal::normalize($values['hours_each'] ?? null) ?? '0';
                $attributes['price_each_cents'] = $this->cents($values['price_each'] ?? null, 'price_each');
            }

            $item ??= new EstimateLineItem;
            $previous = $item->materials ?? [];
            if (isset($values['materials'])) {
                $attributes['materials'] = $this->materials($estimate, $previous, $values['materials'], $actor) ?: null;
            }
            foreach (['client_note', 'crew_note'] as $field) {
                if (array_key_exists($field, $values)) {
                    $attributes[$field] = EstimateText::optional($values[$field]);
                }
            }
            $item->forceFill($attributes + [
                'scope_status' => $item->exists ? $item->scope_status : ($values['scope_status'] ?? 'included'),
                'estimate_option_id' => $option->id,
                'line_item_template_id' => $template?->id,
                'name' => trim($values['name']),
                'description' => EstimateText::optional($values['description'] ?? null),
                'pricing' => $pricing,
                'is_closet' => (bool) ($values['is_closet'] ?? $item->is_closet ?? false),
                'hidden_on_work_order' => (bool) ($values['hidden_on_work_order'] ?? $item->hidden_on_work_order ?? false),
                'sort_order' => $item->exists ? $item->sort_order : (int) EstimateLineItem::query()->where('estimate_option_id', $option->id)->max('sort_order') + 1,
            ])->save();

            if ($media !== null) {
                $this->media->apply($option, $item, $media, $actor);
            }
            $changedMaterials = $previous != ($item->materials ?? []);
            if ($changedMaterials || $item->wasChanged(['client_note', 'crew_note']) || ($item->wasRecentlyCreated && (filled($item->client_note) || filled($item->crew_note)))) {
                $this->audit->handle(AuditAction::LeadEstimateScopeChanged, $estimate->lead, actor: $actor,
                    before: $changedMaterials ? ['materials' => $previous] : [],
                    after: ['estimate' => $estimate->id, 'option' => $option->id, 'line_item' => $item->id,
                        ...($changedMaterials ? ['materials' => $item->materials ?? []] : []),
                        'client_note' => filled($item->client_note), 'crew_note' => filled($item->crew_note)], location: $estimate->location);
            }

            return $item;
        });
    }

    /**
     * Match saved products once each so reordering preserves the snapshot
     * without letting a second row reuse a retired paint or a negotiated price.
     *
     * @param  list<Material>  $originals
     * @param  list<MaterialInput>  $rows
     * @return list<Material>
     */
    private function materials(Estimate $estimate, array $originals, array $rows, User $actor): array
    {
        if ($rows === []) {
            return [];
        }

        $catalog = PaintProduct::query()->where('price_book_id', $estimate->price_book_id)
            ->whereKey(array_column($rows, 'paint_product_id'))->get()->keyBy('id');
        $mayOverride = Gate::forUser($actor)->allows('changeHourlyRate', $estimate);
        $materials = [];
        foreach ($rows as $index => $row) {
            $id = (int) $row['paint_product_id'];
            $priceField = "materials.$index.unit_price";
            $cents = filled($row['unit_price'] ?? null) ? $this->cents($row['unit_price'], $priceField) : null;
            $match = array_find_key($originals, fn (array $saved): bool => $saved['paint_product_id'] === $id
                && ($cents === null || $saved['unit_price_cents'] === $cents))
                ?? array_find_key($originals, fn (array $saved): bool => $saved['paint_product_id'] === $id);

            $quantity = Decimal::normalize($row['quantity']) ?? throw ValidationException::withMessages(["materials.$index.quantity" => __('Say how many.')]);
            if ($match !== null) {
                $material = $originals[$match];
                unset($originals[$match]);
            } else {
                $product = $catalog->get($id);
                if ($product === null || ! $product->is_active || ! in_array($estimate->estimate_type->value, $product->estimate_types, true)) {
                    throw ValidationException::withMessages(["materials.$index.paint_product_id" => __('Choose a paint from this estimate\'s price book.')]);
                }
                $material = EstimateLineItem::materialSnapshot($product, $quantity);
            }

            if ($cents !== null && $cents !== $material['unit_price_cents']) {
                if (! $mayOverride) {
                    throw ValidationException::withMessages([$priceField => __('Only a manager can change the material unit price.')]);
                }
                $material['unit_price_cents'] = $cents;
            }
            $material['quantity'] = $quantity;
            if (array_key_exists('color', $row)) {
                if (filled($row['color'])) {
                    $material['color'] = trim($row['color']);
                } else {
                    unset($material['color']);
                }
            }
            $materials[] = $material;
        }

        return $materials;
    }

    /**
     * Dollars as typed, in cents; zero is allowed, for a line item that only explains.
     *
     * @throws ValidationException
     */
    private function cents(?string $typed, string $field): int
    {
        return Money::toCents($typed, allowZero: true) ?? throw ValidationException::withMessages([$field => __('Give the price in dollars, such as 42.50.')]);
    }

    /**
     * The line item's own hourly rate, in cents, or null for the estimate's.
     * A rate the line item already has, or its template's, is kept; only a
     * manager types another.
     *
     * @throws ValidationException
     */
    private function hourlyRate(Estimate $estimate, ?EstimateLineItem $item, ?LineItemTemplate $template, ?string $typed, User $actor): ?int
    {
        $current = $item !== null ? $item->hourly_rate_cents : $template?->hourly_rate_cents;

        if (blank($typed)) {
            return Gate::forUser($actor)->allows('changeHourlyRate', $estimate) ? null : $current;
        }

        $cents = Money::toCents($typed) ?? throw ValidationException::withMessages(['hourly_rate' => __('Give the hourly rate in dollars, such as 85.')]);

        if ($cents !== $current && $cents !== $estimate->hourly_rate_cents && Gate::forUser($actor)->denies('changeHourlyRate', $estimate)) {
            throw ValidationException::withMessages(['hourly_rate' => __('Only a manager changes the hourly rate.')]);
        }

        return $cents === $estimate->hourly_rate_cents ? null : $cents;
    }
}
