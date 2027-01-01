<?php

namespace App\Actions\QuickBooks;

use App\Actions\Audit\RecordAuditEvent;
use App\Actions\ContactCenter\PainterDays;
use App\Actions\ContactCenter\TextPainterInvoice;
use App\Actions\Queue\EndLeadCadence;
use App\Enums\AuditAction;
use App\Enums\CadenceEndReason;
use App\Models\Lead;
use App\Models\PainterDay;
use App\Models\PainterDayBooking;
use App\Models\QuickBooksConnection;
use App\Models\User;
use App\Support\QuickBooks\QuickBooksClient;
use App\Support\QuickBooks\QuickBooksUnavailable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PainterDeposit
{
    public function __construct(
        private QuickBooksClient $client,
        private PainterDays $days,
        private TextPainterInvoice $text,
        private RecordAuditEvent $audit
    ) {}

    private function fail(string $reason): never
    {
        throw ValidationException::withMessages(['checkout' => $reason]);
    }

    private function connection(Lead $lead, PainterDayBooking $booking): QuickBooksConnection
    {
        $connection = QuickBooksConnection::forOffice($lead->location_id);
        if (! QuickBooksClient::isConfigured() || ! $connection || $connection->needsReconnecting()
            || (! app()->isProduction() && ! QuickBooksClient::isSandbox())
            || ($booking->realm_hash && ! hash_equals($booking->realm_hash, hash('sha256', $connection->realm_id)))) {
            $this->fail(__('Check the QuickBooks connection for this location. Development requires a sandbox company.'));
        }

        return $connection;
    }

    private function locked(User $actor, int $leadId, int $id): PainterDayBooking
    {
        $lead = Lead::query()->lockForUpdate()->findOrFail($leadId);
        $this->days->authorize($lead, $actor);
        $booking = PainterDayBooking::query()->where('lead_id', $leadId)->lockForUpdate()->findOrFail($id);
        $booking->setRelation('lead', $lead);
        $booking->setRelation('day', PainterDay::query()->lockForUpdate()->findOrFail($booking->painter_day_id));

        return $booking;
    }

    private function requireHold(PainterDayBooking $booking): void
    {
        if ($booking->confirmed_at || $booking->review_at || ! $this->days->valid($booking->lead, $booking->day, $booking->terms_hash)
            || ! $booking->expires_at->isFuture()) {
            $this->fail(__('Stop payment. The hold expired or the booking changed. Review any existing invoice before continuing.'));
        }
    }

    public function request(User $actor, int $leadId, int $id, string $method, bool $consent, bool $privateCall): void
    {
        if (! in_array($method, ['sms', 'manual'], true) || ! $consent || ($method === 'manual' && ! $privateCall)) {
            $this->fail(__('Obtain permission first. For manual entry verify recording and transcription are off.'));
        }

        $done = Cache::lock('painter-invoice-'.$id, 120)->get(function () use ($actor, $leadId, $id, $method): bool {
            $booking = DB::transaction(function () use ($actor, $leadId, $id, $method): PainterDayBooking {
                $booking = $this->locked($actor, $leadId, $id);
                abort_unless($actor->id === $booking->setter_id, 403);
                $this->requireHold($booking);
                if (($booking->method && $booking->method !== $method) || $booking->sms_attempted_at) {
                    $this->fail(__('A payment request already exists. Check that invoice.'));
                }
                if ($method === 'sms') {
                    $this->text->ready($booking->lead);
                }
                $connection = $this->connection($booking->lead, $booking);
                if (! $booking->authorized_at) {
                    $booking->forceFill(['authorized_at' => now(), 'method' => $method, 'realm_hash' => hash('sha256', $connection->realm_id)])->save();
                    $this->audit->handle(AuditAction::PainterDayAuthorized, $booking->lead, $actor,
                        after: ['booking' => $booking->id, 'method' => $method, 'deposit' => $booking->deposit_cents, 'private_call_confirmed' => $method === 'manual'], location: $booking->lead->location);
                }

                return $booking;
            });

            $connection = $this->connection($booking->lead, $booking);
            if (! $booking->invoice_ref) {
                $this->issue($booking, $connection, $actor);
            }
            if ($method === 'sms') {
                $invoice = $this->invoice($booking, $connection);
                if (! ($invoice['AllowOnlineCreditCardPayment'] ?? false) || $this->cents($invoice['Balance'] ?? null) !== $booking->deposit_cents) {
                    $this->fail(__('Check card payments and the open balance in QuickBooks before texting.'));
                }
                $fresh = DB::transaction(fn () => $this->locked($actor, $leadId, $id));
                $this->requireHold($fresh);
                $this->text->handle($fresh->lead, $fresh, $invoice['InvoiceLink'] ?? '');
                $this->audit->handle(AuditAction::PainterDayText, $fresh->lead, $actor, after: ['booking' => $id], location: $fresh->lead->location);
            }

            return true;
        });
        if (! $done) {
            $this->fail(__('This invoice is being prepared. Check again in a moment.'));
        }
    }

    private function issue(PainterDayBooking $booking, QuickBooksConnection $connection, User $actor): void
    {
        $lead = $booking->lead;
        $property = $lead->property;
        $address = array_filter(['Line1' => $property->address_line1, 'Line2' => $property->address_line2,
            'City' => $property->address_city, 'CountrySubDivisionCode' => $property->address_state, 'PostalCode' => $property->address_postal_code, 'Country' => 'USA']);
        $customer = app(SyncEstimateToQuickBooks::class)->customer($connection, $lead, $address);
        $item = app(FinalizeSaleInQuickBooks::class)->depositItem($connection);
        $amount = $booking->deposit_cents / 100;
        $body = [
            ...$connection->tags($lead->location_id),
            'CustomerRef' => ['value' => $customer], 'BillAddr' => $address, 'ShipAddr' => $address,
            'AllowOnlineCreditCardPayment' => true, 'AllowOnlineACHPayment' => false,
            'Line' => [['DetailType' => 'SalesItemLineDetail', 'Amount' => $amount,
                'Description' => 'Painter for a Day deposit · '.$booking->day->work_date.' · reservation '.$booking->id,
                'SalesItemLineDetail' => ['ItemRef' => ['value' => $item], 'Qty' => 1, 'UnitPrice' => $amount, 'TaxCodeRef' => ['value' => 'NON']]]],
        ];
        if (filled($lead->contact->email)) {
            $body['BillEmail'] = ['Address' => $lead->contact->email];
        }
        $this->requireHold($booking);
        $invoice = $this->client->post($connection, 'invoice', $body, intent: 'painter-day:'.$booking->id)['Invoice'];
        if ($this->cents($invoice['TotalAmt']) !== $booking->deposit_cents || ($invoice['CurrencyRef']['value'] ?? 'USD') !== 'USD') {
            $this->fail(__('Check the invoice total before accepting payment.'));
        }
        DB::transaction(function () use ($booking, $customer, $invoice, $lead, $actor): void {
            $booking->forceFill(['customer_ref' => $customer, 'invoice_ref' => (string) $invoice['Id'], 'invoice_number' => $invoice['DocNumber'] ?? null])->save();
            $this->audit->handle(AuditAction::PainterDayInvoice, $lead, $actor, after: ['booking' => $booking->id, 'invoice' => $booking->invoice_ref], location: $lead->location);
        });
    }

    private function cents(mixed $amount): ?int
    {
        return is_numeric($amount) ? (int) round((float) $amount * 100) : null;
    }

    /** @return array<string,mixed> */
    private function invoice(PainterDayBooking $booking, QuickBooksConnection $connection): array
    {
        $invoice = $this->client->get($connection, 'invoice/'.$booking->invoice_ref, ['include' => 'invoiceLink'])['Invoice'] ?? [];
        $department = $connection->tags($booking->lead->location_id)['DepartmentRef']['value'] ?? null;
        if ((string) ($invoice['Id'] ?? '') !== $booking->invoice_ref || ($invoice['CustomerRef']['value'] ?? null) !== $booking->customer_ref
            || ($department && ($invoice['DepartmentRef']['value'] ?? null) !== $department)
            || ($invoice['CurrencyRef']['value'] ?? 'USD') !== 'USD' || $this->cents($invoice['TotalAmt'] ?? null) !== $booking->deposit_cents) {
            throw new QuickBooksUnavailable(__('Verify the invoice in QuickBooks.'));
        }

        return $invoice;
    }

    public function check(User $actor, int $leadId, int $id): void
    {
        $booking = DB::transaction(fn () => $this->locked($actor, $leadId, $id));
        if ($booking->confirmed_at || $booking->review_at) {
            return;
        }
        if (! $booking->invoice_ref) {
            $this->fail(__('No invoice to check yet.'));
        }
        $connection = $this->connection($booking->lead, $booking);
        $invoice = $this->invoice($booking, $connection);
        $links = collect(is_array($invoice['LinkedTxn'] ?? null) ? $invoice['LinkedTxn'] : [])->where('TxnType', 'Payment');
        $paymentId = (string) ($links->first()['TxnId'] ?? '');
        if ($this->cents($invoice['Balance'] ?? null) !== 0 || $links->count() !== 1 || ! ctype_digit($paymentId)) {
            $this->fail(__('No verified deposit yet. Do not take another payment.'));
        }
        $payment = $this->client->get($connection, 'payment/'.$paymentId)['Payment'] ?? [];
        $processor = $payment['CreditCardPayment']['CreditChargeResponse']['CCTransId'] ?? null;
        $line = $payment['Line'][0] ?? [];
        if (blank($processor) || (string) ($payment['Id'] ?? '') !== $paymentId
            || ($payment['CustomerRef']['value'] ?? null) !== $booking->customer_ref
            || ($payment['CurrencyRef']['value'] ?? 'USD') !== 'USD'
            || $this->cents($payment['TotalAmt'] ?? null) !== $booking->deposit_cents
            || count($payment['Line'] ?? []) !== 1 || count($line['LinkedTxn'] ?? []) !== 1
            || ($line['LinkedTxn'][0]['TxnType'] ?? null) !== 'Invoice'
            || (string) ($line['LinkedTxn'][0]['TxnId'] ?? '') !== $booking->invoice_ref
            || $this->cents($line['Amount'] ?? null) !== $booking->deposit_cents) {
            $this->fail(__('Payment evidence is incomplete. Review the receipt in QuickBooks without charging again.'));
        }

        DB::transaction(function () use ($actor, $leadId, $id, $paymentId, $processor): void {
            $booking = $this->locked($actor, $leadId, $id);
            if ($booking->confirmed_at || $booking->review_at) {
                return;
            }
            $this->connection($booking->lead, $booking);
            $receipt = hash('sha256', $booking->realm_hash.'|'.$processor);
            if (PainterDayBooking::query()->where('receipt_hash', $receipt)->exists()) {
                $this->fail(__('That receipt has already been applied. Check QuickBooks.'));
            }
            $valid = $this->days->valid($booking->lead, $booking->day, $booking->terms_hash)
                && ! $booking->day->bookings()->whereKeyNot($id)->whereNotNull('confirmed_at')->exists()
                && $booking->expires_at->isFuture();
            $booking->forceFill(['receipt_hash' => $receipt, ($valid ? 'confirmed_at' : 'review_at') => now()])->save();
            if ($valid) {
                app(EndLeadCadence::class)->forLead($booking->lead, CadenceEndReason::Connected, $actor);
            }
            $this->audit->handle($valid ? AuditAction::PainterDayConfirmed : AuditAction::PainterDayReview, $booking->lead, $actor,
                after: ['booking' => $id, 'payment' => $paymentId, 'deposit' => $booking->deposit_cents], location: $booking->lead->location);
        });
    }
}
