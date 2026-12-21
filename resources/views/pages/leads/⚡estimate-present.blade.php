<?php

use App\Actions\Agreements\SignAgreement;
use App\Actions\Estimates\ChangeEstimateScope;
use App\Actions\QuickBooks\SyncEstimateToQuickBooks;
use App\Models\AgreementWording;
use App\Models\Appointment;
use App\Models\Estimate;
use App\Models\EstimateOption;
use App\Models\Lead;
use App\Models\User;
use App\Support\Money;
use App\Support\Pricing\EstimatePricing;
use App\Support\Pricing\PricedEstimate;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * A preview reprices extras in memory. Only saving or proceeding to the
 * agreement records the selection. Existing multi-option estimates retain
 * their comparison view. Opening either view never records a presentation
 * (decision 207).
 *
 * At the Lead's appointment that day, its salesperson or a manager can take
 * the option the customer chooses to the agreement, to be signed there
 * (docs/slice-33-agreement-plan.md, step 33b).
 */
return new #[Title('Your estimate')] #[Layout('layouts::presentation')] class extends Component {
    #[Locked]
    public int $leadId;

    #[Locked]
    public int $estimateId;

    #[Locked]
    public ?int $visitId = null;

    /** @var list<string> */
    #[Locked]
    public array $selected = [];

    #[Locked]
    public ?string $reviewedVersion = null;

    private function reviewSelection(): void
    {
        $options = $this->estimate->options;

        if ($options->count() === 1) {
            $option = $options->sole();
            $option->setRelation('estimate', $this->estimate);
            $this->selected = $option->selectedExtras();
            sort($this->selected);
            $this->reviewedVersion = $option->scopeVersion();
        }
    }

    #[Computed]
    public function wording(): ?AgreementWording
    {
        return AgreementWording::current();
    }

    public function chooseExtra(string $key, bool $add): void
    {
        $this->resetValidation();
        $option = $this->editableOption();
        $selection = array_values(array_diff($this->selected, [$key]));

        if ($add) {
            $selection[] = $key;
        }

        sort($selection);
        $option->previewExtras($selection);
        $this->selected = $selection;
        unset($this->estimate, $this->options, $this->rows);
    }

    public function saveSelection(ChangeEstimateScope $scope, bool $proceed = false): void
    {
        $this->resetValidation();
        $option = $this->editableOption();

        if ($proceed) {
            abort_unless($this->canSign, 403);
            if ($this->options->sole()['priced']->totalCents <= 0) {
                throw ValidationException::withMessages(['selection' => __('The estimate needs a price before signing.')]);
            }
        }

        /** @var User $actor */
        $actor = Auth::user();
        if ($this->options->sole()['changed']) {
            $scope->saveSelection($this->estimate, $option, $this->selected, $actor, (string) $this->reviewedVersion);
        } elseif (! $proceed) {
            return;
        }

        if ($proceed) {
            $this->redirectRoute('leads.estimate.sign', [$this->leadId, $this->estimateId, $option->id, 'appointment' => $this->visitId], navigate: true);

            return;
        }

        unset($this->estimate, $this->options, $this->rows);
        $waiting = app(SyncEstimateToQuickBooks::class)->bringUpToDate($this->estimate, $actor);
        unset($this->estimate);
        $this->reviewSelection();

        if ($waiting !== null) {
            $this->addError('selection', __('Selection saved. Tax needs to be confirmed before signing.'));
        }
    }

    private function editableOption(): EstimateOption
    {
        $this->authorize('update', $this->estimate);
        if ($this->reviewedVersion === null || $this->options->count() !== 1 || $this->options->sole()['stale']) {
            throw ValidationException::withMessages(['selection' => __('This estimate changed. Reopen the preview to review the current scope.')]);
        }

        return $this->options->sole()['option'];
    }

    /**
     * @return array<string, list<array{key: string, title: string, description: string|null, cents: int}>>
     */
    #[Computed]
    public function rows(): array
    {
        $entry = $this->options->sole();
        $option = $entry['option'];
        $priced = $entry['priced'];
        $rows = ['included' => [], 'added' => [], 'optional' => []];

        foreach ($option->areas as $index => $area) {
            if ($area->scope_status === 'archived' || ($option->closets_out && $area->is_closet)) {
                continue;
            }

            $description = [];
            $hasBaseWork = $area->surfaces->contains('scope_status', 'included');
            $cents = 0;
            foreach ($area->surfaces as $position => $surface) {
                if ($surface->scope_status === 'archived') {
                    continue;
                }

                $amount = $priced->areas[$index]->surfaces[$position]->totalCents();
                $label = $surface->homeownerLabel();
                if ($area->scope_status === 'included' && $surface->scope_status !== 'included') {
                    $rows[$surface->scope_status][] = [
                        'key' => $surface->scopeKey(), 'title' => $area->name,
                        'description' => $hasBaseWork ? $label : trim($label."\n".$area->description),
                        'cents' => $amount,
                    ];

                    continue;
                }

                $description[] = $label;
                $cents += $amount;
            }

            if ($description !== [] || $area->surfaces->isEmpty()) {
                $rows[$area->scope_status][] = [
                    'key' => $area->scopeKey(), 'title' => $area->name,
                    'description' => trim(implode(', ', $description)."\n".$area->description),
                    'cents' => $cents,
                ];
            }
        }

        foreach ($option->lineItems as $index => $item) {
            if ($item->scope_status === 'archived' || ($option->closets_out && $item->is_closet)) {
                continue;
            }

            $rows[$item->scope_status][] = [
                'key' => $item->scopeKey(), 'title' => $item->name,
                'description' => $item->description, 'cents' => $priced->lineItems[$index]->priceCents,
            ];
        }

        return $rows;
    }

    public function mount(Lead $lead, Estimate $estimate): void
    {
        $this->visitId = \App\Support\Sales\VisitContext::fromEstimateQuery($lead, $estimate);
        $this->leadId = $lead->id;
        $this->estimateId = $estimate->id;
        $this->authorize('view', $this->estimate);
        $this->reviewSelection();
    }

    public function hydrate(): void
    {
        $this->authorize('view', $this->estimate);
        if ($this->visitId !== null) {
            abort_unless(\App\Support\Sales\VisitContext::estimateVisit($this->estimate->lead, $this->estimate, $this->visitId) === $this->visitId, 404);
        }
    }

    #[Computed]
    public function estimate(): Estimate
    {
        return Estimate::query()->with(['lead.property', 'location', 'proposal.property', 'discounts', 'options.areas.surfaces', 'options.lineItems'])->where('lead_id', $this->leadId)->findOrFail($this->estimateId);
    }

    #[Computed]
    public function canOfferAgreement(): bool
    {
        $user = Auth::user();
        $lead = $this->estimate->lead;

        return $user instanceof User
            && $this->visitId !== null
            && Gate::forUser($user)->allows('manageProposals', $lead)
            && ! $this->estimate->isSettled()
            && $this->wording !== null;
    }

    #[Computed]
    public function canSign(): bool
    {
        return $this->canOfferAgreement && SignAgreement::appointmentFor($this->estimate->lead, Auth::user(), $this->visitId) !== null;
    }

    #[Computed]
    public function upcomingSigningVisit(): ?Appointment
    {
        if (! $this->canOfferAgreement || ! $this->options->contains(fn (array $entry): bool => $entry['priced']->totalCents > 0)) {
            return null;
        }

        $lead = $this->estimate->lead;
        $visit = $lead->appointments()->standing()->where('location_id', $lead->location_id)->where('account_id', $lead->account_id)
            ->where('starts_at', '>', now())->find($this->visitId);

        return $visit !== null && Auth::user()->can('closeOutAppointment', [$lead, $visit]) ? $visit : null;
    }

    /**
     * Each option with its figures, the largest price first; options at the
     * same price keep the order they were made in.
     *
     * @return Collection<int, array{option: EstimateOption, priced: PricedEstimate, stale: bool, changed: bool}>
     */
    #[Computed]
    public function options(): Collection
    {
        $pricing = app(EstimatePricing::class);

        $single = $this->estimate->options->count() === 1;

        return $this->estimate->options
            ->map(function (EstimateOption $option) use ($single, $pricing): array {
                $option->setRelation('estimate', $this->estimate);
                $stale = $single && $option->scopeVersion() !== $this->reviewedVersion;
                $saved = $single ? $option->selectedExtras() : [];
                sort($saved);
                $changed = $single && ! $stale && $saved !== $this->selected;
                if ($changed) {
                    $option->previewExtras($this->selected);
                }

                return [
                    'option' => $option,
                    'priced' => $pricing->price($this->estimate, $option),
                    'stale' => $stale,
                    'changed' => $changed,
                ];
            })
            ->sortBy([
                fn (array $a, array $b): int => $b['priced']->totalCents <=> $a['priced']->totalCents,
                fn (array $a, array $b): int => [$a['option']->sort_order, $a['option']->id] <=> [$b['option']->sort_order, $b['option']->id],
            ])
            ->values();
    }
}; ?>

<div class="flex flex-col" data-test="estimate-presentation">
    @php
        $estimate = $this->estimate;
        $options = $this->options;
        $scope = $estimate->presentationScope();
        $reference = $estimate->homeowner_presentation ?? [];
        $referenceLabel = Estimate::PRESENTATION_REFERENCES[$reference['reference_kind'] ?? ''] ?? null;
    @endphp

    @if ($options->count() === 1)
        @include('partials.estimate-preview', ['entry' => $options->sole()])
    @else
    {{-- The quick buttons stay at the top while the homeowner scrolls; on a phone they scroll sideways in one row. --}}
    <nav class="sticky top-0 z-10 border-b border-zinc-200 bg-cream/95 backdrop-blur" aria-label="{{ __('Options') }}">
        <div class="mx-auto flex w-full max-w-4xl gap-2 overflow-x-auto px-4 py-3 sm:flex-wrap sm:px-6">
            @foreach ($options as $entry)
                <a
                    href="#option-{{ $entry['option']->id }}"
                    wire:key="jump-{{ $entry['option']->id }}"
                    class="inline-flex min-h-12 shrink-0 items-center gap-2 whitespace-nowrap rounded-full border border-zinc-300 bg-card px-5 text-base font-medium text-ink hover:border-ink"
                    data-test="jump-{{ $entry['option']->id }}"
                >
                    {{ $entry['option']->name }}
                    <span class="tabular-nums text-zinc-600">{{ Money::format($entry['priced']->totalCents) }}</span>
                </a>
            @endforeach
        </div>
    </nav>

    <main class="mx-auto flex w-full max-w-4xl flex-col gap-8 px-4 py-6 sm:px-6 sm:py-8">
        <header class="flex flex-col items-start gap-3">
            <flux:button
                :href="route('leads.estimate', [$leadId, $estimateId, 'appointment' => $visitId])"
                wire:navigate
                variant="ghost"
                size="sm"
                icon="arrow-left"
                class="-ms-3"
                data-test="back-to-estimate"
            >{{ __('Back to the estimate') }}</flux:button>
            <div class="flex flex-col gap-1">
                <flux:heading size="xl" level="1">{{ __('Your estimate') }}</flux:heading>
                <flux:text class="text-base">
                    {{ $estimate->estimate_type->label() }}@if ($estimate->lead->displayName()) · {{ __('Prepared for :name', ['name' => $estimate->lead->displayName()]) }}@endif
                </flux:text>
            </div>
        </header>

        @if ($upcoming = $this->upcomingSigningVisit)
            <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-zinc-200 bg-card p-4">
                <flux:text>{{ __('Signing opens at your appointment on :when.', ['when' => $upcoming->starts_at->copy()->timezone($upcoming->timezone)->format('D, M j \a\t g:i A T')]) }}</flux:text>
                <flux:button size="sm" wire:click="$refresh" icon="arrow-path">{{ __('Check signing availability') }}</flux:button>
            </div>
        @endif

        @if ($scope !== [])
            <div class="grid gap-5 rounded-2xl border border-zinc-200 bg-card p-6 sm:p-8" data-test="homeowner-scope">
                @foreach (Estimate::PRESENTATION_SCOPE as $field => $label)
                    @if (isset($scope[$field]))
                        <section>
                            <flux:heading level="2" size="lg">{{ __($label) }}</flux:heading>
                            <p class="mt-1 whitespace-pre-line break-words text-base text-zinc-700">{{ $scope[$field] }}</p>
                        </section>
                    @endif
                @endforeach
            </div>
        @endif

        @if (isset($reference['reference_url']) && $referenceLabel !== null)
            <div>
                <flux:link :href="$reference['reference_url']" target="_blank" rel="noopener noreferrer" icon:trailing="arrow-top-right-on-square">
                    {{ __($referenceLabel) }}
                </flux:link>
            </div>
        @endif

        @if ($options->count() > 1)
            <details class="rounded-xl border border-zinc-200 bg-card p-5" data-test="compare-options"
                x-data="{ first: '{{ $options[0]['option']->id }}', second: '{{ $options[1]['option']->id }}' }">
                <summary class="cursor-pointer font-semibold text-ink">{{ __('Compare two options') }}</summary>
                <div class="mt-4 grid gap-5 sm:grid-cols-2">
                    @foreach (['first' => 'First option', 'second' => 'Second option'] as $side => $label)
                        <div class="min-w-0">
                            <label class="flex flex-col gap-1 font-medium">
                                {{ __($label) }}
                                <select x-model="{{ $side }}" class="min-h-11 rounded-lg border border-zinc-300 px-3 text-ink">
                                    @foreach ($options as $entry)
                                        <option value="{{ $entry['option']->id }}" :disabled="{{ $side === 'first' ? 'second' : 'first' }} === '{{ $entry['option']->id }}'">{{ $entry['option']->name }}</option>
                                    @endforeach
                                </select>
                            </label>
                            @foreach ($options as $entry)
                                @php
                                    $comparison = $entry['option'];
                                    $areas = $comparison->areas->reject(fn ($area) => $comparison->closets_out && $area->is_closet);
                                    $includedItems = $comparison->lineItems->filter(fn ($item, $index) => ! ($comparison->closets_out && $item->is_closet) && $entry['priced']->lineItems[$index]->isCounted);
                                @endphp
                                <div x-cloak x-show="{{ $side }} === '{{ $comparison->id }}'" class="mt-3 space-y-2">
                                    <span class="font-display text-2xl tabular-nums">{{ Money::format($entry['priced']->totalCents) }}</span>
                                    @if ($comparison->description)
                                        <p class="whitespace-pre-line text-sm">{{ $comparison->description }}</p>
                                    @endif
                                    @if ($areas->isNotEmpty())
                                        <p class="text-sm"><strong>{{ __('Rooms and areas') }}</strong><br>{{ $areas->pluck('name')->join(', ') }}</p>
                                    @endif
                                    @if ($includedItems->isNotEmpty())
                                        <p class="text-sm"><strong>{{ __('Included details') }}</strong><br>{{ $includedItems->pluck('name')->join(', ') }}</p>
                                    @endif
                                    <a class="text-sm text-wall-teal underline" href="#option-{{ $comparison->id }}">{{ __('View full option') }}</a>
                                </div>
                            @endforeach
                        </div>
                    @endforeach
                </div>
            </details>
        @endif

        @foreach ($options as $entry)
            @php
                $option = $entry['option'];
                $priced = $entry['priced'];
            @endphp
            <section
                id="option-{{ $option->id }}"
                wire:key="option-{{ $option->id }}"
                class="flex scroll-mt-24 flex-col gap-5 rounded-2xl border border-zinc-200 bg-card p-6 sm:p-8"
                data-test="option-{{ $option->id }}"
            >
                <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                    <div class="min-w-0 flex-1">
                        <flux:heading size="xl" level="2">{{ $option->name }}</flux:heading>
                        @if ($option->description)
                            <flux:text class="mt-2 whitespace-pre-line text-base">{{ $option->description }}</flux:text>
                        @endif
                    </div>
                    <div class="flex flex-col gap-1 sm:items-end sm:text-right">
                        <span class="text-3xl font-semibold tabular-nums text-ink" data-test="price-{{ $option->id }}">{{ Money::format($priced->totalCents) }}</span>
                        @foreach (array_filter($priced->discounts, fn (array $discount): bool => $discount['cents'] > 0) as $discount)
                            <span class="text-sm text-wall-teal" data-test="saving-{{ $option->id }}">{{ __(':name: :amount off', ['name' => $discount['discount']->name, 'amount' => Money::format($discount['cents'])]) }}</span>
                        @endforeach
                        @if ($priced->taxCents > 0)
                            <span class="text-sm text-zinc-600">{{ __('Tax included') }}</span>
                        @endif
                        @if ($this->canSign && $priced->totalCents > 0)
                            <flux:button
                                :href="route('leads.estimate.sign', [$leadId, $estimateId, $option->id, 'appointment' => $visitId])"
                                wire:navigate
                                variant="primary"
                                class="mt-2"
                                data-test="accept-{{ $option->id }}"
                            >{{ __('Accept this option') }}</flux:button>
                        @endif
                    </div>
                </div>

                {{-- Each room with its price (slice 40; decision 235). Never the rates, the paint or the hours. --}}
                @if ($option->areas->isNotEmpty())
                    <div class="flex flex-col gap-2" data-test="areas-{{ $option->id }}">
                        <flux:heading level="3">{{ __('Rooms and areas') }}</flux:heading>
                        <ul class="flex flex-col divide-y divide-zinc-200">
                            @foreach ($option->areas as $index => $area)
                                @continue($option->closets_out && $area->is_closet)
                                <li wire:key="area-{{ $area->id }}" class="flex items-start justify-between gap-4 py-2 first:pt-0 last:pb-0" data-test="area-{{ $area->id }}">
                                    <span class="min-w-0 font-medium text-ink">{{ $area->name }}</span>
                                    <span class="shrink-0 font-medium tabular-nums text-ink" data-test="area-price-{{ $area->id }}">{{ Money::format($priced->areas[$index]->totalCents()) }}</span>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                @if ($option->lineItems->isNotEmpty())
                    <div class="flex flex-col gap-3">
                        <flux:heading level="3">{{ __('Details') }}</flux:heading>
                        <ul class="flex flex-col gap-3">
                            @foreach ($option->lineItems as $index => $item)
                                @continue($option->closets_out && $item->is_closet)
                                <li wire:key="line-item-{{ $item->id }}" class="flex items-start justify-between gap-4">
                                    <div class="min-w-0">
                                        <span class="font-medium text-ink">{{ $item->name }}</span>
                                        @if ($item->description)
                                            <flux:text class="mt-0.5 whitespace-pre-line">{{ $item->description }}</flux:text>
                                        @endif
                                    </div>
                                    <span class="shrink-0 text-end font-medium tabular-nums text-ink" data-test="line-item-price-{{ $item->id }}">
                                        {{ Money::format($priced->lineItems[$index]->priceCents) }}
                                        @if (! $priced->lineItems[$index]->isCounted)
                                            <span class="block text-sm font-normal text-zinc-600">{{ __('Optional, not in the price') }}</span>
                                        @endif
                                    </span>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                {{-- How the rooms add up to the price, when a discount or tax comes between them. --}}
                @if ($priced->discountCents > 0 || $priced->taxCents > 0)
                    <dl class="grid grid-cols-[1fr_auto] gap-x-6 gap-y-1 border-t border-zinc-200 pt-4 text-sm" data-test="sums-{{ $option->id }}">
                        <dt class="text-zinc-600">{{ __('Rooms and details') }}</dt><dd class="text-end tabular-nums">{{ Money::format($priced->subtotalCents) }}</dd>
                        @foreach (array_filter($priced->discounts, fn (array $discount): bool => $discount['cents'] > 0) as $discount)
                            <dt class="text-wall-teal">{{ $discount['discount']->name }}</dt><dd class="text-end tabular-nums text-wall-teal">&minus;{{ Money::format($discount['cents']) }}</dd>
                        @endforeach
                        @if ($priced->taxCents > 0)
                            <dt class="text-zinc-600">{{ __('Tax') }}</dt><dd class="text-end tabular-nums">{{ Money::format($priced->taxCents) }}</dd>
                        @endif
                        <dt class="font-medium text-ink">{{ __('Price') }}</dt><dd class="text-end font-semibold tabular-nums text-ink">{{ Money::format($priced->totalCents) }}</dd>
                    </dl>
                @endif
            </section>
        @endforeach
        @php($visit = \App\Support\Sales\VisitContext::reportable($estimate->lead, $visitId, Auth::user()))
        @if ($visit !== null && ! $estimate->isSettled())
            <flux:button :href="route('leads.report', [$leadId, $visit, 'estimate' => $estimateId])" wire:navigate data-test="finish-presentation">{{ __('Finish presentation and return to staff view') }}</flux:button>
        @endif
    </main>
    @endif
</div>
