<?php

use App\Actions\Agreements\SignEmailedEstimate;
use App\Actions\Estimates\DeclineEstimateInvitation;
use App\Http\Controllers\DownloadEstimateController;
use App\Models\AgreementWording;
use App\Models\Estimate;
use App\Models\EstimateEmail;
use App\Support\Agreements\AgreementDetails;
use App\Support\Pricing\CustomerEstimateRows;
use App\Support\Pricing\EstimatePricing;
use Flux\Flux;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

return new #[Title('Your estimate')] #[Layout('layouts::presentation')] class extends Component {
    #[Locked]
    public int $deliveryId;

    /** @var list<string> */
    #[Locked]
    public array $selected = [];

    /** @var list<string>|null */
    #[Locked]
    public ?array $reviewSelection = null;

    #[Locked]
    public bool $signing = false;

    #[Locked]
    public ?int $reviewedTotalCents = null;

    #[Locked]
    public bool $accepted = false;

    #[Locked]
    public bool $confirmingDecline = false;

    #[Locked]
    public bool $declined = false;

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
        abort_if($this->accepted || $this->declined, 410);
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
        abort_if($this->reviewSelection !== null || $this->accepted, 403);
        $this->resetValidation();
        $this->selected = $this->selectionWith($this->estimate, $this->selected, $key, $add);
        unset($this->canSign, $this->entry, $this->rows);
    }

    /**
     * @param  list<string>  $current
     * @return list<string>
     */
    private function selectionWith(Estimate $estimate, array $current, string $key, bool $add): array
    {
        $selection = array_values(array_diff($current, [$key]));
        if ($add) {
            $selection[] = $key;
        }

        sort($selection);
        $estimate->options->sole()->previewExtras($selection);

        return $selection;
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

    /** Trial choices in the dialog must not change the estimate behind it. */
    #[Computed]
    public function reviewEstimate(): Estimate
    {
        abort_if($this->reviewSelection === null, 403);
        $estimate = $this->delivery->reviewableEstimate();
        $estimate->options->sole()->previewExtras($this->reviewSelection);

        return $estimate;
    }

    #[Computed]
    public function reviewPrice(): \App\Support\Pricing\PricedEstimate
    {
        return app(EstimatePricing::class)->price($this->reviewEstimate, $this->reviewEstimate->options->sole());
    }

    #[Computed]
    public function canAccept(): bool
    {
        return $this->reviewSelection !== null && SignEmailedEstimate::eligible($this->delivery, $this->reviewSelection);
    }

    /** @return array<string, mixed> */
    #[Computed]
    public function details(): array
    {
        $estimate = $this->reviewEstimate;
        $option = $estimate->options->sole();
        $option->total_cents = $this->reviewPrice->totalCents;

        return app(AgreementDetails::class)->for($estimate->lead, $estimate, $option,
            $estimate->proposal->property->address ?? $estimate->lead->property?->address);
    }

    public function requestDecline(): void
    {
        abort_if($this->reviewSelection !== null || $this->accepted || $this->declined, 403);
        $this->confirmingDecline = true;
        Flux::modal('decline-estimate')->show();
    }

    public function cancelDecline(): void
    {
        $this->confirmingDecline = false;
        $this->dispatch('estimate-decline-cancelled');
    }

    public function confirmDecline(DeclineEstimateInvitation $decline): void
    {
        abort_unless($this->confirmingDecline && $this->reviewSelection === null && ! $this->accepted, 403);
        $decline->handle($this->estimate, $this->deliveryId);
        $this->confirmingDecline = false;
        $this->declined = true;
        unset($this->delivery, $this->estimate);
        $this->js('window.scrollTo(0, 0)');
    }

    public function downloadEstimate(DownloadEstimateController $download, EstimatePricing $pricing): StreamedResponse
    {
        abort_if($this->accepted, 410);
        $estimate = $this->estimate;
        $pdf = $download($estimate->lead, $estimate, $this->entry['option'], 'estimate', $pricing);

        return response()->streamDownload(
            fn () => $pdf->sendContent(),
            'banana-estimate-'.$estimate->id.'.pdf',
            ['Content-Type' => 'application/pdf'],
        );
    }

    public function reviewAgreement(): void
    {
        abort_unless(! $this->accepted && ! $this->confirmingDecline && $this->reviewSelection === null && $this->canSign, 403);
        $this->resetValidation();
        $this->reset('signerName', 'agreed');
        $this->reviewSelection = $this->selected;
        $this->signing = $this->rows['optional'] === [] && $this->rows['added'] === [];
        $this->reviewedTotalCents = $this->signing ? $this->reviewPrice->totalCents : null;
        Flux::modal('accept-estimate')->show();
    }

    public function chooseReviewExtra(string $key, bool $add): void
    {
        abort_if($this->reviewSelection === null || $this->signing, 403);
        $this->reviewSelection = $this->selectionWith($this->reviewEstimate, $this->reviewSelection, $key, $add);
        unset($this->canAccept, $this->reviewPrice, $this->details);
    }

    public function continueToSignature(): void
    {
        abort_unless(! $this->signing && $this->canAccept, 403);
        $this->reset('signerName', 'agreed');
        $this->signing = true;
        $this->reviewedTotalCents = $this->reviewPrice->totalCents;
    }

    public function backToOptions(): void
    {
        abort_unless($this->signing && $this->reviewSelection !== null, 403);
        $this->resetValidation();
        $this->reset('signing', 'reviewedTotalCents', 'signerName', 'agreed');
    }

    public function backToEstimate(): void
    {
        $this->resetValidation();
        $this->reset('reviewSelection', 'signing', 'reviewedTotalCents', 'signerName', 'agreed');
        Flux::modal('accept-estimate')->close();
    }

    public function sign(mixed $signature, SignEmailedEstimate $action): void
    {
        $this->accept($signature, $action, typed: false);
    }

    public function signTyped(SignEmailedEstimate $action): void
    {
        $this->accept([], $action, typed: true);
    }

    private function accept(mixed $signature, SignEmailedEstimate $action, bool $typed): void
    {
        abort_unless(! $this->accepted && $this->signing && $this->reviewSelection !== null && $this->canAccept, 403);
        try {
            $action->handle($this->delivery, $this->reviewSelection, $this->signerName, $this->agreed,
                $signature, request()->ip(), request()->userAgent(), $this->reviewedTotalCents ?? abort(409), $typed);
        } catch (ValidationException $exception) {
            $errors = array_intersect_key($exception->errors(), array_flip(['signerName', 'agreed', 'signature']));
            throw ValidationException::withMessages($errors ?: ['signature' => __('We could not confirm this estimate. Please contact your estimator.')]);
        }
        $this->accepted = true;
        $this->reset('reviewSelection', 'signing', 'reviewedTotalCents', 'signerName', 'agreed');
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
    @elseif ($declined)
        <main class="mx-auto flex max-w-xl flex-col items-center gap-5 px-6 py-20 text-center" data-test="estimate-declined">
            <flux:icon.check-circle class="size-14 text-teal-600" />
            <h1 class="text-2xl font-semibold">{{ __('Estimate declined') }}</h1>
            <p>{{ __('We recorded your decision and closed this link. If you change your mind, please reply to your estimator.') }}</p>
        </main>
    @else
        @php
            $estimate = $this->estimate;
            $reference = $estimate->homeowner_presentation ?? [];
            $scope = array_intersect_key($reference, Estimate::PRESENTATION_SCOPE);
            $referenceLabel = Estimate::PRESENTATION_REFERENCES[$reference['reference_kind'] ?? ''] ?? null;
        @endphp
        @include('partials.estimate-preview', ['entry' => $this->entry, 'delivery' => $this->delivery, 'composerPreview' => true])

        <flux:modal name="accept-estimate" :closable="false" :dismissible="false" class="quote-dialog quote-agreement quote-accept wrap-anywhere"
            aria-label="{{ __('Accept your estimate') }}" wire:cancel="backToEstimate"
            x-data="{ expanded: false, breakdown: false }" x-on:close="expanded = breakdown = false">
            @if ($signing)
                <div wire:key="review" class="accept-signature">
                    <header class="flex min-h-14 items-center justify-between gap-3 border-b border-(--quote-border) ps-4 pe-3">
                        <h2 class="text-lg font-medium">{{ __('Accept Estimate') }}</h2>
                        <button type="button" wire:click="backToEstimate" wire:loading.attr="disabled" x-init="$nextTick(() => $el.focus())" autofocus
                                aria-label="{{ __('Close') }}" class="grid size-8 place-items-center rounded text-slate-600 hover:bg-slate-100" data-test="cancel-accept">
                            <flux:icon.x-mark class="size-5" />
                        </button>
                    </header>
                    @if ($this->wording && $this->canAccept)
                        @include('partials.agreement-signature', ['online' => true])
                    @else
                        <p role="alert">{{ __('Please contact your estimator to confirm the final price.') }}</p>
                    @endif
                </div>
            @elseif ($reviewSelection !== null)
                @include('partials.estimate-acceptance', [
                    'price' => $this->reviewPrice,
                    'choices' => CustomerEstimateRows::for($this->reviewEstimate->options->sole(), $this->reviewPrice),
                ])
            @endif
        </flux:modal>

        <x-confirmation-modal name="decline-estimate" :estimate-dialog="true"
            :title="__('Decline Estimate?')"
            :description="__('Your estimator will see that you declined this estimate. This link will close and you will need a new one to review the estimate again.')"
            action="confirmDecline" :confirm-label="__('Decline Estimate')" confirm-test="confirm-decline"
            :confirm-disabled="! $confirmingDecline" x-on:close="if ($wire.confirmingDecline) $wire.cancelDecline()" />
    @endif
</div>
