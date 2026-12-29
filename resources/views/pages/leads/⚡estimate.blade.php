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
use App\Actions\Estimates\SaveEstimateRoom;
use App\Actions\Estimates\SaveEstimateSurface;
use App\Actions\Estimates\SaveHomeownerPresentation;
use App\Actions\Pricing\SavePaintProduct;
use App\Actions\QuickBooks\SyncEstimateToQuickBooks;
use App\Enums\AreaShape;
use App\Enums\EstimateType;
use App\Enums\LeadStatus;
use App\Enums\LineItemPricing;
use App\Enums\Permission;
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
use App\Models\PriceBook;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/** The estimate, optional work and crew draft share one priced scope. */
return new #[Title('Estimate')] class extends Component {
    use \App\Livewire\Concerns\ComposesEstimate;
    use \App\Livewire\Concerns\EditsEstimateCalculations;
    use \App\Livewire\Concerns\EditsEstimateContact;
    use \App\Livewire\Concerns\ManagesEstimateDraft;
    use \App\Livewire\Concerns\ManagesEstimateMedia;
    use \App\Livewire\Concerns\ManagesEstimateTemplates;
    use \App\Livewire\Concerns\PreparesEstimateWorkOrder;
    use \App\Livewire\Concerns\SharesEstimate;
    use \App\Livewire\Concerns\StagesEstimateArea;
    use \App\Livewire\Concerns\StartsFromEstimateTemplate;
    use \App\Livewire\Concerns\SwapsEstimateProducts;

    #[Url(as: 'view', except: 'estimate', history: true)]
    public string $tab = 'estimate';

    public bool $bySubstrate = false;

    /** @var array<string, string> */
    public array $customPaint = [];

    #[Locked]
    public bool $addingOption = false;

    #[Locked]
    public string $reviewedScope;

    #[Locked]
    public ?string $openedWork = null;

    private function editorVersion(bool $line): string
    {
        $draft = $line ? [$this->lineItemForm, $this->lineMedia] : [$this->roomDetails, $this->roomRows, $this->roomMedia];

        return hash('sha256', json_encode($draft, JSON_THROW_ON_ERROR));
    }

    /** @return array<int, EstimateArea|EstimateLineItem> */
    private function neighbours(bool $line): array
    {
        $rows = $this->option->scopeRows();
        $key = $line ? 'item:'.($this->lineContext['item'] ?? '') : 'area:'.$this->roomId;
        $current = $rows[$key] ?? null;
        if (! $current || $current->scope_status === 'archived') {
            return [];
        }

        $group = [];
        foreach ($rows as $row) {
            if (! ($row instanceof EstimateSurface) && $row->scope_status === $current->scope_status) {
                $group[] = $row;
            }
        }
        $index = array_search($current, $group, true);

        return array_filter([-1 => $group[$index - 1] ?? null, 1 => $group[$index + 1] ?? null]);
    }

    public function navigateWork(bool $line, int $direction): void
    {
        if ($line) {
            $this->authorizeLineItem();
        } else {
            $this->authorizeRoom();
        }
        $target = $this->neighbours($line)[$direction] ?? null;
        abort_if($target === null, 403);
        $version = $line ? ($this->lineContext['version'] ?? null) : $this->roomVersion;
        if ($version !== $this->option->scopeVersion()) {
            throw ValidationException::withMessages([$line ? 'lineItemForm.name' : 'room' => __('The estimate changed. Reopen the item to review it.')]);
        }

        if ($this->openedWork !== $this->editorVersion($line)) {
            if ($line) {
                $this->persistLineItem(app(SaveEstimateLineItem::class));
            } else {
                $this->persistRoom(app(SaveEstimateRoom::class));
            }
        }
        if ($line) {
            $this->cancelLineItem();
            if ($target instanceof EstimateArea) {
                Flux::modal('estimate-line-item')->close();
            }
        } else {
            $this->resetRoomDraft();
            if ($target instanceof EstimateLineItem) {
                Flux::modal('estimate-room')->close();
            }
        }

        if ($target instanceof EstimateArea) {
            $this->editArea($target->id);
        } else {
            $this->editLineItem($target->id);
        }
    }


    /** @var list<string> */
    public array $selectedWork = [];

    private const array NO_AREA = ['id' => null, 'area_template_id' => '', 'name' => '', 'description' => '', 'shape' => 'room', 'width' => '', 'length' => '', 'height' => '', 'is_closet' => false];

    private const array NO_SURFACE = ['id' => null, 'area_id' => null, 'category_id' => '', 'production_rate_id' => '', 'coats' => '1', 'quantity' => '', 'paint_product_id' => '', 'prep_hours' => '', 'also_area_ids' => []];

    private const array NO_LINE_ITEM = ['materials' => [], 'id' => null, 'line_item_template_id' => '', 'name' => '', 'description' => '', 'client_note' => '', 'crew_note' => '', 'pricing' => 'hours', 'hours' => '', 'work_order_hours' => '', 'price' => '', 'hourly_rate' => '', 'quantity' => '', 'hours_each' => '', 'price_each' => '', 'is_closet' => false, 'hidden_on_work_order' => false];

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

    /** @var array<string, int|string> */
    #[Locked]
    public array $returnContext = [];

    public function mount(Lead $lead, Estimate $estimate): void
    {
        $this->visitId = \App\Support\Sales\VisitContext::fromEstimateQuery($lead, $estimate);
        $this->returnContext = app(\App\Support\Navigation\Shell::class)->estimateReturnContext();
        $this->leadId = $lead->id;
        $this->estimateId = $estimate->id;

        if ($this->optionId === null || ! $estimate->options()->whereKey($this->optionId)->exists()) {
            $this->optionId = $estimate->options()->value('id');
        }

        $this->fillTerms();
        $this->startFromTemplate();
        $this->prepareNotesTab();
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
        $this->prepareNotesTab();
    }

    private function prepareNotesTab(): void
    {
        if ($this->tab === 'notes' && $this->editable && $this->noteField !== 'internal_notes') {
            $this->editEstimateNote('internal_notes');
        }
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

    public function createSurfaceProduct(SavePaintProduct $save, ?int $index = null): void
    {
        $this->createEstimateProduct($save, function (int $id) use ($index): void {
            $this->selectSurfaceProduct($id, $index, $this->customPaint['color'] ?? null);
        });
        $this->dispatch('surface-product-created');
    }

    public function createLineProduct(SavePaintProduct $save, ?int $index = null): void
    {
        $this->authorizeLineItem();
        $this->createEstimateProduct($save, function (int $id) use ($index): void {
            $this->chooseLineMaterial($id, $index);
            if (filled($this->customPaint['color'] ?? null)) {
                $index ??= array_key_last($this->lineItemForm['materials']);
                $this->lineItemForm['materials'][$index]['color'] = trim($this->customPaint['color']);
            }
        });
        $this->dispatch('line-product-created');
    }

    /** @param Closure(int): void $select */
    private function createEstimateProduct(SavePaintProduct $save, Closure $select): void
    {
        $this->authorize(Permission::ManagePricing);
        $this->authorize('update', $this->estimate);
        $this->asForm('customPaint', function () use ($save, $select): void {
            validator($this->customPaint, ['color' => ['nullable', 'string', 'max:150']])->validate();
            DB::transaction(function () use ($save, $select): void {
                $estimate = Estimate::query()->lockForUpdate()->findOrFail($this->estimate->id);
                $this->authorize('update', $estimate);
                $book = PriceBook::forLocation($estimate->location);
                abort_unless($book && $book->id === $estimate->price_book_id, 403);
                $paint = $save->handle($book, null, [
                    'name' => $this->customPaint['name'] ?? '',
                    'price' => $this->customPaint['price'] ?? '',
                    'coverage_area' => $this->customPaint['coverage_area'] ?? null,
                    'coverage_length' => $this->customPaint['coverage_length'] ?? null,
                    'coverage_each' => $this->customPaint['coverage_each'] ?? null,
                    'unit_label' => 'gal',
                    'estimate_types' => [$estimate->estimate_type->value],
                    'is_active' => true,
                ], $this->user());
                unset($this->paints);
                $select($paint->id);
            });
        });
        $this->reset('customPaint');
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
        $this->beginRoomDraft();
        Flux::modal('estimate-area')->show();
    }

    public function editArea(int $areaId, ?int $surfaceId = null): void
    {
        $this->addingOption = false;
        $area = $this->area($areaId);
        $this->resetValidation();
        $this->areaForm = [
            'id' => $area->id,
            'area_template_id' => (string) $area->area_template_id,
            'name' => $area->name,
            'description' => $area->description ?? '',
            'shape' => $area->shape->value,
            'width' => Decimal::plain($area->width),
            'length' => Decimal::plain($area->length),
            'height' => Decimal::plain($area->height),
            'is_closet' => $area->is_closet,
        ];
        $this->beginRoomDraft($area);
        $this->openedWork = $this->editorVersion(false);
        if ($surfaceId !== null) {
            abort_unless(in_array($surfaceId, array_column($this->roomRows, 'origin'), true), 403);
            $this->roomFocus = $surfaceId;
        }
        Flux::modal('estimate-room')->show();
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
        $this->detachRoomSurface();
        Flux::modal('estimate-add-item')->close();
        $this->addingOption = $optional;
        $this->resetValidation();
        $this->surfaceForm = ['area_id' => $this->area($areaId)->id] + self::NO_SURFACE;
        Flux::modal('estimate-surface')->show();
    }

    public function editSurface(int $surfaceId): void
    {
        $this->detachRoomSurface();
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
            'details' => $surface->editorDetails(),
            ...$surface->editorSettings(),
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
        return $this->option->areas->concat($this->option->lineItems)
            ->where('scope_status', '!=', 'archived')->where('is_closet', true)->count();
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
        $this->beginLineItem();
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
        $this->beginLineItem($item);
        $this->resetValidation();
        $this->lineItemForm = [
            'id' => $item->id,
            'materials' => array_map(static fn (array $row): array => [
                'paint_product_id' => $row['paint_product_id'],
                'quantity' => $row['quantity'],
                'unit_price' => number_format($row['unit_price_cents'] / 100, 2, '.', ''),
                'color' => $row['color'] ?? '',
            ], $item->materials ?? []),
            'line_item_template_id' => (string) $item->line_item_template_id,
            'name' => $item->name,
            'description' => (string) $item->description,
            'client_note' => (string) $item->client_note,
            'crew_note' => (string) $item->crew_note,
            'pricing' => $item->pricing->value,
            'hours' => (string) Decimal::plain($item->hours),
            'work_order_hours' => $item->pricing === LineItemPricing::Price ? (string) Decimal::plain($item->hours) : '',
            'price' => $item->price_cents === null ? '' : Decimal::plain(number_format($item->price_cents / 100, 2, '.', '')),
            'hourly_rate' => $item->hourly_rate_cents === null ? '' : number_format($item->hourly_rate_cents / 100, 2, '.', ''),
            'quantity' => (string) Decimal::plain($item->quantity),
            'hours_each' => (string) Decimal::plain($item->hours_each),
            'price_each' => $item->price_each_cents === null ? '' : number_format($item->price_each_cents / 100, 2, '.', ''),
            'is_closet' => $item->is_closet,
            'hidden_on_work_order' => $item->hidden_on_work_order,
        ];
        $this->openedWork = $this->editorVersion(true);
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

    public function chooseLineMaterial(int $id, ?int $index = null): void
    {
        $this->authorizeLineItem();
        $paint = $this->paints->find($id);
        abort_unless($paint !== null, 404);
        $rows = $this->lineItemForm['materials'] ?? [];
        abort_unless(is_array($rows) && array_is_list($rows) && ($index === null || isset($rows[$index])), 404);
        $index ??= count($rows);
        $this->lineItemForm['materials'][$index] = [
            'paint_product_id' => $paint->id,
            'quantity' => $rows[$index]['quantity'] ?? '1',
            'color' => $rows[$index]['color'] ?? '',
            'unit_price' => number_format($paint->price_cents / 100, 2, '.', ''),
        ];
        $this->resetValidation('lineItemForm.materials*');
    }

    public function removeLineMaterial(int $index): void
    {
        $this->authorizeLineItem();
        $rows = $this->lineItemForm['materials'] ?? [];
        abort_unless(is_array($rows) && array_is_list($rows) && isset($rows[$index]), 404);
        array_splice($rows, $index, 1);
        $this->lineItemForm['materials'] = $rows;
        $this->resetValidation('lineItemForm.materials*');
    }

    public function saveLineItem(SaveEstimateLineItem $saveEstimateLineItem): void
    {
        $this->persistLineItem($saveEstimateLineItem);
        $this->cancelLineItem();
        Flux::modal('estimate-line-item')->close();
    }

    private function persistLineItem(SaveEstimateLineItem $saveEstimateLineItem): void
    {
        $this->authorizeLineItem();
        $item = $this->lineContext['item'] === null ? null : $this->lineItem($this->lineContext['item']);
        $this->lineItemForm['scope_status'] = $this->addingOption ? 'optional' : 'included';
        $this->validate(['lineItemForm.materials.*.unit_price' => ['required', 'string']], attributes: [
            'lineItemForm.materials.*.unit_price' => __('unit price'),
        ]);
        $this->asForm('lineItemForm', fn () => $saveEstimateLineItem->handle(
            $this->estimate, $this->option, $item, $this->lineItemForm, $this->user(), $this->lineContext['version'], $this->lineMedia,
        ));
        $this->changed();
    }

    public function cancelLineItem(): void
    {
        $this->reset('lineContext', 'lineMedia', 'lineItemForm');
        $this->resetValidation('lineItemForm.*');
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

<div x-data="{
    showTotal: true, prices: true, details: window.matchMedia('(min-width: 80rem)').matches, manualLink: '',
    contactTrigger: null,
    async copyDocument(url) {
        if (url) {
            try {
                await navigator.clipboard.writeText(url)
                $flux.toast({ text: @js(__('Link copied.')), variant: 'success' })
                return
            } catch {}
        }
        this.manualLink = url || ''
        $flux.modal('estimate-copy').show()
    }
}" class="quote-workspace min-w-0 [overflow-wrap:anywhere]" data-test="estimate-page">
    @php
        $estimate = $this->estimate;
        $priced = $this->priced;
        $editable = $this->editable;
        $customer = $estimate->recipientName() ?? __('Lead #:id', ['id' => $leadId]);
        $account = $estimate->lead->account;
        $contactPage = $account && auth()->user()->can('view', $account)
            ? route('customers.show', ['account' => $account, 'lead' => $leadId]) : null;
        $manageContact = $editable && $contactPage && auth()->user()->can('update', $account);
        $editContact = $manageContact && ($estimate->recipient_contact_id ?? $estimate->lead->contact_id);
        $swapContact = $editable && ! $estimate->proposal && $estimate->lead->isActive() && auth()->user()->can('resolveCustomer', $estimate->lead);
        $title = $this->option->name === 'Option 1' ? $customer : $this->option->name;
        $status = $this->documentStatus;
        $statusColors = [
            __('Draft') => 'bg-zinc-400', __('Sent') => 'bg-amber-400',
            __('On Hold') => 'bg-zinc-400', __('Viewed') => 'bg-sky-600',
            __('Accepted') => 'bg-green-600', __('Declined') => 'bg-red-600',
            __('Invoiced') => 'bg-teal-500',
        ];
        $statusColor = $statusColors[$status];
        $project = $estimate->proposal?->project;
        $payments = $project && auth()->user()->can('view', $project) && auth()->user()->can('recordPayments', $project)
            ? \App\Support\Projects\JobJourneyStep::paymentsUrl($project) : null;
        $canReport = $editable && auth()->user()->can('manageProposals', $estimate->lead)
            && ($estimate->proposal === null
                ? $estimate->lead->status !== LeadStatus::Lost
                : $estimate->proposal->isOpen() && ($estimate->lead->isWithSales() || $estimate->lead->status === LeadStatus::Sold));
        $canPresent = $canReport && ! $estimate->proposal && $estimate->lead->appointments()->wereRun()->exists();
        $preview = route('leads.estimate.present', [$leadId, $estimateId, 'appointment' => $visitId, ...$returnContext]);
        $shortType = $estimate->estimate_type === \App\Enums\EstimateType::ResidentialInterior ? __('Interior') : __('Exterior');
        $sections = \App\Support\Pricing\EstimateEditor::sections($this->option, $priced, $bySubstrate);
        $archivedCount = collect($sections['archived'])->collapse()->count();
        $tabs = [
            'estimate' => __('Estimate'),
            'work-order' => __('Work Order'),
            'archived' => $archivedCount ? __('Archived (:count)', ['count' => $archivedCount]) : __('Archived'),
            'notes' => __('Notes'),
        ];
    @endphp
    <header class="quote-name flex flex-wrap items-center justify-between gap-3">
        <div class="flex min-w-0 items-center gap-3">
            <span aria-hidden="true" class="grid size-12 shrink-0 place-items-center rounded-full bg-wall-teal/15 font-nav text-lg font-semibold text-wall-teal">
                {{ \Illuminate\Support\Str::substr(\Illuminate\Support\Str::initials($customer, true), 0, 2) }}
            </span>
            <div class="min-w-0 space-y-1">
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                    <h1>
                        @if ($editable)
                            <button type="button" class="text-start hover:text-wall-teal" wire:click="openEstimateSettings" aria-label="{{ __('Estimate settings for :name', ['name' => $title]) }}" data-test="title-settings">{{ $customer }}</button>
                        @else
                            {{ $customer }}
                        @endif
                    </h1>
                    @include('partials.estimate-status', ['inDetails' => false])
                </div>
                <p class="text-sm text-zinc-600">
                    {{ __('Estimate #:id', ['id' => $estimate->id]) }} · {{ $shortType }} {{ $tabs[$tab] ?? __('Estimate') }}
                    @if ($this->options->count() > 1) · {{ trans_choice(':count option|:count options', $this->options->count()) }} @endif
                </p>
            </div>
        </div>
        <div class="quote-actions">
            @if ($editable)
                <span class="hidden items-center gap-1 text-xs font-medium text-zinc-600 sm:inline-flex" role="status">
                    <flux:icon.check-circle variant="micro" class="text-wall-teal" />
                    <span wire:loading.remove>{{ __('Saved') }}</span>
                    <span wire:loading style="display:none">{{ __('Working…') }}</span>
                </span>
            @endif
            <div class="flex items-center">
                @if ($editable && $this->options->count() === 1)
                    <flux:button size="sm" wire:click="openEstimateEmail" data-test="open-email">{{ __('Send') }}</flux:button>
                @else
                    <flux:button size="sm" variant="primary" :href="$preview" wire:navigate data-test="present">{{ $estimate->isSettled() ? __('Preview') : __('Preview/Accept') }}</flux:button>
                @endif
                @include('partials.estimate-actions')
            </div>
            @if ($editable && $this->options->count() === 1)
                <flux:button variant="primary" :href="$preview" wire:navigate icon="presentation-chart-bar" data-test="present-estimate">{{ __('Present') }}</flux:button>
            @endif
        </div>
    </header>

    <div class="mb-4 flex flex-wrap items-center justify-between gap-2 border-b border-zinc-300 pb-2 lg:pb-0">
        <nav class="quote-tabs hidden items-center gap-5 lg:flex" aria-label="{{ __('Estimate views') }}">
            @foreach ($tabs as $value => $label)
                <button type="button" wire:key="editor-tab-{{ $value }}" wire:click="$set('tab', '{{ $value }}')" aria-pressed="{{ $tab === $value ? 'true' : 'false' }}">{{ $label }}</button>
            @endforeach
        </nav>
        <div class="lg:hidden">
            <flux:dropdown position="bottom" align="start">
                <flux:button size="sm" class="rounded-lg! bg-banana! text-ink!" icon:trailing="chevron-down" data-test="document-switcher">{{ $tabs[$tab] ?? __('Estimate') }}</flux:button>
                <flux:menu>
                    @foreach ($tabs as $value => $label)
                        <flux:menu.item wire:key="mobile-tab-{{ $value }}" wire:click="$set('tab', '{{ $value }}')">{{ $label }}</flux:menu.item>
                    @endforeach
                </flux:menu>
            </flux:dropdown>
        </div>
        <div class="ms-auto flex items-center gap-2 lg:mb-2">
            <button type="button" x-on:click="details = !details" x-bind:aria-expanded="details" aria-controls="estimate-details" x-bind:aria-label="details ? '{{ __('Close Sidebar') }}' : '{{ __('Open Sidebar') }}'" x-bind:title="details ? '{{ __('Close Sidebar') }}' : '{{ __('Open Sidebar') }}'" data-test="toggle-details"
                class="quote-panel-toggle">
                <flux:icon.view-columns variant="micro" /><span class="hidden sm:block">{{ __('Details') }}</span>
            </button>
            @if ($editable)
                <div class="quote-tools flex">
                    <flux:dropdown position="bottom" align="end">
                        <button type="button" class="inline-flex items-center gap-1" data-test="quick-add" aria-label="{{ __('Add') }}">
                            <flux:icon.plus variant="micro" /><span class="lg:hidden">{{ __('Add') }}</span>
                        </button>
                        <flux:menu class="w-[200px]">
                            <flux:menu.item icon="list-bullet" wire:click="chooseItem(false)" data-test="quick-item">{{ __('Item') }}</flux:menu.item>
                            <flux:menu.item icon="queue-list" wire:click="chooseItem(true)" data-test="quick-option">{{ __('Option') }}</flux:menu.item>
                        </flux:menu>
                    </flux:dropdown>
                    <button type="button" class="hidden lg:block" data-test="settings-button" wire:click="openEstimateSettings" aria-label="{{ __('Estimate settings') }}"><flux:icon.cog-6-tooth variant="micro" /></button>
                </div>
            @endif
        </div>
    </div>

    @if ($tab === 'estimate' || $this->options->count() > 1)
        <div class="mb-4 flex flex-wrap items-center gap-2 rounded-xl border border-zinc-200 bg-card p-3.5 shadow-sm" data-test="estimate-options">
            @foreach ($this->options as $option)
                @if ($this->options->count() > 1)
                    <button type="button" wire:key="option-tab-{{ $option->id }}" wire:click="showOption({{ $option->id }})"
                        aria-pressed="{{ $option->id === $this->option->id ? 'true' : 'false' }}" class="quote-choice-tab" data-test="option-{{ $option->id }}">
                        {{ $option->name }} · <span class="tabular-nums">{{ Money::format($option->total_cents, true) }}</span>
                    </button>
                @else
                    <span class="inline-flex min-w-0 items-center gap-2 rounded-lg bg-wall-teal/10 px-3 py-2 font-semibold text-wall-teal">
                        <flux:icon.document-text variant="micro" /> {{ $option->name }}
                    </span>
                @endif
            @endforeach
            @if ($editable)
                <button type="button" wire:click="editOption" class="inline-flex items-center gap-1.5 py-2 font-medium text-wall-teal hover:underline" data-test="edit-estimate-option">
                    <flux:icon.pencil variant="micro" /> {{ __('Name & describe') }}
                </button>
            @endif
            <button type="button" wire:click="openCalculations" class="ms-auto inline-flex items-center gap-1.5 py-2 font-medium text-wall-teal hover:underline" data-test="quick-calculations">
                <flux:icon.calculator variant="micro" /> {{ __('Calculations') }}
                <span x-show="showTotal" x-cloak class="font-semibold text-ink tabular-nums" x-bind:class="{ 'xl:hidden': details }">
                    {{ Money::format($priced->totalCents, true) }}
                </span>
            </button>
        </div>
    @endif

    <div class="relative">
        <div class="quote-layout" x-bind:class="{ 'with-details': details }">
            <div class="min-w-0 space-y-4">
                {{-- Once sold or lost it is kept as it was (step 31e; decision 207). --}}
                @if ($estimate->isSettled())
                    @php($sold = $estimate->proposal->result === ProposalResult::Sold)
                    <div data-test="estimate-settled" @class([
                        'flex flex-wrap items-center gap-3 rounded-lg px-5 py-4 text-base font-medium wrap-anywhere',
                        'bg-green-100 text-green-900' => $sold,
                        'bg-red-50 text-red-900' => ! $sold,
                    ])>
                        <div class="flex min-w-0 flex-1 items-start gap-1.5">
                            @if ($sold)
                                <flux:icon.check-circle variant="solid" class="mt-0.5 size-5 shrink-0 text-green-600" />
                                {{ __('Sold: :option, :price. Scope and price are locked.', ['option' => $estimate->proposal->option?->name ?? __('an option'), 'price' => $estimate->proposal->soldFor()]) }}
                            @else
                                <flux:icon.x-circle variant="solid" class="mt-0.5 size-5 shrink-0 text-red-500" />
                                {{ __('Lost. It can no longer be changed unless a manager corrects the result.') }}
                            @endif
                        </div>
                        @if ($sold && $estimate->proposal->agreement !== null)
                            <flux:button size="sm" :href="route('leads.agreement', [$estimate->lead_id, $estimate->proposal->agreement])" wire:navigate data-test="estimate-agreement-link">{{ __('Signed agreement') }}</flux:button>
                        @endif
                    </div>
                @elseif ($estimate->proposal !== null)
                    <flux:text class="text-sm" data-test="estimate-presented">{{ __('On Hold. Changes here update the price on the lead.') }}</flux:text>
                @endif

                @if ($tab === 'estimate' && ! $bySubstrate)
                    @include('partials.estimate-rooms')
                @endif

                @if ($tab === 'estimate' && $project && auth()->user()->can('completeHandoff', $project) && ! $project->hasHandoff())
                    <div class="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-teal-50 p-3 text-sm text-teal-950" data-test="estimate-handoff">
                        <span>{{ __('Estimate accepted. Sales handoff pending for :job.', ['job' => $project->customerAndJobNumber()]) }}</span>
                        @if ($visit = \App\Support\Sales\VisitContext::signedReportForHandoff($project, auth()->user()))
                            <flux:button size="sm" :href="route('leads.report', [$leadId, $visit])" wire:navigate>{{ __('Finish visit report') }}</flux:button>
                        @else
                            <flux:button size="sm" :href="route('projects.handoff', $project)" wire:navigate>{{ $project->handoff_draft === null ? __('Complete handoff') : __('Resume handoff') }}</flux:button>
                        @endif
                    </div>
                @elseif ($tab === 'estimate' && $editable && in_array($status, [__('Sent'), __('Viewed')], true) && ! $this->latestSentEstimate->declined_at && $this->latestSentEstimate->expiresAt()->isFuture() && ($notice = $this->emailVisitNotice))
                    <div class="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-amber-50 p-3 text-sm text-amber-900" data-test="sent-visit-notice">
                        <span class="min-w-48 flex-1">{{ $notice['detail'] }}</span>
                        @if ($notice['report'])
                            <flux:button size="sm" :href="$notice['report']" wire:navigate>{{ __('Open visit report') }}</flux:button>
                        @endif
                    </div>
                @endif

                <flux:error name="selection" />
                <div class="quote-paper min-w-0" wire:key="document-{{ $tab }}-{{ $this->option->id }}">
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

            <aside id="estimate-details" x-cloak x-show="details" class="min-w-0" aria-label="{{ __('Estimate details') }}">
                @if ($tab === 'estimate')
                    <section class="space-y-4 rounded-xl border border-zinc-200 bg-card p-4 shadow-sm sm:p-5" x-show="showTotal" data-test="estimate-summary">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h2 class="font-nav text-base font-semibold tracking-tight">{{ __('Estimate total') }}</h2>
                            <span class="inline-flex items-center gap-1.5 rounded-full bg-zinc-100 px-2.5 py-1 text-xs font-medium">
                                <span class="size-1.5 shrink-0 rounded-full {{ $statusColor }}"></span>{{ $status }}
                            </span>
                        </div>
                        <div class="rounded-lg bg-wall-teal/10 p-3">
                            <p class="font-nav text-2xl font-semibold tracking-tight tabular-nums" aria-live="polite">{{ Money::format($priced->totalCents, true) }}</p>
                            <p class="mt-1 text-xs text-zinc-600">{{ $this->option->name }} @if ($priced->taxCents > 0) · {{ __('Tax included') }} @endif</p>
                        </div>
                        <dl class="space-y-3 text-sm tabular-nums [&>div]:flex [&>div]:flex-wrap [&>div]:justify-between [&>div]:gap-x-3 [&>div>dd]:font-semibold">
                            <div>
                                <dt>{{ __('Labor') }}</dt>
                                <dd>{{ Money::format($priced->workCents, true) }}</dd>
                                <dd class="mt-1 w-full text-xs font-normal! text-zinc-600">{{ __(':hours hours including prep', ['hours' => \App\Support\Projects\EstimateWorkOrder::quantity($priced->hours + $priced->prepHours)]) }}</dd>
                            </div>
                            <div><dt>{{ __('Materials') }}</dt><dd>{{ Money::format($priced->materialsCents, true) }}</dd></div>
                            <div><dt>{{ __('Line items') }}</dt><dd>{{ Money::format($priced->lineItemsCents, true) }}</dd></div>
                            <div class="border-t border-zinc-200 pt-3"><dt>{{ __('Subtotal') }}</dt><dd>{{ Money::format($priced->subtotalCents, true) }}</dd></div>
                            @foreach ($priced->discounts as $given)
                                <div><dt>{{ $given['discount']->name }}</dt><dd>−{{ Money::format($given['cents'], true) }}</dd></div>
                            @endforeach
                            @if ($estimate->tax_name)
                                <div><dt>{{ $estimate->tax_name }} · {{ \App\Support\Pricing\Decimal::plain($estimate->tax_percent) }}%</dt><dd>{{ Money::format($priced->taxCents, true) }}</dd></div>
                            @endif
                        </dl>
                        <button type="button" wire:click="openCalculations" class="inline-flex w-full items-center justify-between gap-2 border-t border-zinc-200 pt-3 text-start font-medium text-wall-teal hover:underline">
                            {{ __('Rates, discounts & tax') }} <flux:icon.chevron-right variant="micro" />
                        </button>
                    </section>
                @endif
                <details open class="rounded-lg border border-zinc-200 bg-card p-4">
                    <summary class="cursor-pointer font-semibold text-zinc-800">{{ __('Details') }}</summary>
                    <dl class="mt-3 grid grid-cols-[32%_minmax(0,1fr)] items-center gap-x-3 gap-y-2.5 text-sm">
                        <dt>{{ __('Status') }}</dt><dd>@include('partials.estimate-status', ['inDetails' => true])</dd>
                        <dt>{{ __('Type') }}</dt><dd><flux:icon.home variant="micro" />{{ $shortType }}</dd>
                        @include('partials.estimate-template-field')
                        <dt>{{ __('Presentation') }}</dt>
                        <dd>
                            @if ($editable)
                                <button class="font-medium text-wall-teal hover:underline" wire:click="editPresentation">{{ $estimate->homeowner_presentation ? __('Custom') : __('Default') }}</button>
                            @else
                                {{ $estimate->homeowner_presentation ? __('Custom') : __('Default') }}
                            @endif
                        </dd>
                        <dt>{{ __('Estimator') }}</dt><dd><flux:icon.briefcase variant="micro" />{{ $estimate->created_by_name }}</dd>
                        <dt>{{ __('Contact') }}</dt><dd><flux:icon.user variant="micro" />@include('partials.estimate-contact', ['placement' => 'sidebar'])</dd>
                    </dl>
                </details>
                <details x-ref="activity" class="relative rounded-lg border border-zinc-200 bg-card p-4" open>
                    <summary class="cursor-pointer font-semibold">{{ __('Activity') }}
                        <button type="button" class="absolute end-3 top-2.5 rounded-md p-2 text-zinc-600 hover:bg-zinc-100"
                            x-on:click.stop.prevent="$flux.modal('estimate-activity').show()" aria-label="{{ __('Expand activity') }}" data-test="expand-activity">
                            <flux:icon.arrows-pointing-out variant="micro" />
                        </button>
                    </summary>
                    @include('partials.estimate-activity')
                </details>
                @include('partials.estimate-dialog-buttons')
                <details class="rounded-lg border border-zinc-200 bg-card p-4 md:col-span-2 xl:col-span-1">
                    <summary class="cursor-pointer font-semibold">{{ __('Discovery') }}</summary>
                    <livewire:pages::leads.discovery :lead="$estimate->lead" :key="'discovery-'.$estimate->lead_id" />
                </details>
            </aside>
        </div>
    </div>
    <flux:modal name="estimate-activity" class="estimate-activity-panel">
        <h2 class="text-lg font-medium">{{ __('Activity') }}</h2>
        @include('partials.estimate-activity', ['expanded' => true])
    </flux:modal>
    @include('partials.estimate-settings')
    @if ($editable)
        @include('partials.estimate-contact-dialog')
        @include('partials.estimate-sharing')
        <flux:modal name="estimate-hold" class="quote-dialog quote-share">
            <h2 class="quote-heading">{{ __('On Hold') }}</h2>
            <div class="quote-content">{{ __('Record a completed visit before marking this estimate as presented. It will then appear under On Hold until the customer decides.') }}</div>
            <footer class="quote-footer">
                <flux:modal.close><flux:button variant="ghost">{{ __('Back') }}</flux:button></flux:modal.close>
                <flux:button :href="route('leads.show', $leadId)" wire:navigate>{{ __('Open lead') }}</flux:button>
            </footer>
        </flux:modal>
        @include('partials.estimate-send')
        @include('partials.estimate-media-dialogs')
        @include('partials.estimate-template-dialogs')
        @include('partials.estimate-draft-review', ['draftId' => $estimate->id, 'copySource' => $estimate])
        <flux:modal name="homeowner-presentation" class="w-full max-w-xl">
            <form wire:submit="savePresentation" class="flex flex-col gap-5">
                <div>
                    <flux:heading size="lg">{{ __('Prepare the homeowner presentation') }}</flux:heading>
                    <flux:subheading>{{ __('The homeowner sees these details in the presentation and in the signed agreement.') }}</flux:subheading>
                </div>
                @foreach (Estimate::PRESENTATION_SCOPE as $field => $label)
                    <x-estimate-rich-text wire:model="presentationForm.{{ $field }}" :label="__($label)" :links="false" wire:key="presentation-field-{{ $field }}" />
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
                <x-estimate-rich-text wire:model="optionForm.description" :label="__('What the customer reads about it')" />
                <div class="flex justify-end gap-2">
                    <flux:modal.close><flux:button variant="ghost">{{ __('Cancel') }}</flux:button></flux:modal.close>
                    <flux:button type="submit" variant="primary" data-test="save-option">{{ __('Save') }}</flux:button>
                </div>
            </form>
        </flux:modal>

        <flux:modal name="estimate-add-item" class="quote-dialog">
            <h2 class="quote-heading">{{ __('Create Area or Line Item') }}</h2>
            <div class="quote-content pt-6! pb-10!">
                <p class="mb-2">{{ __('Item Type') }}</p>
                <div class="quote-choices">
                    <button type="button" class="quote-choice" wire:click="newArea({{ $addingOption ? 'true' : 'false' }})" data-test="add-area">{{ __('Area') }}</button>
                    <button type="button" class="quote-choice" wire:click="newLineItem({{ $addingOption ? 'true' : 'false' }})" data-test="add-line-item">{{ __('Line Item') }}</button>
                </div>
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
