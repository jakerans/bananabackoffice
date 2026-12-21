<?php

use App\Actions\Agreements\SignEmailedEstimate;
use App\Models\AgreementWording;
use App\Models\Estimate;
use App\Models\EstimateEmail;
use App\Support\Agreements\AgreementDetails;
use App\Support\Pricing\CustomerEstimateRows;
use App\Support\Pricing\EstimatePricing;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

return new #[Title('Your estimate')] #[Layout('layouts::presentation')] class extends Component {
    #[Locked]
    public int $deliveryId;

    /** @var list<string> */
    #[Locked]
    public array $selected = [];

    #[Locked]
    public bool $signing = false;

    #[Locked]
    public bool $accepted = false;

    public string $signerName = '';

    public bool $agreed = false;

    public function mount(EstimateEmail $delivery): void
    {
        abort_unless(request()->routeIs('customer.estimate') && request()->hasValidSignature(), 403);
        $this->deliveryId = $delivery->id;
        $this->selected = $this->estimate->options->sole()->selectedExtras();
        EstimateEmail::query()->whereKey($delivery->id)->whereNull('opened_at')->update(['opened_at' => now()]);
    }

    public function hydrate(): void
    {
        abort_if($this->accepted, 410);
        $this->estimate->options->sole()->previewExtras($this->selected);
    }

    #[Computed]
    public function delivery(): EstimateEmail
    {
        return EstimateEmail::query()->findOrFail($this->deliveryId);
    }

    #[Computed]
    public function estimate(): Estimate
    {
        return $this->delivery->reviewableEstimate();
    }

    #[Computed]
    public function wording(): ?AgreementWording
    {
        return AgreementWording::current();
    }

    #[Computed]
    public function canSign(): bool
    {
        return SignEmailedEstimate::eligible($this->delivery, $this->selected);
    }

    public function chooseExtra(string $key, bool $add): void
    {
        abort_if($this->signing || $this->accepted, 403);
        $this->resetValidation();
        $selection = array_values(array_diff($this->selected, [$key]));
        if ($add) {
            $selection[] = $key;
        }

        sort($selection);
        $this->estimate->options->sole()->previewExtras($selection);
        $this->selected = $selection;
        unset($this->canSign, $this->entry, $this->rows);
    }

    /** @return array{option: \App\Models\EstimateOption, priced: \App\Support\Pricing\PricedEstimate, stale: bool, changed: bool} */
    #[Computed]
    public function entry(): array
    {
        $option = $this->estimate->options->sole();
        $option->previewExtras($this->selected);

        return ['option' => $option, 'priced' => app(EstimatePricing::class)->price($this->estimate, $option),
            'stale' => false, 'changed' => false];
    }

    /** @return array<string, list<array{key: string, title: string, description: string|null, cents: int}>> */
    #[Computed]
    public function rows(): array
    {
        return CustomerEstimateRows::for($this->entry['option'], $this->entry['priced']);
    }

    /** @return array<string, mixed> */
    #[Computed]
    public function details(): array
    {
        $estimate = $this->estimate;
        $option = $this->entry['option'];
        $option->total_cents = $this->entry['priced']->totalCents;

        return app(AgreementDetails::class)->for($estimate->lead, $estimate, $option,
            $estimate->proposal->property->address ?? $estimate->lead->property?->address);
    }

    public function reviewAgreement(): void
    {
        abort_unless(! $this->accepted && $this->canSign, 403);
        $this->resetValidation();
        $this->signing = true;
        $this->js('window.scrollTo(0, 0)');
    }

    public function backToEstimate(): void
    {
        $this->resetValidation();
        $this->reset('signing', 'signerName', 'agreed');
        $this->js('window.scrollTo(0, 0)');
    }

    public function sign(mixed $signature, SignEmailedEstimate $action): void
    {
        abort_unless(! $this->accepted && $this->signing && $this->canSign, 403);
        try {
            $action->handle($this->delivery, $this->selected, $this->signerName, $this->agreed,
                $signature, request()->ip(), request()->userAgent());
        } catch (ValidationException $exception) {
            $errors = array_intersect_key($exception->errors(), array_flip(['signerName', 'agreed', 'signature']));
            throw ValidationException::withMessages($errors ?: ['signature' => __('We could not confirm this estimate. Please contact your estimator.')]);
        }
        $this->accepted = true;
        $this->reset('signing', 'signerName', 'agreed');
        $this->js('window.scrollTo(0, 0)');
    }
}; ?>

<div class="quote-customer min-h-dvh bg-white" data-test="customer-estimate">
    @if ($accepted)
        <main class="mx-auto flex max-w-xl flex-col items-center gap-5 px-6 py-20 text-center" data-test="estimate-accepted">
            <flux:icon.check-circle class="size-14 text-teal-600" />
            <h1 class="text-2xl font-semibold">{{ __('Estimate accepted') }}</h1>
            <p>{{ __('Thank you for choosing Banana Painting. Your signed agreement has been recorded.') }}</p>
        </main>
    @elseif ($signing)
        <main class="quote-agreement mx-auto flex max-w-[994px] flex-col gap-4 px-4 py-6 wrap-anywhere lg:px-5" wire:key="review">
            <header class="flex items-center justify-between gap-2">
                <flux:button wire:click="backToEstimate" variant="ghost" icon="arrow-left">{{ __('Back') }}</flux:button>
                <h1 class="text-xl font-semibold">{{ __('Accept Estimate') }}</h1>
            </header>
            <x-agreement.summary :details="$this->details" />
            @if ($this->wording && $this->canSign)
                <x-agreement.wording :wording="$this->wording" class="rounded-2xl border border-slate-200 p-5 sm:p-8" />
                @include('partials.agreement-signature', ['online' => true])
            @else
                <p role="alert">{{ __('Please contact your estimator to confirm the final price.') }}</p>
            @endif
        </main>
    @else
        @php
            $estimate = $this->estimate;
            $reference = $estimate->homeowner_presentation ?? [];
            $scope = array_intersect_key($reference, Estimate::PRESENTATION_SCOPE);
            $referenceLabel = Estimate::PRESENTATION_REFERENCES[$reference['reference_kind'] ?? ''] ?? null;
        @endphp
        @include('partials.estimate-preview', ['entry' => $this->entry, 'delivery' => $this->delivery, 'composerPreview' => true])
    @endif
</div>
