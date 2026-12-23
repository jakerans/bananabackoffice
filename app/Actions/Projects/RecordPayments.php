<?php

namespace App\Actions\Projects;

use App\Actions\Attachments\AttachFile;
use App\Actions\Audit\RecordAuditEvent;
use App\Actions\Compensation\RecordCommission;
use App\Actions\QuickBooks\SendPaymentToQuickBooks;
use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\Project;
use App\Models\ProjectCollectionContact;
use App\Models\ProjectDepositChange;
use App\Models\ProjectInvoice;
use App\Models\ProjectPayment;
use App\Models\User;
use App\Notifications\ProjectNotice;
use App\Support\Money;
use App\Support\Projects\Payments;
use App\Support\Projects\RoughTimeframe;
use App\Support\QuickBooks\InvoiceLock;
use App\Support\QuickBooks\QuickBooksUnavailable;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * A Project's invoices and the customer's payments
 * (docs/slice-17-customer-payments-plan.md, step 17a; decision 162;
 * decision 133; product-architecture.md, 9.2 and 10.6).
 *
 * The Production Manager, a manager there, or Finance records the deposit
 * and final invoices as QuickBooks sent them, and each payment against one.
 * Cash and check need a receipt and count once Finance approves them;
 * Finance reverses a wrong payment. A wrong invoice is voided and recorded
 * again. Nothing is changed in place or deleted, and every step is in the
 * Project's history.
 */
class RecordPayments
{
    public function __construct(
        private RecordAuditEvent $recordAuditEvent,
        private AttachFile $attachFile,
        private RecordCommission $recordCommission,
        private SendPaymentToQuickBooks $sendPaymentToQuickBooks,
        private ReleaseToProduction $releaseToProduction,
    ) {}

    /**
     * Record the deposit or the final invoice: its QuickBooks number, its
     * total with tax, and the day it was sent (question 2).
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function recordInvoice(Project $project, ?string $kind, ?string $number, ?string $amount, ?string $sentOn, User $actor): ProjectInvoice
    {
        Gate::forUser($actor)->authorize('recordPayments', $project);

        try {
            return InvoiceLock::forProject($project, fn (): ProjectInvoice => $this->held($project, $actor, 'recordPayments', function (Project $project) use ($kind, $number, $amount, $sentOn, $actor): ProjectInvoice {
                $kindLabel = ProjectInvoice::KINDS[(string) $kind] ?? throw ValidationException::withMessages(['invoiceKind' => __('Choose the deposit or the final invoice.')]);

                if (Payments::for($project)->invoices->contains('kind', $kind)) {
                    throw ValidationException::withMessages(['invoiceKind' => __('This job has its :invoice already. Void it first to record it again.', ['invoice' => mb_strtolower($kindLabel)])]);
                }

                $number = trim((string) $number);

                if ($number === '' || mb_strlen($number) > ProjectInvoice::NUMBER_LENGTH) {
                    throw ValidationException::withMessages(['invoiceNumber' => $number === '' ? __('Give the invoice number from QuickBooks.') : __('Keep this to :max characters or fewer.', ['max' => ProjectInvoice::NUMBER_LENGTH])]);
                }

                $cents = Money::toCents($amount)
                    ?? throw ValidationException::withMessages(['invoiceAmount' => __('Give the total in dollars, as QuickBooks shows it, like 4,250 or 4,250.50.')]);
                $sent = $this->pastDay($project, $sentOn, 'invoiceSentOn', __('Choose the day it was sent.'), __('The day it was sent cannot be in the future.'));

                $invoice = new ProjectInvoice;
                $invoice->forceFill([
                    'project_id' => $project->id,
                    'kind' => $kind,
                    'number' => $number,
                    'amount_cents' => $cents,
                    'sent_on' => $sent,
                    'recorded_by' => $actor->id,
                    'recorded_by_name' => $actor->name,
                ])->save();

                $this->recordAuditEvent->handle(
                    AuditAction::ProjectInvoiceRecorded,
                    $project,
                    actor: $actor,
                    after: ['invoice' => $kindLabel, 'number' => $number, 'amount_cents' => $cents, 'sent_on' => $sent->toDateString()],
                    location: $project->location,
                );

                return $invoice;
            }));
        } catch (QuickBooksUnavailable $failure) {
            throw ValidationException::withMessages(['invoiceKind' => $failure->getMessage()]);
        }
    }

    /**
     * Void an invoice recorded wrongly, with why. Not while a payment against
     * it stands: reverse that first.
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function voidInvoice(Project $project, int $invoiceId, ?string $reason, User $actor): ProjectInvoice
    {
        Gate::forUser($actor)->authorize('recordPayments', $project);

        try {
            return InvoiceLock::forProject($project, fn (): ProjectInvoice => $this->voidLocked($project, $invoiceId, $reason, $actor));
        } catch (QuickBooksUnavailable $failure) {
            throw ValidationException::withMessages(['invoiceReason' => $failure->getMessage()]);
        }
    }

    private function voidLocked(Project $project, int $invoiceId, ?string $reason, User $actor): ProjectInvoice
    {
        $this->voidInQuickBooks($project, $invoiceId, $reason, $actor);

        return $this->held($project, $actor, 'recordPayments', function (Project $project) use ($invoiceId, $reason, $actor): ProjectInvoice {
            $invoice = ProjectInvoice::query()->where('project_id', $project->id)->whereNull('voided_at')->find($invoiceId)
                ?? throw ValidationException::withMessages(['invoice' => __('This invoice was changed since. Reload the page.')]);

            if ($invoice->payments()->whereNull('reversed_at')->exists()) {
                throw ValidationException::withMessages(['invoiceReason' => __('A payment stands against this invoice. Finance reverses it first.')]);
            }

            $reason = $this->reason($reason, 'invoiceReason', __('Say why it is voided.'), ProjectInvoice::REASON_LENGTH);

            $invoice->forceFill(['voided_at' => now(), 'voided_by' => $actor->id, 'voided_by_name' => $actor->name, 'voided_reason' => $reason])->save();

            $this->recordAuditEvent->handle(
                AuditAction::ProjectInvoiceVoided,
                $project,
                actor: $actor,
                before: ['invoice' => $invoice->label(), 'number' => $invoice->number, 'amount_cents' => $invoice->amount_cents],
                location: $project->location,
                reason: $reason,
            );

            $this->settleDeposit($project, $actor);

            return $invoice;
        });
    }

    /**
     * An invoice Backoffice made in QuickBooks is voided there first (slice
     * 38, step 38d), outside the save so QuickBooks is never waited on while
     * the Project is held. Only once everything the void itself checks holds.
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    private function voidInQuickBooks(Project $project, int $invoiceId, ?string $reason, User $actor): void
    {
        Gate::forUser($actor)->authorize('recordPayments', $project);

        $invoice = ProjectInvoice::query()->with('project.location')->where('project_id', $project->id)->whereNull('voided_at')->find($invoiceId);

        if ($invoice === null || $invoice->quickbooks_invoice_id === null || trim((string) $reason) === '' || $invoice->payments()->whereNull('reversed_at')->exists()) {
            return;
        }

        try {
            $this->sendPaymentToQuickBooks->voidInvoice($invoice);
        } catch (QuickBooksUnavailable $unavailable) {
            throw ValidationException::withMessages(['invoiceReason' => __('It could not be voided in QuickBooks, so it is not voided here: :why', ['why' => $unavailable->getMessage()])]);
        }
    }

    /**
     * Record that the customer was contacted today about the balance they
     * owe, with an optional note (step 17c). It takes the job off today's
     * list of balances to chase.
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function recordContact(Project $project, ?string $note, User $actor, ?int $invoiceId = null, ?string $requestedEmail = null): ProjectCollectionContact
    {
        return $this->held($project, $actor, 'recordPayments', function (Project $project) use ($note, $actor, $invoiceId, $requestedEmail): ProjectCollectionContact {
            $standing = Payments::for($project);
            if ($invoiceId !== null && $standing->final()?->id !== $invoiceId) {
                throw ValidationException::withMessages(['contactNote' => __('The final invoice changed. Reopen the current invoice to log an outcome.')]);
            }
            if (! $standing->hasOpenBalance()) {
                throw ValidationException::withMessages(['contactNote' => __('Nothing is owed on the final invoice.')]);
            }

            $note = trim((string) $note);

            if (mb_strlen($note) > ProjectCollectionContact::NOTE_LENGTH) {
                throw ValidationException::withMessages(['contactNote' => __('Keep this to :max characters or fewer.', ['max' => ProjectCollectionContact::NOTE_LENGTH])]);
            }

            $audit = [];
            if ($requestedEmail !== null) {
                $invoice = $standing->final();
                if ($invoiceId === null || $invoice === null || ! $invoice->canRequestEmail()) {
                    throw ValidationException::withMessages(['requestedEmail' => __('This invoice can no longer be requested for email. Reopen it to check delivery.')]);
                }
                $recipient = trim($requestedEmail);
                Validator::make(['requestedEmail' => $recipient], ['requestedEmail' => ['required', 'email', 'max:254']])->validate();
                $invoice->forceFill(['requested_email' => $recipient])->save();
                $audit = ['invoice_id' => $invoice->id, 'email_requested' => true];
            }

            $contact = new ProjectCollectionContact;
            $contact->forceFill([
                'project_id' => $project->id,
                'contacted_on' => RoughTimeframe::today($project->location),
                'note' => $note === '' ? null : $note,
                'recorded_by' => $actor->id,
                'recorded_by_name' => $actor->name,
            ])->save();

            $this->recordAuditEvent->handle(
                AuditAction::ProjectCollectionContactRecorded,
                $project,
                actor: $actor,
                after: ['contacted_on' => $contact->contacted_on->toDateString(), ...$audit],
                location: $project->location,
                reason: $contact->note,
            );

            return $contact;
        });
    }

    /**
     * A manager lowers or waives this job's deposit, with why (decision 162,
     * question 4): never above what the Location's policy asks for. Typed in
     * dollars before tax; "0" waives it.
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function changeDeposit(Project $project, ?string $amount, ?string $reason, User $actor): ProjectDepositChange
    {
        return $this->held($project, $actor, 'changeDeposit', function (Project $project) use ($amount, $reason, $actor): ProjectDepositChange {
            $payments = Payments::for($project);
            $cents = trim((string) $amount) === '0' ? 0 : Money::toCents($amount);

            if ($cents === null) {
                throw ValidationException::withMessages(['depositAmount' => __('Give the deposit in dollars before tax, like 2,000, or 0 for none.')]);
            }

            if ($cents > $payments->policyDepositCents()) {
                throw ValidationException::withMessages(['depositAmount' => __('The deposit can only be lowered: the policy asks for :amount.', ['amount' => Money::format($payments->policyDepositCents())])]);
            }

            if ($cents === $payments->requiredDepositCents()) {
                throw ValidationException::withMessages(['depositAmount' => __('That is the deposit asked for already.')]);
            }

            $reason = $this->reason($reason, 'depositReason', __('Say why the deposit is changed.'), ProjectDepositChange::REASON_LENGTH);
            $before = $payments->requiredDepositCents();

            $change = new ProjectDepositChange;
            $change->forceFill([
                'project_id' => $project->id,
                'required_cents' => $cents,
                'reason' => $reason,
                'set_by' => $actor->id,
                'set_by_name' => $actor->name,
            ])->save();

            $this->recordAuditEvent->handle(
                AuditAction::ProjectDepositChanged,
                $project,
                actor: $actor,
                before: ['required_cents' => $before],
                after: ['required_cents' => $cents],
                location: $project->location,
                reason: $reason,
            );

            // A waived deposit lets the job through to Production (slice 39).
            $this->releaseToProduction->consider($project, $actor);

            return $change;
        });
    }

    /**
     * Record money received against an invoice: how much, how, when, and the
     * processor's or QuickBooks' reference. Cash and check need a photo or
     * scan of the receipt, and wait for Finance's approval (question 3).
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function recordPayment(Project $project, int $invoiceId, ?string $amount, ?string $method, ?string $receivedOn, ?string $reference, ?UploadedFile $receipt, User $actor, bool $failed = false): ProjectPayment
    {
        if ($receipt !== null) {
            AttachFile::ensureAccepted($receipt);
        }

        $payment = $this->held($project, $actor, 'recordPayments', function (Project $project) use ($invoiceId, $amount, $method, $receivedOn, $reference, $receipt, $actor, $failed): ProjectPayment {
            $payments = Payments::for($project);
            $invoice = $payments->invoices->firstWhere('id', $invoiceId)
                ?? throw ValidationException::withMessages(['paymentInvoice' => __('Choose the invoice it pays.')]);

            $square = $method === ProjectPayment::SQUARE;
            if ($square) {
                $method = 'card';
            }
            $methodLabel = ProjectPayment::METHODS[(string) $method] ?? throw ValidationException::withMessages(['paymentMethod' => __('Choose how they paid.')]);

            $cents = Money::toCents($amount)
                ?? throw ValidationException::withMessages(['paymentAmount' => __('Give the amount in dollars. Use a period for cents and commas only for thousands, like 12.50 or 1,250.00.')]);
            $owed = $invoice->amount_cents - $payments->paidOnCents($invoice, withAwaiting: true);

            if ($cents > $owed) {
                throw ValidationException::withMessages(['paymentAmount' => $owed <= 0
                    ? __('This invoice is paid already.')
                    : __('This is more than the :owed still owed on this invoice.', ['owed' => Money::format($owed)])]);
            }

            $received = $this->pastDay($project, $receivedOn, 'paymentReceivedOn', __('Choose the day it was received.'), __('The day it was received cannot be in the future.'));
            $reference = trim((string) $reference);
            $physical = in_array($method, ProjectPayment::NEEDS_APPROVAL, true);

            if (mb_strlen($reference) > ProjectPayment::REFERENCE_LENGTH) {
                throw ValidationException::withMessages(['paymentReference' => __('Keep this to :max characters or fewer.', ['max' => ProjectPayment::REFERENCE_LENGTH])]);
            }

            if ($reference === '' && ! $physical) {
                throw ValidationException::withMessages(['paymentReference' => __('Give the payment\'s reference from the processor or QuickBooks.')]);
            }

            if ($physical && $receipt === null) {
                throw ValidationException::withMessages(['paymentReceipt' => __('Add a photo or scan of the receipt. Cash and check need it.')]);
            }

            if ($physical && $failed) {
                throw ValidationException::withMessages(['paymentMethod' => __('Choose an electronic payment for a failed attempt.')]);
            }

            $provider = $square ? ProjectPayment::SQUARE : match ($method) {
                'financing' => 'lender',
                'ach' => 'bank',
                default => 'manual',
            };
            if ($square && ! preg_match('/^[a-zA-Z0-9_-]+$/D', $reference)) {
                throw ValidationException::withMessages(['paymentReference' => __('Enter the Square payment ID without a URL or spaces.')]);
            }

            $checkSquare = $square && CheckSquarePayment::configured($project->location_id);
            $needsApproval = ! $failed && ($physical || $checkSquare || ! Gate::forUser($actor)->allows('approvePayments', $project));
            $key = $physical ? null : hash('sha256', ($method === 'card' ? 'card' : $project->location_id.':'.$method).':'.$reference);
            if ($key !== null && (ProjectPayment::query()->where('transaction_key', $key)->exists()
                || $invoice->payments()->where('reference', $reference)->where('method', $method)->exists())) {
                throw ValidationException::withMessages(['paymentReference' => __('That transaction is already recorded. Check the original payment.')]);
            }

            $payment = new ProjectPayment;
            $payment->forceFill([
                'project_id' => $project->id,
                'project_invoice_id' => $invoice->id,
                'amount_cents' => $cents,
                'method' => $method,
                'received_on' => $received,
                'reference' => $reference === '' ? null : $reference,
                'provider' => $provider,
                'transaction_key' => $key,
                'outcome' => $failed ? ProjectPayment::FAILED : ($checkSquare ? ProjectPayment::PENDING : null),
                'reversed_at' => $failed ? now() : null,
                'reversed_by' => $failed ? $actor->id : null,
                'reversed_by_name' => $failed ? $actor->name : null,
                'reversed_reason' => $failed ? __('Failed attempt. No money received.') : null,
                'needs_approval' => $needsApproval,
                'recorded_by' => $actor->id,
                'recorded_by_name' => $actor->name,
            ])->save();

            $this->recordAuditEvent->handle(
                AuditAction::ProjectPaymentRecorded,
                $project,
                actor: $actor,
                after: [
                    'invoice' => $invoice->label(),
                    'amount_cents' => $cents,
                    'method' => $square ? $payment->methodLabel() : $methodLabel,
                    ...($failed ? ['outcome' => ProjectPayment::FAILED] : []),
                    'received_on' => $received->toDateString(),
                    'awaiting_approval' => $needsApproval,
                ],
                location: $project->location,
            );

            if ($receipt !== null) {
                $this->attachFile->handle($payment, ProjectPayment::RECEIPT, $receipt, 'recordPayments', $actor);
            }

            $this->settleDeposit($project, $actor);

            return $payment;
        });

        if ($payment->outcome === ProjectPayment::PENDING) {
            app(CheckSquarePayment::class)->handle($payment);

            return $payment->refresh();
        }

        if ($payment->counts()) {
            $this->sendPaymentToQuickBooks->afterCounting($payment);
        }

        return $payment;
    }

    /**
     * Finance approves a cash or check payment once they see it in the bank
     * account (decision 163): it counts from then on. Someone other than
     * who recorded it approves it; the Owner is the exception.
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function approvePayment(Project $project, int $paymentId, User $actor): ProjectPayment
    {
        $payment = $this->held($project, $actor, 'approvePayments', function (Project $project) use ($paymentId, $actor): ProjectPayment {
            $payment = $this->paymentOf($project, $paymentId);

            if (! $payment->isAwaitingApproval()) {
                throw ValidationException::withMessages(['payment' => __('This payment does not wait for approval.')]);
            }

            if ($payment->posting_missing_at || $payment->outcome === ProjectPayment::CONFLICT) {
                throw ValidationException::withMessages(['payment' => __('Resolve the payment mismatch before approving it.')]);
            }

            if ($payment->outcome === ProjectPayment::PENDING) {
                throw ValidationException::withMessages(['payment' => __('Wait for Square to confirm the result.')]);
            }

            if ($payment->invoice->isVoided() || Payments::for($project)->paidOnCents($payment->invoice) + $payment->amount_cents > $payment->invoice->amount_cents) {
                throw ValidationException::withMessages(['payment' => __('Check the invoice balance before approving this payment.')]);
            }

            if ($payment->recorded_by === $actor->id && ! $actor->holdsRole(Role::Owner)) {
                throw ValidationException::withMessages(['payment' => __('You recorded this payment. Someone else in Finance approves it once they see it in the bank account.')]);
            }

            $payment->forceFill(['outcome' => null, 'approved_at' => now(), 'approved_by' => $actor->id, 'approved_by_name' => $actor->name])->save();

            $this->recordAuditEvent->handle(
                AuditAction::ProjectPaymentApproved,
                $project,
                actor: $actor,
                after: ['invoice' => $payment->invoice->label(), 'amount_cents' => $payment->amount_cents, 'method' => $payment->methodLabel()],
                location: $project->location,
            );

            $this->settleDeposit($project, $actor);

            return $payment;
        });

        $this->sendPaymentToQuickBooks->afterCounting($payment);

        return $payment;
    }

    /**
     * Finance reverses a payment recorded wrongly, or one that did not go
     * through, with why. It no longer counts; the record is kept.
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function reversePayment(Project $project, int $paymentId, ?string $reason, User $actor): ProjectPayment
    {
        $payment = $this->held($project, $actor, 'approvePayments', function (Project $project) use ($paymentId, $reason, $actor): ProjectPayment {
            $payment = $this->paymentOf($project, $paymentId);

            if ($payment->outcome === ProjectPayment::PENDING) {
                throw ValidationException::withMessages(['paymentReason' => __('Check Square before reversing a pending attempt.')]);
            }

            if ($payment->from_quickbooks) {
                throw ValidationException::withMessages(['paymentReason' => __('This payment was made in QuickBooks. Remove it there, then press "Check QuickBooks": it is reversed here by itself.')]);
            }
            $reason = $this->reason($reason, 'paymentReason', __('Say why it is reversed.'), ProjectPayment::REASON_LENGTH);

            $payment->forceFill(['reversed_at' => now(), 'reversed_by' => $actor->id, 'reversed_by_name' => $actor->name, 'reversed_reason' => $reason])->save();

            $this->recordAuditEvent->handle(
                AuditAction::ProjectPaymentReversed,
                $project,
                actor: $actor,
                before: ['invoice' => $payment->invoice->label(), 'amount_cents' => $payment->amount_cents, 'method' => $payment->methodLabel()],
                location: $project->location,
                reason: $reason,
            );

            $this->settleDeposit($project, $actor);

            return $payment;
        });

        $this->sendPaymentToQuickBooks->afterReversal($payment);

        return $payment;
    }

    /**
     * Settle the deposit after payments changed outside this class: read
     * from QuickBooks (slice 38, step 38d).
     */
    public function settle(Project $project, ?User $actor): void
    {
        DB::transaction(function () use ($project, $actor): void {
            $this->settleDeposit(Project::query()->with('location')->lockForUpdate()->findOrFail($project->id), $actor);
        });
    }

    /**
     * Keep when the deposit was paid in full (step 17b): the moment it is,
     * the Production Manager is told and has 24 hours to call the customer
     * (decision 162, question 8). A reversal that leaves it unpaid clears it.
     */
    private function settleDeposit(Project $project, ?User $actor): void
    {
        $paid = Payments::for($project)->depositIsPaid();

        if ($paid) {
            // The full deposit collected is one of the advance's conditions (slice 20, step 20a).
            $this->recordCommission->considerAdvance($project, $actor);
        }

        if ($paid) {
            // Paid, it goes through to Production (slice 39).
            $this->releaseToProduction->consider($project, $actor);
        }

        if ($paid && $project->deposit_paid_at === null) {
            $project->forceFill(['deposit_paid_at' => now()])->save();

            if ($project->production_manager_id !== null && $project->welcome_call_on === null) {
                User::query()->find($project->production_manager_id)?->notify(new ProjectNotice($project->id, ProjectNotice::DEPOSIT_PAID));
            }
        } elseif (! $paid && $project->deposit_paid_at !== null) {
            $project->forceFill(['deposit_paid_at' => null])->save();
        }
    }

    private function paymentOf(Project $project, int $paymentId): ProjectPayment
    {
        return ProjectPayment::query()->with('invoice')->where('project_id', $project->id)->whereNull('reversed_at')->find($paymentId)
            ?? throw ValidationException::withMessages(['payment' => __('This payment was changed since. Reload the page.')]);
    }

    /**
     * A day typed as "2026-10-22", not after today where the Project is.
     *
     * @throws ValidationException
     */
    private function pastDay(Project $project, ?string $typed, string $field, string $missing, string $future): CarbonImmutable
    {
        $day = RoughTimeframe::typed($typed, $field, $missing);

        if ($day->greaterThan(RoughTimeframe::today($project->location))) {
            throw ValidationException::withMessages([$field => $future]);
        }

        return $day;
    }

    /**
     * @throws ValidationException
     */
    private function reason(?string $reason, string $field, string $missing, int $length): string
    {
        $reason = trim((string) $reason);

        if ($reason === '' || mb_strlen($reason) > $length) {
            throw ValidationException::withMessages([$field => $reason === '' ? $missing : __('Keep this to :max characters or fewer.', ['max' => $length])]);
        }

        return $reason;
    }

    /**
     * Read the Project as it is now, held so two changes cannot cross, and
     * check the person may do this.
     *
     * @template TResult
     *
     * @param  Closure(Project): TResult  $apply
     * @return TResult
     */
    private function held(Project $project, User $actor, string $ability, Closure $apply): mixed
    {
        return DB::transaction(function () use ($project, $actor, $ability, $apply): mixed {
            $project = Project::query()->with('location')->lockForUpdate()->findOrFail($project->id);

            Gate::forUser($actor)->authorize($ability, $project);

            return $apply($project);
        });
    }
}
