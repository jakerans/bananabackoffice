<?php

use App\Actions\Agreements\SignAgreement;
use App\Actions\QuickBooks\SyncEstimateToQuickBooks;
use App\Models\AgreementWording;
use App\Models\Appointment;
use App\Models\Estimate;
use App\Models\EstimateOption;
use App\Models\Lead;
use App\Models\User;
use App\Support\Agreements\AgreementDetails;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Lang;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The customer signs the agreement for the option they chose
 * (docs/slice-33-agreement-plan.md, step 33b; decisions 210 and 211), on the
 * salesperson's tablet, from "Accept this option" in the presentation: what
 * they are buying, the price and the deposit due, the wording with its
 * sections, then their name, a tick and their signature.
 *
 * Only at the Lead's appointment going on that day, by its salesperson or a
 * manager. Signing sells the estimate for that option; SignAgreement checks
 * all of it again as it saves.
 */
return new #[Title('Customer agreement')] #[Layout('layouts::presentation')] class extends Component {
    #[Locked]
    public int $leadId;

    #[Locked]
    public int $estimateId;

    #[Locked]
    public int $optionId;

    /** The Lead's lifecycle revision when the page was opened, so it refuses a Lead that has changed since. */
    #[Locked]
    public int $knownLifecycleVersion = 0;

    /** @var array<string, string> */
    #[Locked]
    public array $reviewedScope = [];

    #[Locked]
    public string $reviewedVersion;

    public string $signerName = '';

    public bool $agreed = false;

    /** Why the tax could not be checked with QuickBooks, when it could not (slice 38, step 38b). */
    #[Locked]
    public ?string $taxWaiting = null;

    #[Locked]
    public ?int $visitId = null;

    /** @var array<string, int|string> */
    #[Locked]
    public array $returnContext = [];

    public function mount(Lead $lead, Estimate $estimate, EstimateOption $option): void
    {
        $this->visitId = \App\Support\Sales\VisitContext::fromEstimateQuery($lead, $estimate);
        $this->returnContext = app(\App\Support\Navigation\Shell::class)->estimateReturnContext();
        $this->leadId = $lead->id;
        $this->estimateId = $estimate->id;
        $this->optionId = $option->id;
        $this->knownLifecycleVersion = (int) $lead->lifecycle_version;
        $this->reviewedScope = $estimate->presentationScope();

        $this->checkTax();
        $this->reviewedVersion = $this->option->scopeVersion();
    }

    public function hydrate(): void
    {
        $this->authorize('view', $this->estimate);
        if ($this->visitId !== null) {
            abort_unless(\App\Support\Sales\VisitContext::estimateVisit($this->estimate->lead, $this->estimate, $this->visitId) === $this->visitId, 404);
        }
    }

    /**
     * Before the customer signs, QuickBooks sees the estimate as it is now, so the tax signed for is QuickBooks'.
     */
    private function checkTax(): void
    {
        if (Auth::user()?->can('update', $this->estimate) !== true) {
            return;
        }

        $this->taxWaiting = app(SyncEstimateToQuickBooks::class)->bringUpToDate($this->estimate, $this->user());

        unset($this->estimate, $this->option, $this->details, $this->unavailable);
    }

    #[Computed]
    public function lead(): Lead
    {
        return Lead::query()->with(['location', 'property'])->findOrFail($this->leadId);
    }

    #[Computed]
    public function estimate(): Estimate
    {
        return Estimate::query()->with(['discounts', 'proposal.property'])->where('lead_id', $this->leadId)->findOrFail($this->estimateId);
    }

    #[Computed]
    public function option(): EstimateOption
    {
        return EstimateOption::query()->where('estimate_id', $this->estimateId)->findOrFail($this->optionId);
    }

    #[Computed]
    public function wording(): ?AgreementWording
    {
        return AgreementWording::current();
    }

    #[Computed]
    public function appointment(): ?Appointment
    {
        return $this->visitId === null ? null : SignAgreement::appointmentFor($this->lead, $this->user(), $this->visitId);
    }

    /**
     * Why the customer cannot sign here now, if they cannot.
     */
    #[Computed]
    public function unavailable(): ?string
    {
        return match (true) {
            $this->estimate->isSettled() => Lang::string('This estimate is already :result.', ['result' => mb_strtolower($this->estimate->proposal->result->label())]),
            $this->wording === null => Lang::string('There is no agreement wording yet. The Owner adds it in Pricing Settings.'),
            $this->appointment === null => Lang::string('The customer signs during the appointment, on its day. Otherwise mark the sale on the Lead\'s Estimates card.'),
            $this->option->total_cents <= 0 => Lang::string('This option has no price yet.'),
            $this->taxWaiting !== null => Lang::string('The tax has to come back from QuickBooks before signing. :why', ['why' => $this->taxWaiting]),
            default => null,
        };
    }

    /**
     * @return array<string, mixed>
     */
    #[Computed]
    public function details(): array
    {
        $property = $this->estimate->proposal->property->address ?? $this->lead->property?->address;

        return app(AgreementDetails::class)->for($this->lead, $this->estimate, $this->option, $property);
    }

    /**
     * @param  mixed  $signature  The lines drawn in the box.
     */
    public function sign(mixed $signature, SignAgreement $signAgreement): void
    {
        $this->resetValidation();

        if ($this->visitId === null) {
            $this->addError('signature', __('Open the estimate for its own visit before signing.'));

            return;
        }

        if ($this->reviewedVersion !== $this->option->scopeVersion()) {
            $this->addError('signature', __('The work or price changed. Reload this agreement and review it before signing.'));

            return;
        }

        $this->checkTax();

        if ($this->taxWaiting !== null) {
            return;
        }

        $agreement = $signAgreement->handle(
            $this->lead,
            $this->estimate,
            $this->option,
            $this->signerName,
            $this->agreed,
            $signature,
            $this->user(),
            request()->ip(),
            request()->userAgent(),
            $this->knownLifecycleVersion,
            $this->reviewedScope,
            $this->visitId,
            $this->reviewedVersion,
        );

        Flux::toast(variant: 'success', text: __('Signed. The estimate is sold for :option, and the Project is made.', ['option' => $this->option->name]));

        $this->redirectRoute('leads.agreement', [$this->leadId, $agreement->id], navigate: true);
    }

    private function user(): User
    {
        /** @var User $user */
        $user = Auth::user();

        return $user;
    }
}; ?>

<div class="quote-customer homeowner-page flex min-h-screen flex-col bg-cream wrap-anywhere" data-test="agreement-signing">
    <div class="mx-auto flex w-full max-w-[994px] items-center justify-between gap-3 border-b border-zinc-200 px-4 py-4 sm:px-5">
        <img class="w-36 max-w-[44%]" src="{{ asset('images/banana-painting-horizontal.png') }}" alt="{{ __('Banana Painting') }}">
        <span class="text-sm font-semibold">{{ __('Estimate #:id', ['id' => $estimateId]) }}</span>
    </div>
    <main class="quote-agreement mx-auto flex w-full max-w-[994px] flex-col gap-4 px-4 pb-10 sm:px-5">
        <x-agreement.steps :step="2" :deposit="$this->details['deposit_cents'] > 0" />
        <header class="flex flex-col items-start gap-3">
            <flux:button
                :href="route('leads.estimate.present', [$leadId, $estimateId, 'appointment' => $visitId, ...$returnContext])"
                wire:navigate
                variant="ghost"
                size="sm"
                icon="arrow-left"
                class="-ms-3"
                data-test="back-to-presentation"
            >{{ __('Back to estimate') }}</flux:button>
            <h1 class="homeowner-title">{{ __('Customer agreement') }}</h1>
        </header>

        @if ($this->unavailable !== null)
            <flux:callout icon="information-circle" color="amber" data-test="sign-unavailable">
                <flux:callout.text>{{ $this->unavailable }}</flux:callout.text>
                @if ($taxWaiting !== null)
                    <x-slot name="actions">
                        <flux:button size="sm"
                            :href="route('leads.estimate.sign', [$leadId, $estimateId, $optionId, 'appointment' => $visitId, ...$returnContext])"
                            data-test="retry-quickbooks-tax"
                        >{{ __('Try again') }}</flux:button>
                    </x-slot>
                @endif
            </flux:callout>
        @endif

        <x-agreement.summary :details="$this->details" />

        {{-- Agreeing is at the top too, and goes straight to the signature (slice 40; the first walkthrough). --}}
        @if ($this->wording !== null && $this->unavailable === null)
            <div class="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-zinc-200 bg-card p-4 sm:px-8" data-test="agree-at-top">
                <flux:text class="min-w-56 flex-1">{{ __('The terms are below, to read in full. When you are ready:') }}</flux:text>
                <flux:button
                    type="button"
                    variant="primary"
                    icon:trailing="arrow-down"
                    class="h-auto! min-h-11 max-w-full whitespace-normal! py-2 text-center"
                    x-on:click="$wire.agreed = true; document.getElementById('sign-to-accept').scrollIntoView({ behavior: 'smooth' })"
                    data-test="agree-and-sign"
                >{{ __('I have read and agree to the terms below') }}</flux:button>
            </div>
        @endif

        @if ($this->wording !== null)
            <x-agreement.wording :wording="$this->wording" class="rounded-2xl border border-zinc-200 bg-card p-6 sm:p-8" />
        @endif

        @if ($this->unavailable === null)
            @include('partials.agreement-signature')
        @endif
    </main>
</div>
