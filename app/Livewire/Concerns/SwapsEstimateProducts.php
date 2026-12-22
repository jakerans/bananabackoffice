<?php

namespace App\Livewire\Concerns;

use App\Actions\Estimates\SwapEstimateProducts;
use App\Models\Estimate;
use App\Models\EstimateOption;
use App\Models\PaintProduct;
use App\Support\Money;
use App\Support\Pricing\EstimateEditor;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * @property-read Estimate $estimate
 * @property-read EstimateOption $option
 * @property-read Collection<int, PaintProduct> $paints
 *
 * @phpstan-import-type Source from SwapEstimateProducts
 */
trait SwapsEstimateProducts
{
    /**
     * @var array{option: int, version: string, selection: list<string>|null, sources: array<int, Source>, products: array<int, array{label: string, version: string}>}|null
     */
    #[Locked]
    public ?array $swapReview = null;

    /** @var list<int|null> */
    #[Locked]
    public array $swapSources = [null];

    /** @var list<string> */
    public array $swapReplacements = [''];

    public function openProductSwap(bool $selectedOnly = false): void
    {
        $this->authorize('update', $this->estimate);
        $this->resetValidation();
        $selection = null;
        if ($selectedOnly) {
            $this->validate(['selectedWork' => ['required', 'array', 'list'], 'selectedWork.*' => ['string', 'distinct:strict']]);
            $selection = $this->selectedWork;
            $visible = collect(EstimateEditor::sections($this->option, $this->priced, $this->bySubstrate))
                ->except('archived')->flatten(2)->map(fn (array $row) => $row['part']->scopeKey())->all();
            if ($this->reviewedScope !== $this->option->scopeVersion() || array_diff($selection, $visible)) {
                throw ValidationException::withMessages(['selection' => __('The selected work changed. Review your selection and try again.')]);
            }
        }
        $sources = SwapEstimateProducts::sources($this->option, $selection);
        if ($selectedOnly && $sources === []) {
            throw ValidationException::withMessages(['selection' => __('The selected work has no products to swap.')]);
        }
        if ($sources === []) {
            throw ValidationException::withMessages(['productSwap' => __('Add a product to a surface or line item first.')]);
        }

        $products = [];
        foreach ($this->paints as $paint) {
            $products[$paint->id] = [
                'label' => $paint->name.' · '.Money::format($paint->price_cents).'/'.$paint->unit_label,
                'version' => SwapEstimateProducts::productVersion($paint),
            ];
        }

        $this->swapReview = [
            'option' => $this->option->id,
            'version' => $this->option->scopeVersion(),
            'selection' => $selection,
            'sources' => $sources,
            'products' => $products,
        ];
        $this->reset('swapSources', 'swapReplacements');
        Flux::modal('estimate-swap')->show();
    }

    public function chooseSwapSource(int $index, string $value): void
    {
        $this->authorize('update', $this->estimate);
        abort_unless($this->swapReview !== null && array_key_exists($index, $this->swapSources)
            && array_key_exists($index, $this->swapReplacements), 404);
        $id = $value === '' ? null : (int) $value;
        abort_if($id !== null && ! isset($this->swapReview['sources'][$id]), 404);
        if ($id !== null && in_array($id, $this->swapSources, true) && $this->swapSources[$index] !== $id) {
            throw ValidationException::withMessages(['productSwap' => __('Select each original product only once.')]);
        }

        $this->resetValidation();
        $this->swapSources[$index] = $id;
        $this->swapReplacements[$index] = '';
    }

    public function addProductSwap(): void
    {
        $this->authorize('update', $this->estimate);
        abort_unless($this->swapReview !== null && count($this->swapSources) < count($this->swapReview['sources']), 404);
        $this->swapSources[] = null;
        $this->swapReplacements[] = '';
    }

    public function removeProductSwap(int $index): void
    {
        $this->authorize('update', $this->estimate);
        abort_unless(count($this->swapSources) > 1 && array_key_exists($index, $this->swapSources), 404);
        $this->resetValidation();
        array_splice($this->swapSources, $index, 1);
        array_splice($this->swapReplacements, $index, 1);
    }

    public function closeProductSwap(): void
    {
        $this->reset('swapReview', 'swapSources', 'swapReplacements');
    }

    public function swapProducts(SwapEstimateProducts $swap): void
    {
        $this->authorize('update', $this->estimate);
        $review = $this->swapReview;
        if ($review === null || $review['option'] !== $this->option->id) {
            throw ValidationException::withMessages(['productSwap' => __('Open Swap Products again to review this estimate.')]);
        }

        $this->resetValidation();
        $swaps = [];
        foreach ($this->swapSources as $index => $sourceId) {
            $value = $this->swapReplacements[$index] ?? null;
            $product = is_string($value) ? ($review['products'][$value] ?? null) : null;
            if ($sourceId === null || $product === null || $sourceId === (int) $value) {
                throw ValidationException::withMessages(['productSwap' => __('Choose a source and a different active replacement in every row.')]);
            }

            $swaps[$sourceId] = [
                'replacement' => (int) $value,
                'surfaces' => array_keys($review['sources'][$sourceId]['rows']),
                'items' => array_keys($review['sources'][$sourceId]['items']),
                'version' => $product['version'],
            ];
        }

        $count = $swap->handle($this->estimate, $review['option'], $swaps, $review['version'], $this->user(), $review['selection']);

        $this->closeProductSwap();
        $this->changed();
        Flux::modal('estimate-swap')->close();
        Flux::toast(variant: 'success', text: trans_choice('Product swapped on :count item.|Products swapped on :count items.', $count));
    }
}
