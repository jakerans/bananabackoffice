<?php

use App\Actions\Estimates\ChangeEstimateClosets;
use App\Actions\Estimates\ChangeEstimateScope;
use App\Actions\Estimates\ChangeEstimateDeposit;
use App\Actions\Estimates\ChangeEstimateDiscounts;
use App\Actions\Estimates\ChangeEstimateHourlyRate;
use App\Actions\Estimates\RemoveFromEstimate;
use App\Actions\Estimates\RepriceEstimate;
use App\Actions\Estimates\SaveEstimateArea;
use App\Actions\Estimates\SaveEstimateLineItem;
use App\Actions\Estimates\SaveEstimateOption;
use App\Actions\Estimates\SaveEstimateSurface;
use App\Actions\Estimates\SaveHomeownerPresentation;
use App\Actions\QuickBooks\SyncEstimateToQuickBooks;
use App\Enums\AreaShape;
use App\Enums\EstimateType;
use App\Enums\LineItemPricing;
use App\Enums\ProposalResult;
use App\Enums\RateCalculation;
use App\Enums\RateMeasure;
use App\Models\AreaTemplate;
use App\Models\Discount;
use App\Models\Estimate;
use App\Models\EstimateArea;
use App\Models\EstimateLineItem;
use App\Models\EstimateOption;
use App\Models\EstimateSurface;
use App\Models\Lead;
use App\Models\LineItemTemplate;
use App\Models\PaintProduct;
use App\Models\ProductionRate;
use App\Models\RateCategory;
use App\Models\TaxRate;
use App\Models\User;
use App\Support\Money;
use App\Support\Pricing\Decimal;
use App\Support\Pricing\EstimatePricing;
use App\Support\Pricing\PricedEstimate;
use App\Support\QuickBooks\QuickBooksUnavailable;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/** The estimate, optional work and crew draft share one priced scope. */
return new #[Title('Estimate')] class extends Component {
    use \App\Livewire\Concerns\PreparesEstimateWorkOrder;
    use \App\Livewire\Concerns\StartsFromEstimateTemplate;
    use \App\Livewire\Concerns\SwapsEstimateProducts;

    #[Url(as: 'view', except: 'estimate')]
    public string $tab = 'estimate';

    public bool $bySubstrate = false;

    #[Locked]
    public bool $addingOption = false;

    #[Locked]
    public string $reviewedScope;

    /** @var list<string> */
    public array $selectedWork = [];

    private const array NO_AREA = ['id' => null, 'area_template_id' => '', 'name' => '', 'shape' => 'room', 'width' => '', 'length' => '', 'height' => '', 'is_closet' => false];

    private const array NO_SURFACE = ['id' => null, 'area_id' => null, 'category_id' => '', 'production_rate_id' => '', 'coats' => '1', 'quantity' => '', 'paint_product_id' => '', 'prep_hours' => '', 'also_area_ids' => []];

    private const array NO_LINE_ITEM = ['id' => null, 'line_item_template_id' => '', 'name' => '', 'description' => '', 'pricing' => 'hours', 'hours' => '', 'price' => '', 'hourly_rate' => '', 'quantity' => '', 'hours_each' => '', 'price_each' => '', 'is_closet' => false];

    #[Locked]
    public int $leadId;

    #[Locked]
    public int $estimateId;

    /** The option being built. */
    #[Url(as: 'option')]
    public ?int $optionId = null;

    /** @var array<string, mixed> */
    public array $areaForm = self::NO_AREA;

    /** @var array<string, mixed> */
    public array $surfaceForm = self::NO_SURFACE;

    /** @var array<string, mixed> */
    public array $lineItemForm = self::NO_LINE_ITEM;

    /** @var array{name: string, description: string} */
    public array $optionForm = ['name' => '', 'description' => ''];

    /** @var array<string, mixed> The text and public reference the rep chooses to share with the homeowner. */
    public array $presentationForm = [];

    /** @var list<int|string> */
    public array $discountIds = [];

    public string $taxRateId = '';

    /** How the deposit is set, and its percent or dollars (slice 38, step 38c). */
    public string $depositKind = ChangeEstimateDeposit::POLICY;

    public string $depositValue = '';

    public string $hourlyRate = '';

    /** @var array{kind: string, id: int}|null What the open remove dialog is about. */
    #[Locked]
    public ?array $removing = null;

    /** @var array{rate: int|null, others: array<int, int>}|null */
    #[Locked]
    public ?array $reviewedWork = null;

    /** Removing a piece of work: from every room of the option that has it (slice 40). */
    public bool $removeEverywhere = false;

    #[Locked]
    public ?int $visitId = null;

    public function mount(Lead $lead, Estimate $estimate): void
    {
        $this->visitId = \App\Support\Sales\VisitContext::fromEstimateQuery($lead, $estimate);
        $this->leadId = $lead->id;
        $this->estimateId = $estimate->id;

        if ($this->optionId === null || ! $estimate->options()->whereKey($this->optionId)->exists()) {
            $this->optionId = $estimate->options()->value('id');
        }

        $this->fillTerms();
        $this->startFromTemplate();
    }

    public function dehydrate(): void
    {
        $this->reviewedScope = $this->option->scopeVersion();
    }

    public function moveWork(string $status, ?string $key = null): void
    {
        $this->resetValidation();
        app(ChangeEstimateScope::class)->move(
            $this->estimate, $this->option, $key === null ? $this->selectedWork : [$key], $status, $this->user(), $this->reviewedScope,
        );
        $this->changed();
    }

    public function duplicateWork(string $key): void
    {
        $this->resetValidation();
        app(\App\Actions\Estimates\DuplicateEstimatePart::class)->handle(
            $this->estimate, $this->option, $key, $this->user(), $this->reviewedScope,
        );
        $this->changed();
    }

    public function updatedTab(): void
    {
        $this->selectedWork = [];
    }

    public function updatedBySubstrate(): void
    {
        $this->selectedWork = [];
    }

    public function hydrate(): void
    {
        $this->authorize('view', $this->estimate);
        if ($this->visitId !== null) {
            abort_unless(\App\Support\Sales\VisitContext::estimateVisit($this->estimate->lead, $this->estimate, $this->visitId) === $this->visitId, 404);
        }
    }

    /**
     * Any answer that changes clears the refusals, so one put right is not left looking wrong.
     */
    public function updated(): void
    {
        $this->resetValidation();
    }

    #[Computed]
    public function estimate(): Estimate
    {
        return Estimate::query()->with(['lead.location', 'location', 'priceBook.location', 'discounts', 'proposal.option', 'proposal.agreement'])->where('lead_id', $this->leadId)->findOrFail($this->estimateId);
    }

    /**
     * @return Collection<int, EstimateOption>
     */
    #[Computed]
    public function options(): Collection
    {
        return $this->estimate->options()->get();
    }

    #[Computed]
    public function option(): EstimateOption
    {
        return $this->options->firstWhere('id', $this->optionId) ?? $this->options->firstOrFail();
    }

    #[Computed]
    public function priced(): PricedEstimate
    {
        $option = $this->option->loadMissing(['areas.surfaces', 'lineItems']);
        $option->setRelation('estimate', $this->estimate);

        return app(EstimatePricing::class)->price($this->estimate, $option);
    }

    #[Computed]
    public function editable(): bool
    {
        return Gate::allows('update', $this->estimate);
    }

    #[Computed]
    public function rateEditable(): bool
    {
        return Gate::allows('changeHourlyRate', $this->estimate);
    }

    /**
     * The rate categories offered for this estimate's type, with their rates.
     *
     * @return Collection<int, RateCategory>
     */
    #[Computed]
    public function categories(): Collection
    {
        $type = $this->estimate->estimate_type->value;

        return RateCategory::query()
            ->where('price_book_id', $this->estimate->price_book_id)
            ->where('is_active', true)
            ->with(['rates' => fn ($query) => $query->where('is_active', true)->orderBy('sort_order')->orderBy('id')])
            ->orderBy('sort_order')->orderBy('id')
            ->get()
            ->filter(fn (RateCategory $category): bool => in_array($type, $category->estimate_types, true))
            ->each(fn (RateCategory $category) => $category->setRelation('rates', $category->rates->filter(fn (ProductionRate $rate): bool => in_array($type, $rate->estimate_types, true))->values()))
            ->filter(fn (RateCategory $category): bool => $category->rates->isNotEmpty())
            ->values();
    }

    #[Computed]
    public function chosenRate(): ?ProductionRate
    {
        $id = (int) ($this->surfaceForm['production_rate_id'] ?? 0);

        return $id === 0 ? null : ProductionRate::query()->where('price_book_id', $this->estimate->price_book_id)->find($id);
    }

    /**
     * @return Collection<int, PaintProduct>
     */
    #[Computed]
    public function paints(): Collection
    {
        return PaintProduct::query()->where('price_book_id', $this->estimate->price_book_id)->where('is_active', true)->orderBy('sort_order')->orderBy('id')->get()
            ->filter(fn (PaintProduct $paint): bool => in_array($this->estimate->estimate_type->value, $paint->estimate_types, true))->values();
    }

    /**
     * @return Collection<int, AreaTemplate>
     */
    #[Computed]
    public function areaTemplates(): Collection
    {
        return AreaTemplate::query()->where('price_book_id', $this->estimate->price_book_id)->where('is_active', true)->orderBy('sort_order')->orderBy('id')->get()
            ->filter(fn (AreaTemplate $template): bool => in_array($this->estimate->estimate_type->value, $template->estimate_types, true))->values();
    }

    /**
     * @return Collection<int, LineItemTemplate>
     */
    #[Computed]
    public function lineItemTemplates(): Collection
    {
        return LineItemTemplate::query()->where('price_book_id', $this->estimate->price_book_id)->where('is_active', true)->orderBy('sort_order')->orderBy('id')->get()
            ->filter(fn (LineItemTemplate $template): bool => in_array($this->estimate->estimate_type->value, $template->estimate_types, true))->values();
    }

    /**
     * The book's offered discounts, and any retired one this estimate was already given (step 35a).
     *
     * @return Collection<int, Discount>
     */
    #[Computed]
    public function bookDiscounts(): Collection
    {
        $given = $this->estimate->discounts->pluck('discount_id')->filter()->all();

        return Discount::query()->where('price_book_id', $this->estimate->price_book_id)
            ->where(fn ($query) => $query->where('is_active', true)->orWhereKey($given))
            ->orderBy('sort_order')->orderBy('id')->get();
    }

    /**
     * The book's offered tax rates, and a retired one this estimate is already charged (step 35a).
     *
     * @return Collection<int, TaxRate>
     */
    #[Computed]
    public function taxRates(): Collection
    {
        return TaxRate::query()->where('price_book_id', $this->estimate->price_book_id)
            ->where(fn ($query) => $query->where('is_active', true)->when($this->estimate->tax_name !== null, fn ($query) => $query->orWhere('name', $this->estimate->tax_name)))
            ->orderBy('sort_order')->orderBy('id')->get();
    }

    public function showOption(int $optionId): void
    {
        $this->optionId = $this->options->firstWhere('id', $optionId)->id ?? $this->optionId;
        unset($this->option, $this->priced);
    }

    /*
     * Options.
     */

    public function editOption(): void
    {
        $this->optionForm = ['name' => $this->option->name, 'description' => (string) $this->option->description];
        Flux::modal('estimate-option')->show();
    }

    public function saveOption(SaveEstimateOption $saveEstimateOption): void
    {
        $this->asForm('optionForm', fn () => $saveEstimateOption->handle($this->estimate, $this->option, $this->optionForm, $this->user()));
        $this->changed();
        Flux::modal('estimate-option')->close();
    }

    public function editPresentation(): void
    {
        $this->authorize('update', $this->estimate);
        $this->resetValidation();
        $this->presentationForm = $this->estimate->homeowner_presentation ?? [];
        $this->presentationForm['approved'] = false;
        Flux::modal('homeowner-presentation')->show();
    }

    public function savePresentation(SaveHomeownerPresentation $savePresentation): void
    {
        $this->asForm('presentationForm', fn () => $savePresentation->handle($this->estimate, $this->presentationForm, $this->user()));
        unset($this->estimate);
        Flux::modal('homeowner-presentation')->close();
        Flux::toast(variant: 'success', text: __('Homeowner presentation saved.'));
    }

    public function chooseItem(bool $optional = false): void
    {
        $this->authorize('update', $this->estimate);
        $this->resetValidation();
        $this->addingOption = $optional;
        Flux::modal('estimate-add-item')->show();
    }

    /*
     * Areas.
     */

    public function newArea(bool $optional = false): void
    {
        Flux::modal('estimate-add-item')->close();
        $this->addingOption = $optional;
        $this->resetValidation();
        $this->areaForm = ['shape' => $this->defaultShape()->value] + self::NO_AREA;
        Flux::modal('estimate-area')->show();
    }

    public function editArea(int $areaId): void
    {
        $this->addingOption = false;
        $area = $this->area($areaId);
        $this->resetValidation();
        $this->areaForm = [
            'id' => $area->id,
            'area_template_id' => (string) $area->area_template_id,
            'name' => $area->name,
            'shape' => $area->shape->value,
            'width' => Decimal::plain($area->width),
            'length' => Decimal::plain($area->length),
            'height' => Decimal::plain($area->height),
            'is_closet' => $area->is_closet,
        ];
        Flux::modal('estimate-area')->show();
    }

    /**
     * Choosing an area template names the area after it.
     */
    public function updatedAreaFormAreaTemplateId(string $value): void
    {
        if ($value === '' && $this->areaForm['id'] === null) {
            $this->areaForm = ['shape' => $this->defaultShape()->value] + self::NO_AREA;

            return;
        }

        $template = $this->areaTemplates->firstWhere('id', (int) $value);

        if ($template !== null) {
            // One named for a closet starts marked as one (slice 40b).
            $this->areaForm['is_closet'] = str_contains(mb_strtolower($template->name), 'closet');
            $this->areaForm['name'] = $template->name;
            $this->areaForm['shape'] = match ($template->side) {
                'exterior' => AreaShape::Surface->value,
                'interior' => AreaShape::Room->value,
                default => $this->areaForm['shape'],
            };
        }
    }

    public function saveAreaAndContinue(SaveEstimateArea $saveEstimateArea): void
    {
        $this->saveArea($saveEstimateArea, true);
    }

    public function saveArea(SaveEstimateArea $saveEstimateArea, bool $continue = false): void
    {
        $area = $this->areaForm['id'] === null ? null : $this->area((int) $this->areaForm['id']);
        $this->areaForm['scope_status'] = $this->addingOption ? 'optional' : 'included';
        $this->asForm('areaForm', function () use ($saveEstimateArea, &$area): void {
            $area = $saveEstimateArea->handle($this->estimate, $this->option, $area, $this->areaForm, $this->user());
        });
        $this->changed();
        Flux::modal('estimate-area')->close();
        if ($continue && $area !== null) {
            $this->newSurface($area->id);
        }
    }

    /*
     * Surfaces.
     */

    public function newSurface(int $areaId, bool $optional = false): void
    {
        Flux::modal('estimate-add-item')->close();
        $this->addingOption = $optional;
        $this->resetValidation();
        $this->surfaceForm = ['area_id' => $this->area($areaId)->id] + self::NO_SURFACE;
        Flux::modal('estimate-surface')->show();
    }

    public function editSurface(int $surfaceId): void
    {
        $this->addingOption = false;
        $surface = $this->surface($surfaceId);
        $rate = $surface->productionRate;

        $this->resetValidation();
        $this->surfaceForm = [
            'id' => $surface->id,
            'area_id' => $surface->estimate_area_id,
            'category_id' => (string) $rate?->rate_category_id,
            'production_rate_id' => (string) $surface->production_rate_id,
            'coats' => (string) $surface->coats,
            'quantity' => Decimal::plain($surface->quantity),
            'paint_product_id' => (string) $surface->paint_product_id,
            'prep_hours' => (string) Decimal::plain($surface->prep_hours),
        ];
        Flux::modal('estimate-surface')->show();
    }

    public function updatedSurfaceFormCategoryId(): void
    {
        $this->surfaceForm['production_rate_id'] = '';
    }

    /**
     * Choosing a rate starts from its default coats, paint and prep.
     */
    public function updatedSurfaceFormProductionRateId(): void
    {
        $rate = $this->chosenRate;

        if ($rate !== null) {
            $this->surfaceForm['coats'] = (string) ($rate->uses_coats ? $rate->default_coats : 1);
            $this->surfaceForm['paint_product_id'] = $rate->calculation === RateCalculation::PricePerUnit ? '' : (string) $rate->paint_product_id;
            $this->surfaceForm['prep_hours'] = (string) Decimal::plain($rate->prep_hours);
        }
    }

    /**
     * Tick every other room of the option, to add the work to all of them at once (slice 40).
     */
    public function alsoEveryArea(): void
    {
        $this->surfaceForm['also_area_ids'] = $this->option->areas
            ->where('scope_status', '!=', 'archived')
            ->when($this->addingOption, fn ($areas) => $areas->where('scope_status', 'included'))
            ->where('id', '!=', (int) $this->surfaceForm['area_id'])
            ->map(fn (EstimateArea $area): string => (string) $area->id)
            ->values()
            ->all();
    }

    public function saveSurface(SaveEstimateSurface $saveEstimateSurface): void
    {
        $area = $this->area((int) $this->surfaceForm['area_id']);
        $surface = $this->surfaceForm['id'] === null ? null : $this->surface((int) $this->surfaceForm['id']);
        // New work can go into other rooms of the same option in one go; each is measured by itself,
        // and a room that already has this work is left as it is (slice 40).
        $also = $surface !== null ? collect() : $this->option->areas
            ->where('scope_status', '!=', 'archived')
            ->when($this->addingOption, fn ($areas) => $areas->where('scope_status', 'included'))
            ->where('id', '!=', $area->id)
            ->whereIn('id', array_map(intval(...), (array) ($this->surfaceForm['also_area_ids'] ?? [])))
            ->reject(fn (EstimateArea $other): bool => $other->surfaces->contains('production_rate_id', (int) $this->surfaceForm['production_rate_id']));

        $this->surfaceForm['scope_status'] = $this->addingOption ? 'optional' : 'included';
        $this->asForm('surfaceForm', fn () => \Illuminate\Support\Facades\DB::transaction(function () use ($saveEstimateSurface, $area, $surface, $also): void {
            $saveEstimateSurface->handle($this->estimate, $area, $surface, $this->surfaceForm, $this->user());

            foreach ($also as $other) {
                $saveEstimateSurface->handle($this->estimate, $this->area($other->id), null, $this->surfaceForm, $this->user());
            }
        }));
        $this->changed();
        Flux::modal('estimate-surface')->close();
    }

    /*
     * Closets (slice 40b; decision 240).
     */

    /**
     * How many rooms and line items of the option are marked as closets.
     */
    #[Computed]
    public function closetCount(): int
    {
        return $this->option->areas->where('is_closet', true)->count() + $this->option->lineItems->where('is_closet', true)->count();
    }

    /**
     * Take the option's closets out of its price, or put them back.
     */
    public function setClosetsOut(bool $out, ChangeEstimateClosets $changeEstimateClosets): void
    {
        $changeEstimateClosets->handle($this->estimate, $this->option, $out, $this->user());
        unset($this->closetCount);
        $this->changed();
        Flux::toast($out ? __('Closets removed from the total. You can put them back.') : __('Closets restored to the estimate.'));
    }

    /*
     * Line items.
     */

    public function newLineItem(bool $optional = false): void
    {
        Flux::modal('estimate-add-item')->close();
        $this->addingOption = $optional;
        $this->resetValidation();
        $this->lineItemForm = self::NO_LINE_ITEM;
        Flux::modal('estimate-line-item')->show();
    }

    public function editLineItem(int $itemId): void
    {
        $this->addingOption = false;
        $item = $this->lineItem($itemId);
        $this->resetValidation();
        $this->lineItemForm = [
            'id' => $item->id,
            'line_item_template_id' => (string) $item->line_item_template_id,
            'name' => $item->name,
            'description' => (string) $item->description,
            'pricing' => $item->pricing->value,
            'hours' => (string) Decimal::plain($item->hours),
            'price' => $item->price_cents === null ? '' : number_format($item->price_cents / 100, 2, '.', ''),
            'hourly_rate' => $item->hourly_rate_cents === null ? '' : number_format($item->hourly_rate_cents / 100, 2, '.', ''),
            'quantity' => (string) Decimal::plain($item->quantity),
            'hours_each' => (string) Decimal::plain($item->hours_each),
            'price_each' => $item->price_each_cents === null ? '' : number_format($item->price_each_cents / 100, 2, '.', ''),
            'is_closet' => $item->is_closet,
        ];
        Flux::modal('estimate-line-item')->show();
    }

    /**
     * Choosing a line item template fills in its name, words and price.
     */
    public function updatedLineItemFormLineItemTemplateId(string $value): void
    {
        if ($value === '' && $this->lineItemForm['id'] === null) {
            $this->lineItemForm = self::NO_LINE_ITEM;

            return;
        }

        $template = $this->lineItemTemplates->firstWhere('id', (int) $value);

        if ($template === null) {
            return;
        }

        $this->lineItemForm['name'] = $template->name;
        $this->lineItemForm['description'] = $template->plainDescription();
        $this->lineItemForm['is_closet'] = str_contains(mb_strtolower($template->name), 'closet');

        if ($template->hours !== null && (float) $template->hours > 0) {
            $this->lineItemForm['pricing'] = LineItemPricing::Hours->value;
            $this->lineItemForm['hours'] = (string) Decimal::plain($template->hours);
            $this->lineItemForm['hourly_rate'] = $template->hourly_rate_cents === null ? '' : number_format($template->hourly_rate_cents / 100, 2, '.', '');
        } else {
            $this->lineItemForm['pricing'] = LineItemPricing::Price->value;
            $this->lineItemForm['price'] = number_format(($template->price_cents ?? 0) / 100, 2, '.', '');
        }
    }

    public function saveLineItem(SaveEstimateLineItem $saveEstimateLineItem): void
    {
        $item = $this->lineItemForm['id'] === null ? null : $this->lineItem((int) $this->lineItemForm['id']);
        $this->lineItemForm['scope_status'] = $this->addingOption ? 'optional' : 'included';
        $this->asForm('lineItemForm', fn () => $saveEstimateLineItem->handle($this->estimate, $this->option, $item, $this->lineItemForm, $this->user()));
        $this->changed();
        Flux::modal('estimate-line-item')->close();
    }

    /*
     * Removing, after a styled confirmation.
     */

    public function confirmRemove(string $kind, int $id): void
    {
        $this->authorize('update', $this->estimate);
        $part = $this->part($kind, $id);
        $this->resetValidation('option');
        $this->removing = ['kind' => $kind, 'id' => $id];
        $this->reviewedWork = $part instanceof EstimateSurface
            ? ['rate' => $part->production_rate_id, 'others' => RemoveFromEstimate::sameWorkElsewhere($part)->modelKeys()]
            : null;
        $this->removeEverywhere = false;
        Flux::modal('estimate-remove')->show();
    }

    public function remove(RemoveFromEstimate $removeFromEstimate): void
    {
        if ($this->removing === null) {
            return;
        }

        // Resolved again on confirmation, and authorized by the action.
        $part = $this->part($this->removing['kind'], $this->removing['id']);

        $removeFromEstimate->handle($this->estimate, $part, $this->user(), $this->reviewedWork, $this->removeEverywhere);

        if ($part instanceof EstimateOption) {
            // Its QuickBooks estimate goes with it (slice 38).
            app(SyncEstimateToQuickBooks::class)->forget($part);
            $this->optionId = $this->estimate->options()->value('id');
        }

        $this->removing = null;
        $this->reviewedWork = null;
        $this->removeEverywhere = false;
        unset($this->removingElsewhere);
        $this->changed();
        Flux::modal('estimate-remove')->close();
    }

    /**
     * In how many other rooms the work being removed is too.
     */
    #[Computed]
    public function removingElsewhere(): int
    {
        return count($this->reviewedWork['others'] ?? []);
    }

    #[Computed]
    public function removingName(): string
    {
        if ($this->removing === null) {
            return '';
        }

        $part = $this->part($this->removing['kind'], $this->removing['id']);

        return match (true) {
            $part instanceof EstimateSurface => $part->rateSnapshot()->customerName(),
            default => $part->name,
        };
    }

    /*
     * Discounts, tax, hourly rate and repricing.
     */

    public function saveDiscounts(ChangeEstimateDiscounts $changeEstimateDiscounts): void
    {
        $changeEstimateDiscounts->handle($this->estimate, $this->discountIds, $this->taxRateId === '' ? null : $this->taxRateId, $this->user());
        $this->changed();
        Flux::toast(__('Discounts and tax saved.'));
    }

    /**
     * Whether this estimate's tax comes from its Location's QuickBooks company (slice 38, step 38b).
     */
    #[Computed]
    public function usesQuickBooksTax(): bool
    {
        return SyncEstimateToQuickBooks::isAvailableFor($this->estimate);
    }

    /**
     * Send the options to QuickBooks and bring back the tax it works out from the job's address.
     */
    public function fetchTax(SyncEstimateToQuickBooks $syncEstimateToQuickBooks): void
    {
        $this->resetValidation();

        try {
            $syncEstimateToQuickBooks->handle($this->estimate, $this->user());
        } catch (QuickBooksUnavailable $unavailable) {
            $this->addError('quickBooksTax', $unavailable->getMessage());

            return;
        }

        $this->changed(fetchTax: false);
        Flux::toast(variant: 'success', text: __('Tax from QuickBooks: :percent%.', ['percent' => Decimal::plain($this->estimate->tax_percent ?? '0')]));
    }

    public function saveDeposit(ChangeEstimateDeposit $changeEstimateDeposit): void
    {
        $changeEstimateDeposit->handle($this->estimate, $this->depositKind, $this->depositValue, $this->user());
        $this->changed();
        Flux::toast(__('Deposit saved.'));
    }

    public function saveHourlyRate(ChangeEstimateHourlyRate $changeEstimateHourlyRate): void
    {
        $changeEstimateHourlyRate->handle($this->estimate, $this->hourlyRate, $this->user());
        $this->changed();
        Flux::toast(__('Hourly rate saved.'));
    }

    public function openReprice(): void
    {
        $this->authorize('update', $this->estimate);
        $this->resetValidation('reprice');
        Flux::modal('estimate-reprice')->show();
    }

    public function reprice(RepriceEstimate $repriceEstimate): void
    {
        $result = $repriceEstimate->handle($this->estimate, $this->user());
        $this->changed();
        Flux::modal('estimate-reprice')->close();

        Flux::toast($result['kept'] === 0
            ? trans_choice('{0} Repriced. Nothing had changed.|{1} Repriced. One price changed.|[2,*] Repriced. :count prices changed.', $result['changed'])
            : __('Repriced. :changed changed; :kept no longer in the price book, kept as they were.', ['changed' => $result['changed'], 'kept' => $result['kept']]));
    }

    private function fillTerms(): void
    {
        $estimate = $this->estimate;
        $this->discountIds = array_values($estimate->discounts->pluck('discount_id')->filter()->map(fn (int $id): string => (string) $id)->all());
        $this->taxRateId = (string) (TaxRate::query()->where('price_book_id', $estimate->price_book_id)->where('name', $estimate->tax_name)->value('id') ?? '');
        $this->hourlyRate = number_format($estimate->hourly_rate_cents / 100, 2, '.', '');
        [$this->depositKind, $this->depositValue] = match (true) {
            $estimate->deposit_flat_cents === 0 => [ChangeEstimateDeposit::NONE, ''],
            $estimate->deposit_flat_cents !== null => [ChangeEstimateDeposit::FLAT, number_format($estimate->deposit_flat_cents / 100, 2, '.', '')],
            $estimate->deposit_percent !== null => [ChangeEstimateDeposit::PERCENT, (string) $estimate->deposit_percent],
            default => [ChangeEstimateDeposit::POLICY, ''],
        };
    }

    /**
     * Forget what was read, so the page shows the estimate as it is now.
     */
    private function changed(bool $fetchTax = true): void
    {
        $this->selectedWork = [];
        unset($this->estimate, $this->options, $this->option, $this->priced, $this->removingName, $this->draftWorkOrder, $this->closetCount);

        // The first time there is something priced, its tax rate is fetched from QuickBooks by itself;
        // after that the rate is kept and every change is priced with it at once (slice 38, step 38b).
        if ($fetchTax && $this->usesQuickBooksTax && ! $this->estimate->taxIsFromQuickBooks() && ! $this->estimate->isSettled()) {
            try {
                app(SyncEstimateToQuickBooks::class)->handle($this->estimate, $this->user());
                unset($this->estimate, $this->options, $this->option, $this->priced);
            } catch (QuickBooksUnavailable) {
                // Nothing priced yet, no address, or QuickBooks not answering: asked for again with the button.
            }
        }

        $this->fillTerms();
    }

    private function defaultShape(): AreaShape
    {
        return $this->estimate->estimate_type === EstimateType::ResidentialExterior ? AreaShape::Surface : AreaShape::Room;
    }

    /**
     * Save through an action, with each refusal shown under its field in the open form.
     */
    private function asForm(string $form, Closure $save): void
    {
        $this->resetValidation();

        try {
            $save();
        } catch (ValidationException $refused) {
            $messages = [];
            foreach ($refused->errors() as $field => $errors) {
                $messages[$form.'.'.$field] = $errors;
            }

            throw ValidationException::withMessages($messages);
        }
    }

    private function area(int $id): EstimateArea
    {
        return EstimateArea::query()->whereKey($id)->whereHas('option', fn ($query) => $query->where('estimate_id', $this->estimateId))->firstOrFail();
    }

    private function surface(int $id): EstimateSurface
    {
        return EstimateSurface::query()->with('productionRate')->whereKey($id)->whereHas('area.option', fn ($query) => $query->where('estimate_id', $this->estimateId))->firstOrFail();
    }

    private function lineItem(int $id): EstimateLineItem
    {
        return EstimateLineItem::query()->whereKey($id)->whereHas('option', fn ($query) => $query->where('estimate_id', $this->estimateId))->firstOrFail();
    }

    private function part(string $kind, int $id): EstimateOption|EstimateArea|EstimateSurface|EstimateLineItem
    {
        return match ($kind) {
            'option' => EstimateOption::query()->where('estimate_id', $this->estimateId)->findOrFail($id),
            'area' => $this->area($id),
            'surface' => $this->surface($id),
            'line-item' => $this->lineItem($id),
            default => abort(404),
        };
    }

    private function user(): User
    {
        /** @var User */
        return Auth::user();
    }
}; ?>

<div x-data="{ details: false }" class="min-w-0 text-sm text-slate-700 [overflow-wrap:anywhere]" data-test="estimate-page">
    @php
        $estimate = $this->estimate;
        $priced = $this->priced;
        $editable = $this->editable;
        $customer = $estimate->lead->displayName() ?? __('Lead #:id', ['id' => $leadId]);
        $title = $this->option->name === 'Option 1' ? $customer : $this->option->name;
        $status = $estimate->proposal?->result->label() ?? __('Draft');
        $preview = route('leads.estimate.present', [$leadId, $estimateId, 'appointment' => $visitId]);
        $sections = \App\Support\Pricing\EstimateEditor::sections($this->option, $priced, $bySubstrate);
    @endphp
    <header class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 bg-white px-4 py-3 sm:px-6">
        <div class="flex flex-wrap items-center gap-2">
            <h1 class="text-2xl font-semibold tracking-tight text-slate-800">{{ $title }}</h1>
            @if ($editable)
                <flux:button icon="pencil-square" size="xs" variant="ghost" wire:click="editOption" aria-label="{{ __('Edit name and description') }}" data-test="edit-option" />
            @endif
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <button type="button" x-on:click="details = !details" x-bind:aria-expanded="details" aria-controls="estimate-details" data-test="toggle-details"
                class="inline-flex items-center gap-2 rounded-lg border border-slate-200 px-3 py-1.5 font-medium hover:bg-slate-50 xl:hidden">
                {{ __('Details') }}<flux:icon.chevron-down variant="micro" x-bind:class="details && 'rotate-180'" />
            </button>
            @if ($editable)
                <span class="text-xs text-slate-500" role="status">
                    <span wire:loading.remove wire:dirty.remove>{{ __('Saved') }}</span>
                    <span wire:loading style="display: none">{{ __('Working…') }}</span>
                </span>
            @endif
            @if ($priced->totalCents > 0 || $priced->optionalCents > 0 || ! $editable)
                <flux:button size="sm" :href="$preview" wire:navigate data-test="present" class="bg-slate-800! text-white!">{{ __('Preview/Accept') }}</flux:button>
            @endif
            @if ($editable)
                <flux:dropdown position="bottom" align="end">
                    <flux:button size="sm" icon="ellipsis-horizontal" :aria-label="__('Estimate actions')" />
                    <flux:menu>
                        <flux:menu.item :href="$preview" wire:navigate>{{ __('Preview/Accept') }}</flux:menu.item>
                        <flux:menu.item wire:click="editOption">{{ __('Estimate name and description') }}</flux:menu.item>
                        <flux:menu.item wire:click="editPresentation">{{ __('Prepare presentation') }}</flux:menu.item>
                        <flux:menu.item wire:click="openReprice" data-test="reprice">{{ __('Reprice with today\'s prices') }}</flux:menu.item>
                    </flux:menu>
                </flux:dropdown>
            @endif
        </div>
    </header>

    <div class="mx-auto max-w-[1520px] p-3 sm:p-5 xl:p-7">
        <div class="grid min-w-0 items-start gap-5 xl:grid-cols-[minmax(0,1fr)_17rem] 2xl:grid-cols-[minmax(0,1fr)_20rem]">
            <div class="min-w-0 space-y-4">
                {{-- Once sold or lost it is kept as it was (step 31e; decision 207). --}}
                @if ($estimate->isSettled())
                    <flux:callout icon="lock-closed" data-test="estimate-settled">
                        <flux:callout.heading>
                            {{ $estimate->proposal->result === ProposalResult::Sold
                                ? __('Sold: :option, :price. It can no longer be changed.', ['option' => $estimate->proposal->option?->name ?? __('an option'), 'price' => $estimate->proposal->soldFor()])
                                : __('Lost. It can no longer be changed unless a manager corrects the result.') }}
                        </flux:callout.heading>
                        @if ($estimate->proposal->result === ProposalResult::Sold && $estimate->proposal->agreement !== null)
                            <x-slot name="actions">
                                <flux:button size="sm" :href="route('leads.agreement', [$estimate->lead_id, $estimate->proposal->agreement])" wire:navigate data-test="estimate-agreement-link">{{ __('Signed agreement') }}</flux:button>
                            </x-slot>
                        @endif
                    </flux:callout>
                @elseif ($estimate->proposal !== null)
                    <flux:text class="text-sm" data-test="estimate-presented">{{ __('Presented, and pending. Its price on the lead follows any change made here.') }}</flux:text>
                @endif

                @if ($this->options->count() > 1)
                    <div class="flex flex-wrap items-center gap-2" data-test="estimate-options">
                        @foreach ($this->options as $option)
                            <flux:button size="sm" wire:key="option-tab-{{ $option->id }}" wire:click="showOption({{ $option->id }})" :variant="$option->id === $this->option->id ? 'primary' : 'outline'" data-test="option-{{ $option->id }}">
                                {{ $option->name }} · <span class="tabular-nums">{{ Money::format($option->total_cents) }}</span>
                            </flux:button>
                        @endforeach
                    </div>
                @endif
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <nav class="flex flex-wrap items-center gap-1.5" aria-label="{{ __('Estimate views') }}">
                        @foreach (['estimate' => __('Estimate'), 'work-order' => __('Work Order'), 'archived' => __('Archived'), 'notes' => __('Notes')] as $value => $label)
                            <button type="button" wire:key="editor-tab-{{ $value }}" wire:click="$set('tab', '{{ $value }}')" aria-pressed="{{ $tab === $value ? 'true' : 'false' }}"
                                @class(['rounded-full border px-3.5 py-1.5 text-sm font-medium transition-colors', 'bg-slate-800 border-slate-800 text-white' => $tab === $value, 'bg-white border-slate-200 hover:bg-slate-100' => $tab !== $value])>
                                {{ $label }}
                            </button>
                        @endforeach
                    </nav>
                    @if ($editable)
                        <flux:button.group>
                            <flux:button icon="plus" size="sm" wire:click="chooseItem" :aria-label="__('Add')" />
                            <flux:button icon="cog-6-tooth" size="sm" x-on:click="details = true; $refs.settings.open = true; $nextTick(() => $refs.settings.scrollIntoView({ block: 'center' }))" :aria-label="__('Estimate settings')" />
                        </flux:button.group>
                    @endif
                </div>

                <flux:error name="selection" />
                <div class="min-w-0 rounded-xl border border-slate-200 bg-white shadow-xs" wire:key="document-{{ $tab }}-{{ $this->option->id }}">
                    @switch($tab)
                        @case('work-order')
                            @include('partials.estimate-work-order')
                            @break
                        @case('notes')
                            @include('partials.estimate-notes')
                            @break
                        @default
                            @include('partials.estimate-document')
                    @endswitch
                </div>
            </div>

            <aside id="estimate-details" x-bind:class="{ 'max-xl:hidden': !details }" class="grid min-w-0 gap-3 max-xl:order-first md:grid-cols-2 xl:grid-cols-1" aria-label="{{ __('Estimate details') }}">
                <details open class="rounded-lg border border-slate-200 bg-white p-4">
                    <summary class="cursor-pointer font-semibold text-slate-800">{{ __('Details') }}</summary>
                    <dl class="mt-4 grid grid-cols-[auto_minmax(0,1fr)] items-baseline gap-x-3 gap-y-3 text-sm [&_dt]:text-slate-500">
                        <dt>{{ __('Status') }}</dt><dd>{{ $status }}</dd>
                        <dt>{{ __('Type') }}</dt><dd>{{ $estimate->estimate_type->label() }}</dd>
                        <dt>{{ __('Presentation') }}</dt>
                        <dd>
                            @if ($editable)
                                <button class="font-medium text-blue-700 hover:underline" wire:click="editPresentation">{{ $estimate->homeowner_presentation ? __('Custom') : __('Default') }}</button>
                            @else
                                {{ $estimate->homeowner_presentation ? __('Custom') : __('Default') }}
                            @endif
                        </dd>
                        <dt>{{ __('Estimator') }}</dt><dd>{{ $estimate->created_by_name }}</dd>
                        <dt>{{ __('Contact') }}</dt><dd>{{ $customer }}</dd>
                    </dl>
                </details>
                <details class="rounded-lg border border-slate-200 bg-white p-4" open>
                    <summary class="cursor-pointer font-semibold">{{ __('Activity') }}</summary>
                    <ol class="mt-3 space-y-3 border-s border-slate-200 ps-4 text-sm">
                        @if ($estimate->proposal)
                            <li>{{ __('Presented') }} <span class="text-slate-500">· {{ $status }}</span></li>
                        @endif
                        <li>{{ __('Last saved') }}<br><span class="text-slate-500">{{ $estimate->updated_at?->timezone(config('app.display_timezone'))->format('M j, Y g:i a') }}</span></li>
                        <li>{{ __('Created by :name', ['name' => $estimate->created_by_name]) }}<br><span class="text-slate-500">{{ $estimate->created_at?->timezone(config('app.display_timezone'))->format('M j, Y') }}</span></li>
                    </ol>
                </details>
                <details class="rounded-lg border border-slate-200 bg-white p-4">
                    <summary class="cursor-pointer font-semibold">{{ __('Calculations') }}</summary>
                    <div class="mt-3 text-xs text-slate-500">{{ $estimate->priceBook?->label() ?? __('No price book') }} · {{ __('prices from :date', ['date' => $estimate->priced_at->timezone(config('app.display_timezone'))->format('M j, Y g:i a')]) }}</div>
                    @include('partials.estimate-calculations')
                </details>
                <details x-ref="settings" class="rounded-lg border border-slate-200 bg-white p-4" @if ($errors->any()) open @endif>
                    <summary class="cursor-pointer font-semibold">{{ __('Estimate settings') }}</summary>
                    @include('partials.estimate-settings')
                </details>
                <details class="rounded-lg border border-slate-200 bg-white p-4 md:col-span-2 xl:col-span-1">
                    <summary class="cursor-pointer font-semibold">{{ __('Discovery') }}</summary>
                    <livewire:pages::leads.discovery :lead="$estimate->lead" :key="'discovery-'.$estimate->lead_id" />
                </details>
            </aside>
        </div>
    </div>
    @if ($editable)
        <flux:modal name="homeowner-presentation" class="w-full max-w-xl">
            <form wire:submit="savePresentation" class="flex flex-col gap-5">
                <div>
                    <flux:heading size="lg">{{ __('Prepare the homeowner presentation') }}</flux:heading>
                    <flux:subheading>{{ __('The homeowner sees these details in the presentation and in the signed agreement.') }}</flux:subheading>
                </div>
                @foreach (Estimate::PRESENTATION_SCOPE as $field => $label)
                    <flux:textarea wire:model="presentationForm.{{ $field }}" :label="__($label)" rows="2" maxlength="1200" wire:key="presentation-field-{{ $field }}" />
                @endforeach
                <fieldset class="flex flex-col gap-3 rounded-lg border border-zinc-200 p-4">
                    <legend class="px-1 font-medium">{{ __('Public reference (optional)') }}</legend>
                    <flux:select wire:model="presentationForm.reference_kind" :label="__('What would you like to show?')">
                        <flux:select.option value="">{{ __('No reference') }}</flux:select.option>
                        @foreach (Estimate::PRESENTATION_REFERENCES as $kind => $label)
                            <flux:select.option :value="$kind">{{ __($label) }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:input wire:model="presentationForm.reference_url" type="url" :label="__('Public link')" placeholder="https://" :description="__('Use a published page approved for this location. References appear only in the presentation.')" />
                    <flux:checkbox wire:model="presentationForm.approved" :label="__('I verified this page is public and approved to share with this homeowner.')" />
                </fieldset>
                <div class="flex justify-end gap-2">
                    <flux:modal.close><flux:button type="button">{{ __('Cancel') }}</flux:button></flux:modal.close>
                    <flux:button type="submit" variant="primary">{{ __('Save presentation') }}</flux:button>
                </div>
            </form>
        </flux:modal>

        <flux:modal name="estimate-option" class="w-full max-w-lg">
            <form wire:submit="saveOption" class="flex flex-col gap-5">
                <flux:heading size="lg">{{ __('Estimate name and description') }}</flux:heading>
                <flux:input wire:model="optionForm.name" :label="__('Name')" :placeholder="__('Whole interior')" data-test="option-name" />
                <flux:error name="optionForm.name" />
                <flux:textarea wire:model="optionForm.description" :label="__('What the customer reads about it')" rows="4" />
                <flux:error name="optionForm.description" />
                <div class="flex justify-end gap-2">
                    <flux:modal.close><flux:button variant="ghost">{{ __('Cancel') }}</flux:button></flux:modal.close>
                    <flux:button type="submit" variant="primary" data-test="save-option">{{ __('Save') }}</flux:button>
                </div>
            </form>
        </flux:modal>

        <flux:modal name="estimate-add-item" class="w-full max-w-lg">
            <flux:heading size="lg">{{ $addingOption ? __('Add Option') : __('Create Area or Line Item') }}</flux:heading>
            <flux:text class="mt-6">{{ __('Item Type') }}</flux:text>
            <div class="mt-3 grid grid-cols-2 gap-3">
                <button type="button" class="flex flex-col items-center gap-3 rounded-lg border border-slate-200 py-7 hover:bg-slate-50" wire:click="newArea({{ $addingOption ? 'true' : 'false' }})" data-test="add-area"><flux:icon.cube />{{ __('Area') }}</button>
                <button type="button" class="flex flex-col items-center gap-3 rounded-lg border border-slate-200 py-7 hover:bg-slate-50" wire:click="newLineItem({{ $addingOption ? 'true' : 'false' }})" data-test="add-line-item"><flux:icon.bars-3 />{{ __('Line Item') }}</button>
            </div>
        </flux:modal>

        @include('partials.estimate-area')
        @include('partials.estimate-surface')
        @include('partials.estimate-line-item')

        <x-confirmation-modal
            name="estimate-remove"
            :title="__('Remove :name?', ['name' => $this->removingName])"
            :description="($removing['kind'] ?? null) === 'area' ? __('Its work comes out with it.') : __('It comes out of this estimate.')"
            action="remove"
            :confirm-label="__('Remove')"
            confirm-test="confirm-remove"
            error="option"
        >
            @if ($this->removingElsewhere > 0)
                <flux:checkbox wire:model="removeEverywhere" :label="trans_choice('Remove it from the :count other room that has it too|Remove it from the :count other rooms that have it too', $this->removingElsewhere)" data-test="remove-everywhere" />
            @endif
        </x-confirmation-modal>

        <x-confirmation-modal
            name="estimate-reprice"
            :title="__('Reprice with today\'s prices?')"
            :description="__('Every rate, paint, discount, tax rate and the hourly rate are taken again from the price book as it is now. Prices that changed since this estimate was priced change here too.')"
            action="reprice"
            :confirm-label="__('Reprice')"
            confirm-variant="primary"
            confirm-test="confirm-reprice"
            error="reprice"
        />
    @endif
</div>
