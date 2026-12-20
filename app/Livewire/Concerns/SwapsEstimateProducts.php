<?php

namespace App\Livewire\Concerns;

use App\Actions\Estimates\SwapEstimateProducts;
use App\Models\Estimate;
use App\Models\EstimateOption;
use App\Models\PaintProduct;
use App\Support\Money;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * @property-read Estimate $estimate
 * @property-read EstimateOption $option
 * @property-read Collection<int, PaintProduct> $paints
 */
trait SwapsEstimateProducts
{
    /**
     * @var array{option: int, version: string, sources: array<int, array{name: string, rows: array<int, string>}>, products: array<int, array{label: string, version: string}>}|null
     */
    #[Locked]
    public ?array $swapReview = null;

    #[Locked]
    public ?int $swapSource = null;

    public string $swapReplacement = '';

    public function openProductSwap(): void
    {
        $this->authorize('update', $this->estimate);
        $this->resetValidation();
        $sources = SwapEstimateProducts::sources($this->option);
        if ($sources === []) {
            throw ValidationException::withMessages(['productSwap' => __('Add a product to a surface first.')]);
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
            'sources' => $sources,
            'products' => $products,
        ];
        $this->swapSource = array_key_first($sources);
        $this->swapReplacement = '';
        Flux::modal('estimate-swap')->show();
    }

    public function chooseSwapSource(int $productId): void
    {
        $this->authorize('update', $this->estimate);
        abort_unless(isset($this->swapReview['sources'][$productId]), 404);
        $this->resetValidation();
        $this->swapSource = $productId;
        $this->swapReplacement = '';
    }

    public function closeProductSwap(): void
    {
        $this->reset('swapReview', 'swapSource', 'swapReplacement');
    }

    public function swapProducts(SwapEstimateProducts $swap): void
    {
        $this->authorize('update', $this->estimate);
        $review = $this->swapReview;
        $sourceId = $this->swapSource;
        if ($review === null || $sourceId === null || $review['option'] !== $this->option->id) {
            throw ValidationException::withMessages(['productSwap' => __('Open Swap Products again to review this estimate.')]);
        }

        $replacement = $review['products'][$this->swapReplacement] ?? null;
        if ($replacement === null || $sourceId === (int) $this->swapReplacement) {
            throw ValidationException::withMessages(['swapReplacement' => __('Choose a different active product for this estimate.')]);
        }

        $count = $swap->handle(
            $this->estimate, $review['option'], $sourceId, (int) $this->swapReplacement,
            array_keys($review['sources'][$sourceId]['rows']), $review['version'], $replacement['version'], $this->user(),
        );

        $this->closeProductSwap();
        $this->changed();
        Flux::modal('estimate-swap')->close();
        Flux::toast(variant: 'success', text: trans_choice('Product swapped on :count surface.|Product swapped on :count surfaces.', $count));
    }
}
