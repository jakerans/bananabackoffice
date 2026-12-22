<?php

namespace App\Actions\Estimates;

use App\Actions\Audit\RecordAuditEvent;
use App\Enums\AuditAction;
use App\Models\Estimate;
use App\Models\EstimateOption;
use App\Models\EstimateTemplate;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class SaveEstimateTemplate
{
    public function __construct(private RecordAuditEvent $audit) {}

    /**
     * Saving a reusable scope never edits, reprices or syncs the original quote.
     *
     * @param  array<mixed>  $descriptions  Only explicitly reviewed descriptions.
     */
    public function handle(Estimate $estimate, int $optionId, string $scopeVersion, string $name, User $actor, ?string $replace = null, array $descriptions = []): EstimateTemplate
    {
        Gate::forUser($actor)->authorize('update', $estimate);
        $name = trim($name);
        Validator::make(['templateName' => $name], ['templateName' => ['required', 'string', 'max:150']])->validate();

        return DB::transaction(function () use ($estimate, $optionId, $scopeVersion, $name, $actor, $replace, $descriptions): EstimateTemplate {
            $lead = Lead::query()->lockForUpdate()->findOrFail($estimate->lead_id);
            $locked = $lead->estimates()->lockForUpdate()->findOrFail($estimate->id);
            $locked->setRelation('lead', $lead);
            Gate::forUser($actor)->authorize('update', $locked);
            $option = $locked->options()->whereKey($optionId)->lockForUpdate()->first() ?? throw new AuthorizationException;
            $option->setRelation('estimate', $locked);
            if ($locked->price_book_id === null || $scopeVersion !== $option->scopeVersion()) {
                throw ValidationException::withMessages(['template' => __('The estimate changed. Review it before saving a template.')]);
            }

            $template = $replace === null ? new EstimateTemplate : EstimateTemplate::lockSelection($locked, $replace);
            if ($template->exists && $template->created_by !== $actor->id) {
                throw new AuthorizationException;
            }

            $before = $template->exists ? $template->only(['id', 'name', 'revision']) : [];
            $scope = $this->capture($option, $descriptions);
            $template->forceFill([
                'location_id' => $locked->location_id,
                'price_book_id' => $locked->price_book_id,
                'estimate_type' => $locked->estimate_type,
                'name' => $name,
                'scope' => $scope,
                'revision' => $template->exists ? $template->revision + 1 : 1,
                'created_by' => $actor->id,
            ]);

            $template->lockCatalog();
            try {
                $template->save();
            } catch (UniqueConstraintViolationException) {
                throw ValidationException::withMessages(['templateName' => __('This name is already in use. Choose another name or update your existing template.')]);
            }

            $this->audit->handle(AuditAction::LeadEstimateTemplateSaved, $lead, actor: $actor,
                before: $before, after: $template->only(['id', 'name', 'revision']) + [
                    'estimate' => $locked->id, 'option' => $optionId,
                    'areas' => count($scope['areas']), 'line_items' => count($scope['items']),
                ], location: $locked->location);

            return $template;
        });
    }

    /**
     * Store only the reusable work. Never carry a customer, agreement, notes,
     * internal prices, hourly overrides, payment terms or previous approvals.
     *
     * @param  array<mixed>  $descriptions
     * @return array{areas: list<array<string, mixed>>, items: list<array<string, mixed>>, closets_out: bool}
     */
    private function capture(EstimateOption $option, array $descriptions): array
    {
        $areas = $items = [];
        foreach ($option->areas as $area) {
            if ($area->scope_status === 'archived') {
                continue;
            }

            $surfaces = [];
            foreach ($area->surfaces as $surface) {
                if ($surface->scope_status === 'archived') {
                    continue;
                }
                if ($surface->production_rate_id === null || ($surface->paint !== null && $surface->paint_product_id === null)) {
                    throw ValidationException::withMessages(['template' => __('Replace the missing rate or product before saving this template.')]);
                }

                $details = [];
                foreach (['area_description', 'substrate_description'] as $field) {
                    if (in_array($surface->scopeKey().':'.$field, $descriptions, true) && filled($surface->rate['details'][$field] ?? null)) {
                        $details[$field] = $surface->rate['details'][$field];
                    }
                }

                $surfaces[] = $surface->only(['production_rate_id', 'paint_product_id', 'coats', 'quantity', 'prep_hours'])
                    + [
                        'scope_status' => $this->status($surface->scope_status),
                        'details' => $details,
                        'visibility' => $surface->visibility(),
                        'additional_products' => array_map(
                            fn (array $row): array => ['paint_product_id' => $row['paint_product_id']],
                            array_slice($surface->productRows(), 1),
                        ),
                    ];
            }
            $areas[] = $area->only(['area_template_id', 'name', 'shape', 'width', 'length', 'height', 'is_closet'])
                + ['scope_status' => $this->status($area->scope_status), 'surfaces' => $surfaces,
                    'description' => in_array($area->scopeKey(), $descriptions, true) ? $area->description : null];
        }

        foreach ($option->lineItems as $item) {
            if ($item->scope_status === 'archived') {
                continue;
            }
            $items[] = $item->only(['line_item_template_id', 'name', 'is_closet', 'hidden_on_work_order', 'pricing',
                'hours', 'price_cents', 'quantity', 'hours_each', 'price_each_cents'])
                + ['scope_status' => $this->status($item->scope_status),
                    'materials' => array_map(fn (array $material): array => [
                        'paint_product_id' => $material['paint_product_id'], 'quantity' => $material['quantity'],
                    ], $item->materials ?? []),
                    'description' => in_array($item->scopeKey(), $descriptions, true) ? $item->description : null];
        }

        if ($areas === [] && $items === []) {
            throw ValidationException::withMessages(['template' => __('Add an area or line item before saving a template.')]);
        }

        return ['areas' => $areas, 'items' => $items, 'closets_out' => $option->closets_out];
    }

    private function status(string $status): string
    {
        return $status === 'added' ? 'optional' : $status;
    }
}
