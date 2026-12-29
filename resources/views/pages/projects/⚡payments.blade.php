<?php

use App\Actions\Projects\RecordPayments;
use App\Actions\Projects\ReviewBankTransfer;
use App\Actions\QuickBooks\DeliverQuickBooksInvoice;
use App\Actions\QuickBooks\FinalizeSaleInQuickBooks;
use App\Actions\QuickBooks\MakeFinalInvoiceInQuickBooks;
use App\Actions\QuickBooks\ReadPaymentsFromQuickBooks;
use App\Enums\ProjectProductionState;
use App\Models\Project;
use App\Models\ProjectInvoice;
use App\Models\ProjectPayment;
use App\Support\Money;
use App\Support\Projects\JobJourneyStep;
use App\Support\Projects\Payments;
use App\Support\Projects\ProjectQueueReturn;
use App\Support\Projects\RoughTimeframe;
use App\Support\QuickBooks\QuickBooksUnavailable;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * A Project's payments (docs/slice-17-customer-payments-plan.md, step 17a;
 * decision 162): the deposit and final invoices as QuickBooks sent them, the
 * payments against each, the balance, and the payment state.
 *
 * Everyone who may see the Project reads it. Its Production Manager, a
 * manager there or Finance records invoices and payments; Finance approves
 * cash and check, and reverses a payment.
 */
return new class extends Component
{
    use WithFileUploads;

    #[Locked]
    public int $projectId;

    #[Locked]
    public ?int $journeyAccountId = null;

    /** @var array<string, string> */
    #[Locked]
    public array $queueContext = [];

    public string $invoiceKind = '';

    public string $invoiceNumber = '';

    public string $invoiceAmount = '';

    public string $invoiceSentOn = '';

    #[Locked]
    public ?int $voidingInvoiceId = null;

    public string $invoiceReason = '';

    #[Locked]
    public ?int $paymentInvoiceId = null;

    public string $paymentAmount = '';

    public string $paymentMethod = '';

    public string $paymentReceivedOn = '';

    public string $paymentReference = '';

    /** @var TemporaryUploadedFile|null The receipt, for cash and check. */
    public $paymentReceipt = null;

    #[Locked]
    public ?int $paymentId = null;

    public bool $paymentFailed = false;

    #[Locked]
    public ?int $transferId = null;

    #[Locked]
    public string $transferDecision = '';

    public string $paymentReason = '';

    /** A smaller deposit, or none, and why (step 17b). */
    public string $depositAmount = '';

    public string $depositReason = '';

    /** A note about a contact with the customer about the balance (step 17c). */
    public string $contactNote = '';

    public bool $requestInvoiceEmail = false;

    public string $requestedEmail = '';

    #[Locked]
    public ?int $contactInvoiceId = null;

    #[Locked]
    public ?int $reviewInvoiceId = null;

    #[Locked]
    public ?int $reviewAttemptId = null;

    #[Locked]
    public ?bool $reviewSent = null;

    /**
     * A change order was signed (slice 18): the final invoice's suggestion
     * follows the contract total.
     */
    #[On('project-readiness-changed')]
    #[On('project-job-costing-changed')]
    #[On('project-payments-changed')]
    public function refresh(): void
    {
        unset($this->project, $this->standing, $this->nextOwner, $this->invoices, $this->quickBooksDeposit, $this->quickBooksFinal, $this->checksQuickBooks);
    }

    /** @param  array<string, mixed>  $queueContext */
    public function mount(Project $project, array $queueContext = [], ?int $journeyAccountId = null): void
    {
        $this->authorize('view', $project);

        $this->projectId = $project->id;
        $this->journeyAccountId = $journeyAccountId;
        $this->queueContext = ProjectQueueReturn::parameters($queueContext, Auth::user());
    }

    /**
     * A field that was refused and has since been changed no longer shows its
     * refusal.
     */
    public function updated(string $property): void
    {
        if ($property === 'paymentMethod') {
            $this->paymentFailed = false;
        }
        $this->resetValidation($property);
    }

    #[Computed]
    public function project(): Project
    {
        $project = Project::query()->with('location')->findOrFail($this->projectId);
        $this->authorize('view', $project);
        if ($this->journeyAccountId !== null) {
            $this->authorize('viewOnJourney', [$project, $this->journeyAccountId]);
        }

        return $project;
    }

    #[Computed]
    public function standing(): Payments
    {
        return Payments::for($this->project);
    }

    /**
     * Every invoice, voided ones too, with every payment, the earliest first.
     *
     * @return Collection<int, ProjectInvoice>
     */
    #[Computed]
    public function invoices(): Collection
    {
        return $this->project->invoices()->with(['payments.receipts'])->get();
    }

    /** @return array{action: string, owner: string, url: ?string}|null */
    #[Computed]
    public function nextOwner(): ?array
    {
        $project = $this->project;
        $state = $this->standing->state();

        if ($state === Payments::PAID_IN_FULL) {
            $cost = JobJourneyStep::costingStep($project, Auth::user(), $this->standing);
            if ($cost !== null && $cost['url'] !== null) {
                $cost['url'] = ProjectQueueReturn::carry($cost['url'], $this->queueContext);
            }

            return $cost;
        }

        if ($project->isCancelled() || $project->awaiting_deposit || $project->production_state !== ProjectProductionState::NewFromSales
            || ! in_array($state, [Payments::DEPOSIT_PAID, Payments::NO_DEPOSIT], true)) {
            return null;
        }

        $next = JobJourneyStep::for($project, Auth::user());
        if ($next['url'] !== null) {
            $next['url'] = ProjectQueueReturn::carry($next['url'], $this->queueContext);
        }

        return $next;
    }

    #[Computed]
    public function mayRecord(): bool
    {
        return Gate::allows('recordPayments', $this->project);
    }

    #[Computed]
    public function mayApprove(): bool
    {
        return Gate::allows('approvePayments', $this->project);
    }

    #[Computed]
    public function mayChangeDeposit(): bool
    {
        return Gate::allows('changeDeposit', $this->project);
    }

    /** @return array{name: string, phone: ?string} */
    #[Computed]
    public function followUpCall(): array
    {
        $job = $this->project;
        $person = $job->contact ?? $job->lead->contact;
        if ($person?->isArchived()) {
            $person = null;
        }
        if ($person === null && Auth::user()->can('view', $job->account)) {
            $person = $job->account->contactLinks()->where('is_primary', true)->whereNull('archived_at')
                ->whereHas('contact', fn ($query) => $query->whereNull('archived_at'))->with('contact')->first()?->contact;
        }

        $phone = $person->phone_normalized ?? $person->phone ?? $person->alternate_phone_normalized ?? $person?->alternate_phone;
        if (filled($phone)) {
            return ['name' => $person->first_name ?: ($person->fullName() ?? $job->account->display_name), 'phone' => $phone];
        }

        return [
            'name' => filled($job->lead->inquiry_name) ? \Illuminate\Support\Str::before($job->lead->inquiry_name, ' ') : $job->account->display_name,
            'phone' => $job->lead->inquiry_phone_normalized ?? $job->lead->inquiry_phone,
        ];
    }

    public function openContact(?int $invoiceId = null): void
    {
        $this->authorize('recordPayments', $this->project);

        $this->contactInvoiceId = $this->standing->final()->id ?? abort(409, __('This invoice was changed since. Reload the page.'));
        abort_if($invoiceId !== null && $this->contactInvoiceId !== $invoiceId, 409, __('This invoice was changed since. Reload the page.'));
        $this->contactNote = '';
        $this->requestInvoiceEmail = false;
        $this->requestedEmail = $this->project->billingEmail() ?? '';
        $this->resetValidation();

        Flux::modal('collection-contact')->show();
    }

    public function saveContact(RecordPayments $recordPayments): void
    {
        $recordPayments->recordContact($this->project, $this->contactNote, Auth::user(), $this->contactInvoiceId ?? abort(409), $this->requestInvoiceEmail ? $this->requestedEmail : null);

        $this->contactInvoiceId = null;
        $this->done('collection-contact', $this->requestInvoiceEmail ? __('Email delivery requested.') : __('Contact recorded.'));
    }

    public function openDeposit(): void
    {
        $this->authorize('changeDeposit', $this->project);

        $this->depositAmount = number_format($this->standing->requiredDepositCents() / 100, 2, '.', '');
        $this->depositReason = '';
        $this->resetValidation();

        Flux::modal('project-deposit')->show();
    }

    public function saveDeposit(RecordPayments $recordPayments): void
    {
        $recordPayments->changeDeposit($this->project, $this->depositAmount, $this->depositReason, Auth::user());

        $this->done('project-deposit', __('Deposit changed.'));
    }

    public function openInvoice(string $kind): void
    {
        $this->authorize('recordPayments', $this->project);

        $standing = $this->standing;
        // The final invoice comes from the contract: the price sold and every signed change order (decision 166, question 4).
        $sold = $standing->contractCents();
        // A suggestion only, before tax (decision 162): the person records the total QuickBooks shows.
        $suggested = $kind === ProjectInvoice::KIND_DEPOSIT
            ? $standing->requiredDepositCents()
            : max(0, $sold - ($standing->deposit()->amount_cents ?? 0));

        $this->invoiceKind = $kind;
        $this->invoiceNumber = '';
        $this->invoiceAmount = $suggested > 0 ? number_format($suggested / 100, 2, '.', '') : '';
        $this->invoiceSentOn = RoughTimeframe::today($this->project->location)->toDateString();
        $this->resetValidation();

        Flux::modal('project-invoice')->show();
    }

    public function saveInvoice(RecordPayments $recordPayments): void
    {
        $recordPayments->recordInvoice($this->project, $this->invoiceKind, $this->invoiceNumber, $this->invoiceAmount, $this->invoiceSentOn, Auth::user());

        $this->done('project-invoice', __('Invoice recorded.'));
    }

    /**
     * Whether the deposit invoice can be made and emailed by QuickBooks from here (slice 38, step 38c).
     */
    #[Computed]
    public function quickBooksDeposit(): bool
    {
        $deposit = $this->standing->deposit();

        return Gate::allows('recordPayments', $this->project)
            && ! $deposit?->deliveryNeedsReview()
            && FinalizeSaleInQuickBooks::isAvailableFor($this->project)
            && ($deposit === null ? $this->standing->requiredDepositCents() > 0 : ($deposit->quickbooks_invoice_id !== null && $deposit->quickbooks_emailed_at === null));
    }

    /**
     * Have QuickBooks make the deposit invoice, if it is not made yet, and email it to the customer.
     */
    public function sendDepositInvoice(FinalizeSaleInQuickBooks $finalizeSaleInQuickBooks): void
    {
        $this->resetValidation();

        try {
            $invoice = $finalizeSaleInQuickBooks->handle($this->project, Auth::user());
        } catch (QuickBooksUnavailable $unavailable) {
            $this->refresh();
            $this->addError('quickBooksDeposit', $unavailable->getMessage());

            return;
        }

        $this->refresh();
        $this->dispatch('project-payments-changed');

        Flux::toast(variant: 'success', text: $invoice?->quickbooks_emailed_at !== null
            ? __('QuickBooks emailed deposit invoice :number to the customer.', ['number' => $invoice->number])
            : __('The deposit invoice is in QuickBooks. The customer has no email address to send it to.'));
    }

    /**
     * Whether the final invoice can be made and emailed by QuickBooks from here (slice 38, step 38d).
     */
    #[Computed]
    public function quickBooksFinal(): bool
    {
        return Gate::allows('recordPayments', $this->project) && MakeFinalInvoiceInQuickBooks::isAvailableFor($this->project, $this->standing);
    }

    /**
     * Whether QuickBooks holds an invoice of this job that Backoffice made there, so its payments can be checked.
     */
    #[Computed]
    public function checksQuickBooks(): bool
    {
        return Gate::allows('recordPayments', $this->project)
            && FinalizeSaleInQuickBooks::isAvailableFor($this->project)
            && $this->standing->invoices->contains(fn (ProjectInvoice $invoice): bool => $invoice->quickbooks_invoice_id !== null);
    }

    public function openFinal(): void
    {
        $this->authorize('recordPayments', $this->project);
        $this->resetValidation();

        Flux::modal('make-final-invoice')->show();
    }

    /**
     * Have QuickBooks make the final invoice, work out its tax, and email it to the customer.
     */
    public function makeFinalInvoice(MakeFinalInvoiceInQuickBooks $makeFinalInvoiceInQuickBooks): void
    {
        $this->resetValidation();

        try {
            $invoice = $makeFinalInvoiceInQuickBooks->handle($this->project, Auth::user());
        } catch (QuickBooksUnavailable $unavailable) {
            $this->refresh();
            $this->addError('quickBooksFinal', $unavailable->getMessage());

            return;
        }

        if ($invoice->deliveryNeedsReview()) {
            $this->done('make-final-invoice', __('Final invoice #:number created. Check its email history in QuickBooks.', ['number' => $invoice->number]), 'warning');

            return;
        }

        $this->done('make-final-invoice', $invoice->quickbooks_emailed_at !== null
            ? __('QuickBooks emailed final invoice :number, :amount with tax, to the customer.', ['number' => $invoice->number, 'amount' => $invoice->amount()])
            : __('Final invoice :number, :amount with tax, is in QuickBooks. It has not been emailed to the customer.', ['number' => $invoice->number, 'amount' => $invoice->amount()]));
    }

    /**
     * Have QuickBooks email an invoice it has not emailed yet.
     */
    public function emailInvoice(int $invoiceId, MakeFinalInvoiceInQuickBooks $makeFinalInvoiceInQuickBooks): void
    {
        $this->resetValidation();

        $invoice = $this->standing->invoices->firstWhere('id', $invoiceId) ?? abort(409, __('This invoice was changed since. Reload the page.'));

        try {
            $sent = $makeFinalInvoiceInQuickBooks->email($this->project, $invoice, Auth::user());
        } catch (QuickBooksUnavailable $unavailable) {
            $this->refresh();
            $this->addError('quickBooksCheck', $unavailable->getMessage());

            return;
        }

        $this->refresh();

        Flux::toast(variant: $sent ? 'success' : 'warning', text: $sent
            ? __('QuickBooks emailed invoice :number to the customer.', ['number' => $invoice->number])
            : __('The customer has no email address to send it to.'));
    }

    public function openDeliveryReview(int $invoiceId, bool $sent): void
    {
        $invoice = $this->invoiceForReview($invoiceId);
        $this->resetValidation();
        $this->reviewInvoiceId = $invoice->id;
        $this->reviewAttemptId = $invoice->quickbooks_delivery_attempt_id;
        $this->reviewSent = $sent;

        Flux::modal('review-invoice-delivery')->show();
    }

    public function confirmDeliveryReview(DeliverQuickBooksInvoice $delivery): void
    {
        abort_if($this->reviewInvoiceId === null || $this->reviewAttemptId === null || $this->reviewSent === null, 409);
        $invoice = $this->invoiceForReview($this->reviewInvoiceId);
        abort_unless($invoice->quickbooks_delivery_attempt_id === $this->reviewAttemptId, 409, __('The email attempt changed. Check QuickBooks again.'));

        $this->resetValidation();
        $sent = $this->reviewSent;
        $attemptId = $this->reviewAttemptId;
        $this->reset('reviewInvoiceId', 'reviewAttemptId', 'reviewSent');

        try {
            $delivery->resolve($this->project, $invoice, Auth::user(), $attemptId, $sent);
        } catch (QuickBooksUnavailable $unavailable) {
            $this->refresh();
            Flux::modal('review-invoice-delivery')->close();
            $this->addError('deliveryReview', $unavailable->getMessage());

            return;
        }

        $this->done('review-invoice-delivery', $sent
            ? __('Invoice #:number marked as sent. No new email was sent.', ['number' => $invoice->number])
            : __('QuickBooks emailed invoice #:number to the original address.', ['number' => $invoice->number]));
    }

    private function invoiceForReview(int $invoiceId): ProjectInvoice
    {
        $this->authorize('view', $this->project);
        $invoice = $this->standing->invoices->firstWhere('id', $invoiceId);
        abort_unless($invoice?->deliveryNeedsReview(), 409, __('This invoice changed. Reload the page.'));
        abort_unless($invoice->canReviewDelivery(Auth::user(), $this->project), 403);

        return $invoice;
    }

    /**
     * Read the payments made in QuickBooks, and send it what was recorded here.
     */
    public function checkQuickBooks(ReadPaymentsFromQuickBooks $readPaymentsFromQuickBooks): void
    {
        $this->resetValidation();

        try {
            $found = $readPaymentsFromQuickBooks->handle($this->project, Auth::user());
        } catch (QuickBooksUnavailable $unavailable) {
            $this->refresh();
            $this->addError('quickBooksCheck', $unavailable->getMessage());

            return;
        }

        $this->refresh();
        $this->dispatch('project-payments-changed');

        Flux::toast(variant: 'success', text: $found['read'] + $found['removed'] + $found['sent'] === 0
            ? __('Nothing new in QuickBooks.')
            : __('QuickBooks checked: :read read from it, :removed removed, :sent sent to it.', $found));
    }

    public function openVoid(int $invoiceId): void
    {
        $this->authorize('recordPayments', $this->project);

        $this->voidingInvoiceId = $this->standing->invoices->firstWhere('id', $invoiceId)->id ?? abort(409, __('This invoice was changed since. Reload the page.'));
        $this->invoiceReason = '';
        $this->resetValidation();

        Flux::modal('void-invoice')->show();
    }

    public function voidInvoice(RecordPayments $recordPayments): void
    {
        $recordPayments->voidInvoice($this->project, $this->voidingInvoiceId ?? 0, $this->invoiceReason, Auth::user());

        $this->voidingInvoiceId = null;
        $this->done('void-invoice', __('Invoice voided.'));
    }

    public function openPayment(int $invoiceId): void
    {
        $this->authorize('recordPayments', $this->project);

        $invoice = $this->standing->invoices->firstWhere('id', $invoiceId) ?? abort(409, __('This invoice was changed since. Reload the page.'));
        $owed = $invoice->amount_cents - $this->standing->paidOnCents($invoice, withAwaiting: true);

        $this->paymentInvoiceId = $invoice->id;
        $this->paymentAmount = $owed > 0 ? number_format($owed / 100, 2, '.', '') : '';
        $this->paymentMethod = '';
        $this->paymentFailed = false;
        $this->paymentReceivedOn = RoughTimeframe::today($this->project->location)->toDateString();
        $this->paymentReference = '';
        $this->paymentReceipt = null;
        $this->resetValidation();

        Flux::modal('project-payment')->show();
    }

    public function savePayment(RecordPayments $recordPayments): void
    {
        $receipt = in_array($this->paymentMethod, ProjectPayment::NEEDS_APPROVAL, true) && $this->paymentReceipt instanceof TemporaryUploadedFile ? $this->paymentReceipt : null;

        $payment = $recordPayments->recordPayment($this->project, $this->paymentInvoiceId ?? 0, $this->paymentAmount, $this->paymentMethod, $this->paymentReceivedOn, $this->paymentReference, $receipt, Auth::user(), $this->paymentFailed);

        $this->paymentInvoiceId = null;
        $this->paymentReceipt = null;
        $this->done('project-payment', $payment->counts() ? __('Payment recorded.') : $payment->statusLabel());
    }

    public function openTransfer(int $id, string $decision): void
    {
        $this->authorize('approvePayments', $this->project);
        $this->transferId = $this->project->payments()->where('method', 'ach')->findOrFail($id)->id;
        abort_unless(in_array($decision, [ReviewBankTransfer::SETTLE, ReviewBankTransfer::RETURN, ReviewBankTransfer::RECONCILE], true), 404);
        $this->transferDecision = $decision;
        $this->resetValidation();
        Flux::modal('review-bank-transfer')->show();
    }

    public function confirmTransfer(ReviewBankTransfer $review): void
    {
        $review->handle($this->project, $this->transferId ?? 0, $this->transferDecision, Auth::user());
        $this->transferId = null;
        $this->done('review-bank-transfer', __('ACH review recorded.'));
    }

    public function openApprove(int $paymentId): void
    {
        $this->authorize('approvePayments', $this->project);

        $this->paymentId = $this->paymentOf($paymentId)->id;
        $this->resetValidation();

        Flux::modal('approve-payment')->show();
    }

    public function approvePayment(RecordPayments $recordPayments): void
    {
        $recordPayments->approvePayment($this->project, $this->paymentId ?? 0, Auth::user());

        $this->paymentId = null;
        $this->done('approve-payment', __('Payment approved.'));
    }

    public function openReverse(int $paymentId): void
    {
        $this->authorize('approvePayments', $this->project);

        $this->paymentId = $this->paymentOf($paymentId)->id;
        $this->paymentReason = '';
        $this->resetValidation();

        Flux::modal('reverse-payment')->show();
    }

    public function reversePayment(RecordPayments $recordPayments): void
    {
        $recordPayments->reversePayment($this->project, $this->paymentId ?? 0, $this->paymentReason, Auth::user());

        $this->paymentId = null;
        $this->done('reverse-payment', __('Payment reversed.'));
    }

    private function paymentOf(int $paymentId): ProjectPayment
    {
        return $this->standing->payments->firstWhere('id', $paymentId) ?? abort(409, __('This payment was changed since. Reload the page.'));
    }

    /**
     * Read everything again, tell the Project page, close the dialog and say
     * what was done.
     */
    private function done(string $modal, string $message, string $variant = 'success'): void
    {
        $this->refresh();

        $this->dispatch('project-payments-changed');
        Flux::modal($modal)->close();
        Flux::toast(variant: $variant, text: $message);
    }
}; ?>

<div class="flex min-w-0 flex-col gap-4 rounded-xl border border-zinc-200 bg-card p-4 wrap-anywhere sm:p-5" data-test="project-payments">
    @php
        $standing = $this->standing;
        $state = $standing->state();
        $deposit = $standing->deposit();
        $needsDepositInvoice = $state === Payments::DEPOSIT_DUE && $deposit === null;
        $showManualDeposit = $needsDepositInvoice && $this->mayRecord && ! $this->quickBooksDeposit;
        $finalStage = in_array($this->project->production_state, [ProjectProductionState::WorkComplete, ProjectProductionState::SignedOff], true);
        $mayRecord = $this->mayRecord;
        $billingEmail = $mayRecord ? $this->project->billingEmail() : null;
        $mayApprove = $this->mayApprove;
        $awaiting = $standing->awaitingApprovalCents();
        $paying = $paymentInvoiceId === null ? null : $standing->invoices->firstWhere('id', $paymentInvoiceId);
        $reviewable = $standing->invoices->filter(fn (ProjectInvoice $invoice): bool => $invoice->canReviewDelivery(Auth::user(), $this->project));
        $reviewing = $reviewable->firstWhere('id', $reviewInvoiceId);
        $transfer = $transferId === null ? null : $this->invoices->flatMap(fn (ProjectInvoice $invoice) => $invoice->payments)->firstWhere('id', $transferId);
        $chosenPayment = $paymentId === null ? null : $standing->payments->firstWhere('id', $paymentId);
    @endphp

    <div class="flex flex-wrap items-center justify-between gap-2">
        <flux:heading size="lg" level="2">{{ __('Payments') }}</flux:heading>
        <flux:badge :color="match ($state) { Payments::PAID_IN_FULL, Payments::DEPOSIT_PAID => 'emerald', Payments::NO_DEPOSIT => 'sky', default => 'amber' }" data-test="payment-state">{{ __(Payments::STATES[$state]) }}</flux:badge>
    </div>

    @php
        $change = $standing->depositChange;
        $next = $journeyAccountId === null ? $this->nextOwner : null;
    @endphp
    <div class="flex flex-wrap items-start justify-between gap-3 rounded-lg bg-zinc-50 p-3" data-test="deposit-asked">
        <div class="flex min-w-0 flex-1 basis-56 flex-col gap-1 text-sm wrap-anywhere">
            @if ($state === Payments::DEPOSIT_PAID && $deposit !== null)
                <strong class="text-base font-semibold text-ink">{{ __(':amount deposit verified', ['amount' => Money::format($standing->paidOnCents($deposit))]) }}</strong>
            @elseif ($needsDepositInvoice)
                <strong class="text-base font-semibold text-ink">{{ __(':amount deposit required', ['amount' => Money::format($standing->requiredDepositCents())]) }}</strong>
            @endif
            @if ($change === null)
                @if ($needsDepositInvoice)
                    <span>{{ __(':percent% of the sold price before tax.', ['percent' => $this->project->location->deposit_percent]) }}</span>
                @elseif ($state !== Payments::DEPOSIT_PAID)
                    <span>{{ __('Deposit requested: :amount (:percent% before tax).', ['amount' => Money::format($standing->policyDepositCents()), 'percent' => $this->project->location->deposit_percent]) }}</span>
                @endif
            @else
                <span>{{ $change->required_cents === 0 ? __('No deposit: waived by :name.', ['name' => $change->set_by_name ?? __('Unknown')]) : __('Deposit set to :amount by :name. Standard deposit: :policy.', ['amount' => $change->amount(), 'policy' => Money::format($standing->policyDepositCents()), 'name' => $change->set_by_name ?? __('Unknown')]) }}</span>
                <span class="text-zinc-600">&ldquo;{{ $change->reason }}&rdquo;</span>
            @endif
            @if ($standing->fullDepositCollected() && $state !== Payments::DEPOSIT_PAID)
                <span class="text-emerald-700" data-test="full-deposit">{{ __('The full deposit was collected.') }}</span>
            @endif
            @if ($this->project->deposit_paid_at !== null)
                <span class="text-zinc-600" data-test="deposit-paid-at">{{ __('Deposit paid') }} <x-local-time :at="$this->project->deposit_paid_at" /></span>
            @endif
            @if ($this->invoices->isEmpty() && ! $this->quickBooksDeposit)
                <span data-test="invoices-none">{{ __('No invoice recorded yet.') }}</span>
            @endif
        </div>

        @if ($this->mayChangeDeposit && $deposit === null)
            <flux:button size="sm" variant="ghost" wire:click="openDeposit" data-test="change-deposit">{{ __('Change the deposit') }}</flux:button>
        @endif
    </div>

    @if ($next)
        <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border-s-4 border-wall-teal bg-zinc-50 p-3" data-test="payment-next-owner">
            <div class="min-w-0 flex-1 basis-56 wrap-anywhere">
                <p class="text-sm font-semibold text-wall-teal">{{ __('Next for :owner', ['owner' => $next['owner']]) }}</p>
                @if ($next['url'] === null)
                    <p class="text-sm text-ink">{{ $next['action'] }}</p>
                    @if (($next['stage'] ?? null) === 'production')
                        <p class="text-sm text-zinc-600">{{ __('The job appears automatically in the Production queue.') }}</p>
                    @endif
                @endif
            </div>
            @if ($next['url'] !== null)
                <flux:button size="sm" variant="primary" :href="$next['url']">{{ $next['action'] }}</flux:button>
            @endif
        </div>
    @endif

    @if ($showManualDeposit)
        <div class="flex flex-wrap items-center gap-3">
            <p class="min-w-0 flex-1 basis-64 text-sm text-ink"><strong class="block">{{ $this->project->customerAndJobNumber() }}</strong>{{ __('Automatic invoicing is unavailable. Find or create the deposit invoice in QuickBooks. Once sent, record its number, amount and date here.') }}</p>
            <flux:button variant="primary" icon="plus" wire:click="openInvoice('deposit')" data-test="record-deposit-invoice">{{ __('Record the deposit invoice') }}</flux:button>
        </div>
    @endif

    @if ($this->quickBooksDeposit)
        <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-amber-300 bg-amber-50 p-3" data-test="quickbooks-deposit">
            <div class="min-w-56 flex-1 text-sm text-ink">
                {{ $standing->deposit() === null ? __('The deposit invoice has not been made yet. QuickBooks makes it, with no tax on it, and emails it to the customer to pay online.') : __('The deposit invoice is in QuickBooks but has not been emailed to the customer.') }}
            </div>
            <flux:button size="sm" variant="primary" icon="paper-airplane" wire:click="sendDepositInvoice" data-test="send-deposit-invoice">{{ __('Send the deposit invoice') }}</flux:button>
        </div>
    @endif

    <flux:error name="quickBooksDeposit" />

    @if ($standing->invoices->isNotEmpty())
        <dl class="grid grid-cols-2 gap-3 rounded-xl border border-zinc-200 p-4 text-sm sm:grid-cols-3" data-test="payment-totals">
            <div class="min-w-0">
                <dt class="text-zinc-600">{{ __('Invoiced') }}</dt>
                <dd class="font-nav text-base font-bold tabular-nums text-ink wrap-anywhere sm:text-lg">{{ Money::format($standing->invoicedCents()) }}</dd>
            </div>
            <div class="min-w-0">
                <dt class="text-zinc-600">{{ __('Paid') }}</dt>
                <dd class="font-nav text-base font-bold tabular-nums text-ink wrap-anywhere sm:text-lg">{{ Money::format($standing->paidCents()) }}</dd>
            </div>
            <div class="col-span-2 min-w-0 border-t border-zinc-200 pt-2 sm:col-span-1 sm:border-t-0 sm:pt-0">
                <dt class="text-zinc-600">{{ __('Invoice balance') }}</dt>
                <dd class="font-nav text-base font-bold tabular-nums text-ink wrap-anywhere sm:text-lg" data-test="payment-balance">{{ $standing->balance() }}</dd>
            </div>
            @foreach ([__('Credits') => -$standing->creditedCents(), __('Write-offs') => -$standing->writtenOffCents(), __('Refunds paid') => $standing->refundedCents()] as $label => $adjustment)
                @if ($adjustment !== 0)
                    <div wire:key="balance-change-{{ $loop->index }}" class="flex min-w-0 flex-wrap items-center justify-between gap-2 text-sm sm:justify-start">
                        <dt class="text-zinc-600">{{ $label }}</dt>
                        <dd class="font-semibold tabular-nums text-ink">{{ $adjustment > 0 ? '+' : '' }}{{ Money::format($adjustment) }}</dd>
                    </div>
                @endif
            @endforeach
        </dl>
    @endif

    @if ($this->checksQuickBooks)
        <div class="flex flex-wrap items-center justify-between gap-3 text-sm" data-test="quickbooks-check">
            <span class="min-w-56 flex-1 text-zinc-500">
                {{ __('Payments made in QuickBooks are read every fifteen minutes; a payment recorded here goes to QuickBooks once it counts.') }}
            </span>
            <flux:button size="sm" variant="ghost" icon="arrow-path" wire:click="checkQuickBooks" data-test="check-quickbooks">{{ __('Check QuickBooks') }}</flux:button>
        </div>
    @endif

    <flux:error name="quickBooksCheck" />
    <flux:error name="deliveryReview" />

    @if ($awaiting > 0)
        <flux:text class="text-sm text-amber-700" data-test="payment-awaiting">{{ __(':amount awaits payment verification.', ['amount' => Money::format($awaiting)]) }} {{ __('This amount is still in the balance. Check these payments before collecting again.') }}</flux:text>
    @endif

    @if ($this->invoices->isNotEmpty())
        <div class="flex flex-wrap items-center justify-between gap-3">
            <flux:heading level="3">{{ __('Invoices and payment history') }}</flux:heading>
            @if ($standing->invoices->count() > 1)
                <nav class="flex flex-wrap gap-3 text-sm" aria-label="{{ __('Current invoices') }}">
                    @foreach ($standing->invoices as $activeInvoice)
                        <a wire:key="jump-invoice-{{ $activeInvoice->id }}" href="#invoice-{{ $activeInvoice->id }}" class="font-medium text-wall-teal hover:underline">{{ __($activeInvoice->label()) }} #{{ $activeInvoice->number }}</a>
                    @endforeach
                </nav>
            @endif
        </div>
        <ul class="flex min-w-0 flex-col gap-4" data-test="invoices">
            @foreach ($this->invoices as $invoice)
                @php
                    $confirmed = $standing->paidOnCents($invoice);
                    $pending = $standing->paidOnCents($invoice, withAwaiting: true) - $confirmed;
                    $owed = $invoice->amount_cents - $confirmed - $pending;
                @endphp

                <li id="invoice-{{ $invoice->id }}" wire:key="invoice-{{ $invoice->id }}" class="flex min-w-0 scroll-mt-24 flex-col gap-3 rounded-xl border border-zinc-200 p-3 sm:p-4" data-test="invoice" data-kind="{{ $invoice->kind }}">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div class="flex min-w-0 flex-1 basis-64 flex-col gap-1">
                            <span class="font-semibold {{ $invoice->isVoided() ? 'text-zinc-500 line-through' : 'text-ink' }}">
                                {{ __(':invoice #:number', ['invoice' => __($invoice->label()), 'number' => $invoice->number]) }} &middot; {{ $invoice->amount() }}
                            </span>
                            <span class="text-sm text-zinc-500">
                                {{ $invoice->quickbooks_invoice_id === null ? __('Sent :day', ['day' => $invoice->sent_on->format('M j, Y')]) : __('Issued :day', ['day' => $invoice->sent_on->format('M j, Y')]) }} &middot; {{ __('recorded by :name', ['name' => $invoice->recorded_by_name ?? __('Unknown')]) }}@if ($invoice->quickbooks_invoice_id !== null && ! $invoice->deliveryNeedsReview()) &middot; {{ $invoice->quickbooks_emailed_at === null ? __('made in QuickBooks, not emailed') : __('made and emailed by QuickBooks') }}@endif
                            </span>
                            @if ($invoice->isVoided())
                                <span class="text-sm text-zinc-600" data-test="invoice-voided">{{ __('Voided by :name: ":reason"', ['name' => $invoice->voided_by_name ?? __('Unknown'), 'reason' => $invoice->voided_reason]) }}</span>
                            @elseif ($confirmed > 0 || $pending > 0)
                                <div class="flex flex-wrap items-center gap-2 text-sm tabular-nums">
                                    @if ($confirmed > 0)
                                        <flux:badge size="sm" :color="$confirmed >= $invoice->amount_cents ? 'emerald' : 'sky'">{{ __(':amount paid', ['amount' => Money::format($confirmed)]) }}</flux:badge>
                                    @endif
                                    @if ($pending > 0)
                                        <flux:badge size="sm" color="amber">{{ __(':amount awaiting verification', ['amount' => Money::format($pending)]) }}</flux:badge>
                                    @endif
                                </div>
                            @endif
                        </div>

                        @if (! $invoice->isVoided() && $mayRecord)
                            <div class="flex min-w-0 flex-wrap gap-2">
                                @if ($owed > 0)
                                    <flux:button size="sm" variant="primary" wire:click="openPayment({{ $invoice->id }})" data-test="record-payment">{{ __('Record a payment') }}</flux:button>
                                @endif
                                @if ($invoice->canRequestEmail() && $this->checksQuickBooks && filled($billingEmail))
                                    <flux:button size="sm" icon="paper-airplane" wire:click="emailInvoice({{ $invoice->id }})" data-test="email-invoice">{{ __('Email it') }}</flux:button>
                                @endif
                                @if ($invoice->payments->every(fn (ProjectPayment $payment): bool => $payment->isReversed()))
                                    <flux:button size="sm" variant="ghost" wire:click="openVoid({{ $invoice->id }})" data-test="void-invoice">{{ __('Void') }}</flux:button>
                                @endif
                            </div>
                        @endif
                    </div>

                    @if ($invoice->deliveryNeedsReview() && ! $invoice->isVoided())
                        <div class="flex flex-col gap-2 rounded-lg bg-amber-50 p-3 text-sm text-amber-950" data-test="invoice-delivery-review">
                            <p class="font-semibold">{{ $invoice->quickBooksDeliveryStatus() }}</p>
                            <p>{{ __('Sender: :owner', ['owner' => $invoice->senderLabel($this->project)]) }}</p>
                            @if ($reviewable->contains($invoice))
                                <p>{{ __('Check the email history for invoice #:number in QuickBooks. If you cannot verify what happened, leave it for review.', ['number' => $invoice->number]) }}</p>
                                <div class="flex flex-wrap gap-2">
                                    <flux:button size="sm" wire:click="openDeliveryReview({{ $invoice->id }}, true)" data-test="confirm-invoice-sent">{{ __('Confirm it was sent') }}</flux:button>
                                    <flux:button size="sm" wire:click="openDeliveryReview({{ $invoice->id }}, false)" data-test="retry-invoice-email">{{ __('Verified unsent · retry email') }}</flux:button>
                                </div>
                            @endif
                        </div>
                    @elseif ($invoice->awaitsEmail())
                        <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg bg-zinc-50 p-3">
                            <div>
                                <p class="font-semibold text-ink">{{ $invoice->quickBooksDeliveryStatus() }}</p>
                                <p class="text-sm">{{ __('Sender: :owner', ['owner' => $invoice->senderLabel($this->project)]) }}</p>
                                @if ($mayRecord)
                                    <p class="text-sm">{{ __('Send to :email', ['email' => $invoice->requested_email]) }}</p>
                                @endif
                            </div>
                            @if ($invoice->isSender(Auth::user(), $this->project))
                                <div>
                                    <flux:button variant="primary" size="sm" icon="paper-airplane" wire:click="emailInvoice({{ $invoice->id }})" :disabled="! $this->checksQuickBooks">{{ __('Send invoice') }}</flux:button>
                                    @if (! $this->checksQuickBooks)
                                        <p class="text-sm">{{ __('Connect QuickBooks for this location to send the invoice.') }}</p>
                                    @endif
                                </div>
                            @endif
                        </div>
                    @endif

                    {{-- The final balance: when it is due, whether it is late or with Collections, and who contacted the customer (step 17c). --}}
                    @if ($invoice->is($standing->final()) && $standing->hasOpenBalance())
                        <div class="flex flex-wrap items-start justify-between gap-3 rounded-lg p-3 {{ $standing->isLate() ? 'bg-rose-50' : 'bg-zinc-50' }}" data-test="balance-due">
                            <div class="flex min-w-56 flex-1 flex-col gap-1 text-sm">
                                <span class="flex flex-wrap items-center gap-2 text-ink">
                                    @if ($standing->inCollections())
                                        <flux:badge size="sm" color="rose" data-test="balance-collections">{{ __('Collections') }}</flux:badge>
                                        {{ __('Still owed :days days after the final invoice: Finance chases it now.', ['days' => $standing->daysSinceFinal()]) }}
                                    @elseif ($standing->isLate())
                                        <flux:badge size="sm" color="rose" data-test="balance-late">{{ __('Late') }}</flux:badge>
                                        {{ __('The balance was due on :day. A late fee applies; add it to the invoice in QuickBooks.', ['day' => $standing->balanceDueOn()->format('M j, Y')]) }}
                                    @else
                                        {{ __('The balance is due on :day.', ['day' => $standing->balanceDueOn()->format('M j, Y')]) }}
                                    @endif
                                </span>
                                @if ($standing->isToChaseToday())
                                    <span class="text-amber-700" data-test="balance-chase-today">{{ __('Contact the customer about it today.') }}</span>
                                @elseif ($followUp = $standing->nextFollowUpOn())
                                    <span>{{ __('Next follow-up :date', ['date' => $followUp->format('M j, Y')]) }}</span>
                                @endif
                                @foreach ($standing->contacts->take(5) as $contact)
                                    <span wire:key="contact-{{ $contact->id }}" class="text-zinc-600" data-test="balance-contact">
                                        {{ __('Contacted :day by :name', ['day' => $contact->contacted_on->format('M j'), 'name' => $contact->recorded_by_name ?? __('Unknown')]) }}@if ($contact->note !== null): &ldquo;{{ $contact->note }}&rdquo;@endif
                                    </span>
                                @endforeach
                            </div>

                            @if ($mayRecord)
                                @php
                                    $call = $this->followUpCall;
                                @endphp
                                <div class="flex flex-col gap-2">
                                    @if ($invoice->canRequestEmail())
                                        <p class="text-sm text-ink">{{ __('Ask “How would you like to receive your invoice?”') }}</p>
                                    @endif
                                    <div class="flex flex-wrap items-center gap-2">
                                        @if (filled($call['phone']))
                                            <flux:button size="sm" icon="phone" :href="'tel:'.$call['phone']">{{ __('Call :name', ['name' => $call['name']]) }}</flux:button>
                                        @else
                                            <span class="text-sm">{{ __('No phone number on file.') }}</span>
                                        @endif
                                        <flux:button size="sm" wire:click="openContact({{ $invoice->id }})" data-test="record-contact">{{ __('Log outcome') }}</flux:button>
                                    </div>
                                </div>
                            @endif
                        </div>
                    @endif

                    @if ($invoice->payments->isNotEmpty())
                        <ul class="flex flex-col divide-y divide-zinc-200 rounded-lg bg-zinc-50 px-3" data-test="payments">
                            @foreach ($invoice->payments as $payment)
                                @php
                                    $overBalance = $payment->isReadyForApproval() && $standing->exceedsInvoiceBalance($payment);
                                @endphp
                                <li id="payment-{{ $payment->id }}" wire:key="payment-{{ $payment->id }}" class="flex scroll-mt-24 flex-wrap items-start justify-between gap-2 py-3" data-test="payment">
                                    <div class="flex min-w-0 flex-1 basis-56 flex-col gap-1 text-sm wrap-anywhere">
                                        <strong class="font-medium text-ink">{{ $payment->statusLabel() }}</strong>
                                        @if ($payment->posting_missing_at && ! $payment->isReversed())
                                            <span class="text-amber-700">{{ __('Missing in QuickBooks. Verify the bank result before collecting again.') }}</span>
                                        @elseif ($payment->outcome === ProjectPayment::RETURNED)
                                            <span class="text-red-700">{{ $payment->reconciled_at ? __('Return reconciled. Check the remaining balance.') : __('Finance must reconcile the return in QuickBooks. Check the balance before taking a replacement.') }}</span>
                                        @endif
                                        <span class="{{ $payment->isReversed() ? 'text-zinc-500 line-through' : 'text-ink' }}">
                                            {{ $payment->amount() }} &middot; {{ __($payment->methodLabel()) }} &middot; {{ $payment->received_on->format('M j, Y') }}@if ($payment->reference !== null) &middot; {{ $payment->reference }}@endif
                                        </span>
                                        <span class="text-zinc-500">
                                            {{ $payment->from_quickbooks ? __('Imported from QuickBooks') : __('Recorded by :name', ['name' => $payment->recorded_by_name ?? __('Unknown')]) }}@if (! $payment->from_quickbooks && $invoice->quickbooks_invoice_id !== null && ! $payment->isReversed() && $payment->counts()) &middot; <span data-test="payment-in-quickbooks">{{ $payment->quickbooks_payment_id !== null && ! $payment->posting_missing_at ? __('in QuickBooks') : __('not in QuickBooks yet') }}</span>@endif
                                        </span>
                                        @if ($payment->isReversed())
                                            <span class="text-zinc-600" data-test="payment-reversed">{{ __('Reversed by :name: ":reason"', ['name' => $payment->reversed_by_name ?? __('Unknown'), 'reason' => $payment->reversed_reason]) }}</span>
                                        @elseif ($payment->outcome === ProjectPayment::PENDING)
                                            <span>{{ __('Do not charge again. Backoffice will check Square automatically.') }}</span>
                                        @elseif ($overBalance)
                                            <span class="text-amber-700">{{ $payment->from_quickbooks
                                                ? __('This payment exceeds the invoice balance. Check the allocation in QuickBooks, then check QuickBooks again here.')
                                                : __('This payment exceeds the invoice balance. Verify the entries before reversing any incorrect receipt.') }}</span>
                                        @elseif ($payment->isReadyForApproval() && $mayApprove && $payment->requiresOtherApprover(Auth::user()))
                                            <span class="text-amber-700">{{ __('You recorded this payment. Another Finance approver or the Owner must verify it.') }}</span>
                                        @elseif ($payment->isReadyForApproval())
                                            <span class="text-amber-700" data-test="payment-awaiting-approval">{{ __('Waits for Finance\'s approval; it does not count until then.') }}</span>
                                        @elseif ($payment->approved_at !== null)
                                            <span class="text-zinc-500">{{ __('Approved by :name', ['name' => $payment->approved_by_name ?? __('Unknown')]) }}</span>
                                        @endif
                                        @foreach ($payment->receipts as $receipt)
                                            <a wire:key="receipt-{{ $receipt->id }}" href="{{ route('attachments.open', $receipt) }}" target="_blank" rel="noopener" class="font-medium text-ink underline decoration-zinc-300 underline-offset-2 hover:decoration-ink" data-test="payment-receipt">{{ __('Receipt: :name', ['name' => $receipt->original_name]) }}</a>
                                        @endforeach
                                    </div>

                                    @if ($mayApprove && $payment->outcome === ProjectPayment::RETURNED && ! $payment->reconciled_at)
                                        <flux:button size="sm" wire:click="openTransfer({{ $payment->id }}, 'reconcile')">{{ __('Confirm reconciliation') }}</flux:button>
                                    @endif
                                    @if ($mayApprove && $payment->method === 'ach' && $payment->counts())
                                        <div class="flex flex-wrap gap-2">
                                            @if (! $payment->settled_at && ! $payment->posting_missing_at)
                                                <flux:button size="sm" wire:click="openTransfer({{ $payment->id }}, 'settle')">{{ __('Mark settled') }}</flux:button>
                                            @endif
                                            <flux:button size="sm" wire:click="openTransfer({{ $payment->id }}, 'return')">{{ __('Report ACH return') }}</flux:button>
                                        </div>
                                    @endif
                                    @if ($mayApprove && ! $payment->isReversed() && $payment->outcome !== ProjectPayment::PENDING)
                                        <div class="flex shrink-0 flex-wrap gap-1">
                                            @if (! $overBalance && $payment->isReadyForApproval() && ! $payment->requiresOtherApprover(Auth::user()))
                                                <flux:button size="sm" variant="primary" wire:click="openApprove({{ $payment->id }})" data-test="approve-payment">{{ __('Approve') }}</flux:button>
                                            @endif
                                            @if (! $payment->from_quickbooks)
                                                <flux:button size="sm" variant="ghost" wire:click="openReverse({{ $payment->id }})" data-test="reverse-payment">{{ __('Reverse') }}</flux:button>
                                            @endif
                                        </div>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif

    @if ($this->quickBooksFinal)
        <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg bg-zinc-50 p-3" data-test="quickbooks-final">
            <div class="min-w-56 flex-1 text-sm text-ink">
                {{ filled($billingEmail) ? __('QuickBooks will create the final invoice and email it to :email.', ['email' => $billingEmail]) : __('QuickBooks will create the final invoice. Add a customer email address if you want to send it.') }}
            </div>
            <flux:button size="sm" :variant="$finalStage && ! $needsDepositInvoice ? 'primary' : 'ghost'" icon="document-text" wire:click="openFinal" data-test="make-final-invoice">{{ __('Make the final invoice') }}</flux:button>
        </div>
    @endif

    @if ($mayRecord && (($deposit === null && ! $showManualDeposit) || ($standing->final() === null && ! $this->quickBooksFinal)))
        <div class="flex flex-wrap gap-2">
            @if ($deposit === null && ! $showManualDeposit)
                <flux:button size="sm" variant="ghost" icon="plus" wire:click="openInvoice('deposit')" data-test="record-deposit-invoice">{{ __('Record the deposit invoice') }}</flux:button>
            @endif
            @if ($standing->final() === null && ! $this->quickBooksFinal)
                <flux:button size="sm" :variant="$finalStage && ! $needsDepositInvoice ? 'primary' : 'ghost'" icon="plus" wire:click="openInvoice('final')" data-test="record-final-invoice">{{ __('Record the final invoice') }}</flux:button>
            @endif
        </div>
    @endif

    @if ($reviewable->isNotEmpty())
        <x-confirmation-modal
            name="review-invoice-delivery"
            :title="$reviewSent ? __('Mark invoice #:number as sent?', ['number' => $reviewing?->number]) : __('Retry email for invoice #:number?', ['number' => $reviewing?->number])"
            :description="$reviewSent ? __('Confirm only if QuickBooks shows that this invoice was emailed. This records your review without sending another email.') : __('Continue only if you verified in QuickBooks that this invoice was never emailed. QuickBooks will send it to the original address. Cancel if you are unsure.')"
            action="confirmDeliveryReview"
            :confirm-label="$reviewSent ? __('Mark as sent') : __('Retry to original address')"
            confirm-variant="primary"
        />
    @endif

    @if ($mayRecord)
        <flux:modal name="project-invoice" class="w-full max-w-lg">
            <form wire:submit="saveInvoice" class="flex flex-col gap-5">
                <flux:error name="invoiceKind" />

                <div>
                    <flux:heading size="lg">{{ __(ProjectInvoice::KINDS[$invoiceKind] ?? 'Invoice') }}</flux:heading>
                    <flux:subheading>{{ __('Record it as QuickBooks sent it: its number and its total with tax. The amount suggested is before tax.') }}</flux:subheading>
                </div>

                <div class="grid gap-4 sm:grid-cols-2">
                    <flux:input wire:model="invoiceNumber" maxlength="{{ ProjectInvoice::NUMBER_LENGTH }}" :label="__('Invoice number')" data-test="invoice-number" />
                    <flux:input wire:model="invoiceAmount" inputmode="decimal" :label="__('Total, with tax')" icon="currency-dollar" data-test="invoice-amount" />
                    <flux:input wire:model="invoiceSentOn" type="date" :label="__('Day sent')" data-test="invoice-sent-on" />
                </div>

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button type="button" variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button type="submit" variant="primary" data-test="save-invoice">{{ __('Record') }}</flux:button>
                </div>
            </form>
        </flux:modal>

        <x-confirmation-modal
            name="make-final-invoice"
            :title="filled($billingEmail) ? __('Make and send the final invoice?') : __('Make the final invoice?')"
            :description="__('QuickBooks calculates tax on :work of work and deducts the :deposit deposit invoiced. Confirm that the work is complete and every change order is signed.', ['work' => Money::format($standing->contractCents() + $standing->creditedCents()), 'deposit' => Money::format($standing->deposit()?->amount_cents ?? 0)]).' '.(filled($billingEmail) ? __('The invoice will be emailed to :email.', ['email' => $billingEmail]) : __('This customer has no billing email. The invoice will be created without sending an email.'))"
            action="makeFinalInvoice"
            :confirm-label="filled($billingEmail) ? __('Make and send it') : __('Create invoice')"
            confirm-variant="primary"
            :error="['quickBooksFinal']"
        />

        <x-confirmation-modal
            name="void-invoice"
            :title="__('Void this invoice?')"
            :description="__('It stays on record, crossed out, with why. One made in QuickBooks is voided there too. Record it again if it was wrong.')"
            action="voidInvoice"
            :confirm-label="__('Void')"
            :error="['invoice', 'invoiceReason']"
        >
            <flux:textarea wire:model="invoiceReason" rows="2" :label="__('Why (required)')" data-test="invoice-reason" />
        </x-confirmation-modal>

        <flux:modal name="project-payment" class="w-full max-w-lg">
            <form wire:submit="savePayment" class="flex flex-col gap-5">
                <flux:error name="paymentInvoice" />

                <div>
                    <flux:heading size="lg">{{ __('Record a payment') }}</flux:heading>
                    <flux:subheading>{{ $paying === null ? '' : __('Toward :invoice #:number.', ['invoice' => mb_strtolower(__($paying->label())), 'number' => $paying->number]) }}</flux:subheading>
                    @if ($paying)
                        <p class="mt-2 rounded-lg bg-zinc-50 p-3 text-sm">
                            {{ __('Job balance including adjustments: :amount.', ['amount' => $standing->balance()]) }}
                            {{ __('Record only the amount received. For a partial payment, replace the suggested amount. This does not charge the customer.') }}
                        </p>
                    @endif
                </div>

                <flux:radio.group wire:model.live="paymentMethod" :label="__('How they paid')" data-test="payment-method">
                    <flux:radio value="square" :label="__('Square card')" />
                    @foreach (ProjectPayment::METHODS as $key => $label)
                        <flux:radio :value="$key" :label="__($label)" wire:key="payment-method-{{ $key }}" />
                    @endforeach
                </flux:radio.group>

                <div class="grid gap-4 sm:grid-cols-2">
                    <flux:input wire:model="paymentAmount" inputmode="decimal" :label="__('Amount')" icon="currency-dollar" data-test="payment-amount" />
                    <flux:input wire:model="paymentReceivedOn" type="date" :label="__('Day received')" data-test="payment-received-on" />
                </div>

                @if ($paymentMethod === 'square')
                    <flux:text>{{ __('Use the Square payment ID. The Square invoice reference for automatic matching is :ref.', ['ref' => 'invoice-'.$paymentInvoiceId]) }}</flux:text>
                @elseif ($paymentMethod === 'financing')
                    <flux:text>{{ __('Enter only funds the lender has disbursed. Record each installment with its own funding reference. Approval alone leaves the balance due.') }}</flux:text>
                @elseif ($paymentMethod === 'ach')
                    <flux:text>{{ __('Record an accepted bank transfer. It counts immediately after verification, even before settlement. For QuickBooks Payments, use Check QuickBooks instead.') }}</flux:text>
                @endif
                @if (in_array($paymentMethod, ['card', 'ach', 'financing', 'square'], true))
                    <flux:checkbox wire:model="paymentFailed" :label="__('Failed attempt only · no money received')" />
                    <flux:text>{{ __('By recording a successful payment, Finance confirms the payment evidence. Other staff entries wait for verification.') }}</flux:text>
                @endif

                <flux:input wire:model="paymentReference" maxlength="{{ ProjectPayment::REFERENCE_LENGTH }}" :label="in_array($paymentMethod, ProjectPayment::NEEDS_APPROVAL, true) ? __('Check number or note (optional)') : __('Reference from the processor: Square, the lender, the bank')" data-test="payment-reference" />

                @if (in_array($paymentMethod, ProjectPayment::NEEDS_APPROVAL, true))
                    <div class="flex flex-col gap-2">
                        <flux:input type="file" wire:model="paymentReceipt" accept=".pdf,.jpg,.jpeg,.png,.heic,application/pdf,image/jpeg,image/png,image/heic" :label="__('Photo or scan of the receipt')" :description="__('Cash and check count once Finance approves them, after seeing this.')" data-test="payment-receipt-file" />
                        <flux:text size="sm" wire:loading wire:target="paymentReceipt">{{ __('Uploading...') }}</flux:text>
                        <flux:error name="attachment" />
                    </div>
                @endif

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button type="button" variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="paymentReceipt" data-test="save-payment">{{ __('Record') }}</flux:button>
                </div>
            </form>
        </flux:modal>
    @endif

    @if ($mayRecord)
        <flux:modal name="collection-contact" class="w-full max-w-lg">
            <form wire:submit="saveContact" class="flex flex-col gap-5">
                <div>
                    <flux:heading size="lg">{{ __('Log outcome') }}</flux:heading>
                    <flux:subheading>{{ __('Record what happened when you contacted the customer about final invoice #:number.', ['number' => $standing->final()?->number]) }}</flux:subheading>
                </div>

                <flux:textarea wire:model="contactNote" rows="2" :label="__('Outcome (optional)')" :placeholder="__('Left a voicemail, promised to pay Friday...')" data-test="contact-note" />

                @if ($standing->final()?->canRequestEmail())
                    <flux:checkbox wire:model.live="requestInvoiceEmail" :label="__('Customer requested the invoice by email')" />
                    @if ($requestInvoiceEmail)
                        <flux:input wire:model="requestedEmail" type="email" required :label="__('Confirmed email for this invoice')" />
                        <flux:text>{{ __('Sender: :owner', ['owner' => $standing->final()->senderLabel($this->project)]) }}</flux:text>
                    @endif
                @endif

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button type="button" variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button type="submit" variant="primary" data-test="save-contact">{{ __('Save outcome') }}</flux:button>
                </div>
            </form>
        </flux:modal>
    @endif

    @if ($this->mayChangeDeposit)
        <flux:modal name="project-deposit" class="w-full max-w-lg">
            <form wire:submit="saveDeposit" class="flex flex-col gap-5">
                <div>
                    <flux:heading size="lg">{{ __('Change the deposit') }}</flux:heading>
                    <flux:subheading>{{ __('Lower this job\'s deposit, or give 0 for none, with why. The policy asks for :amount; it cannot be raised above that.', ['amount' => Money::format($standing->policyDepositCents())]) }}</flux:subheading>
                </div>

                <flux:input wire:model="depositAmount" inputmode="decimal" :label="__('Deposit, before tax')" icon="currency-dollar" data-test="deposit-amount" />
                <flux:textarea wire:model="depositReason" rows="2" :label="__('Why (required)')" data-test="deposit-reason" />

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button type="button" variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button type="submit" variant="primary" data-test="save-deposit">{{ __('Save') }}</flux:button>
                </div>
            </form>
        </flux:modal>
    @endif

    @if ($mayApprove)
        <x-confirmation-modal
            name="review-bank-transfer"
            :title="match ($transferDecision) {
                'return' => __('Report a returned ACH payment?'),
                'settle' => __('Confirm bank settlement?'),
                default => __('Confirm QuickBooks reconciliation?'),
            }"
            :description="$transfer === null ? '' : $transfer->amount().' · '.$transfer->reference.' · '.match ($transferDecision) {
                'return' => __('Confirm only after the bank reports failure. This restores the balance and alerts Finance. Production continues. No refund or new charge will be sent.'),
                'settle' => __('Confirm the bank has settled this transfer. The balance will stay the same.'),
                default => __('Confirm Finance has checked the return and corrected the books. This does not record a replacement payment.'),
            }"
            action="confirmTransfer"
            :confirm-label="$transferDecision === 'return' ? __('Report ACH return') : __('Confirm')"
            :error="['payment']"
        />

        <x-confirmation-modal
            name="approve-payment"
            :title="$chosenPayment && ! in_array($chosenPayment->method, ProjectPayment::NEEDS_APPROVAL, true) ? __('Verify payment evidence') : __('Is it in the bank account?')"
            :description="$chosenPayment === null ? '' : __(in_array($chosenPayment->method, ProjectPayment::NEEDS_APPROVAL, true) ? ':amount in :method, received :day. Approve it once you see it in the bank account.' : ':amount in :method, received :day. Verify card capture, ACH acceptance or lender funding. Check for an existing posting first.', ['amount' => $chosenPayment->amount(), 'method' => mb_strtolower(__($chosenPayment->methodLabel())), 'day' => $chosenPayment->received_on->format('M j, Y')])"
            action="approvePayment"
            :confirm-label="__('Approve')"
            confirm-variant="primary"
            :error="['payment']"
        />

        <x-confirmation-modal
            name="reverse-payment"
            :title="__('Reverse this payment?')"
            :description="__('It no longer counts toward what was paid. It stays on record, crossed out, with why.')"
            action="reversePayment"
            :confirm-label="__('Reverse')"
            :error="['payment', 'paymentReason']"
        >
            <flux:textarea wire:model="paymentReason" rows="2" :label="__('Why (required)')" :placeholder="__('Recorded twice, the card was declined, the check bounced...')" data-test="payment-reason" />
        </x-confirmation-modal>
    @endif
</div>
