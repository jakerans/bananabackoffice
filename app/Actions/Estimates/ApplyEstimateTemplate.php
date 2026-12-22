<?php

namespace App\Actions\Estimates;

use App\Actions\Audit\RecordAuditEvent;
use App\Enums\AuditAction;
use App\Enums\LineItemPricing;
use App\Models\Estimate;
use App\Models\EstimateLineItem;
use App\Models\EstimateTemplate;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ApplyEstimateTemplate
{
    public function __construct(
        private ChangeEstimate $change,
        private SaveEstimateArea $areas,
        private SaveEstimateSurface $surfaces,
        private RecordAuditEvent $audit,
    ) {}

    public function handle(Estimate $estimate, int $optionId, string $scopeVersion, string $selection, User $actor): void
    {
        $this->change->handle($estimate, $actor, function (Estimate $locked) use ($optionId, $scopeVersion, $selection, $actor): void {
            Gate::forUser($actor)->authorize('update', $locked);
            $option = $locked->options()->whereKey($optionId)->lockForUpdate()->first() ?? throw new AuthorizationException;
            $option->setRelation('estimate', $locked);
            if ($option->scopeVersion() !== $scopeVersion) {
                throw ValidationException::withMessages(['template' => __('The estimate changed. Review the latest work before replacing it.')]);
            }

            $template = EstimateTemplate::lockSelection($locked, $selection);
            $catalog = $template->lockCatalog();
            $scope = $template->scope;

            $before = [
                'template' => $option->estimate_template_id,
                'areas' => $option->areas()->where('scope_status', '!=', 'archived')->update(['scope_status' => 'archived']),
                'line_items' => $option->lineItems()->where('scope_status', '!=', 'archived')->update(['scope_status' => 'archived']),
            ];

            try {
                foreach ($scope['areas'] as $input) {
                    $area = $this->areas->prepare($locked, $option, null, $input);
                    $area->save();
                    foreach ($input['surfaces'] as $surface) {
                        $this->surfaces->prepare($locked, $area, null, $surface, $actor)->save();
                    }
                }
            } catch (ValidationException $exception) {
                throw ValidationException::withMessages(['template' => __('Update the template before applying it. :error', ['error' => $exception->getMessage()])]);
            }

            $position = (int) $option->lineItems()->max('sort_order');
            foreach ($scope['items'] as $item) {
                $line = $catalog['lines'][$item['line_item_template_id']] ?? null;
                $values = Arr::only($item, ['line_item_template_id', 'name', 'description', 'scope_status', 'is_closet', 'hidden_on_work_order',
                    'pricing', 'hours', 'price_cents', 'quantity', 'hours_each', 'price_each_cents']);
                if ($line !== null && $item['pricing'] === LineItemPricing::Hours->value) {
                    $values['hourly_rate_cents'] = $line->hourly_rate_cents;
                } elseif ($line !== null && $item['pricing'] === LineItemPricing::Price->value) {
                    $values['price_cents'] = $line->price_cents ?? $item['price_cents'];
                }

                if (! empty($item['materials'])) {
                    $values['materials'] = array_map(fn (array $material): array => EstimateLineItem::materialSnapshot(
                        $catalog['products'][$material['paint_product_id']], $material['quantity'],
                    ), $item['materials']);
                }

                (new EstimateLineItem)->forceFill($values + [
                    'estimate_option_id' => $optionId,
                    'sort_order' => ++$position,
                ])->save();
            }

            $option->forceFill([
                'estimate_template_id' => $template->id,
                'quickbooks_synced_at' => null,
                'closets_out' => $scope['closets_out'] ?? false,
            ])->save();

            $this->audit->handle(AuditAction::LeadEstimateTemplateApplied, $locked->lead, actor: $actor,
                before: $before, after: [
                    'estimate' => $locked->id, 'option' => $optionId,
                    'template' => $template->id, 'revision' => $template->revision, 'name' => $template->name,
                    'areas' => count($scope['areas']), 'line_items' => count($scope['items']),
                ], location: $locked->location);
        });
    }
}
