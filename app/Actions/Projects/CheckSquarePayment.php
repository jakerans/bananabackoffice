<?php

namespace App\Actions\Projects;

use App\Actions\Audit\RecordAuditEvent;
use App\Actions\QuickBooks\SendPaymentToQuickBooks;
use App\Enums\AuditAction;
use App\Models\Project;
use App\Models\ProjectPayment;
use App\Support\Projects\Payments;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** Verify an existing Square card payment. Never initiate or repeat a charge. */
class CheckSquarePayment
{
    public function __construct(
        private RecordPayments $record,
        private SendPaymentToQuickBooks $posting,
        private RecordAuditEvent $audit,
    ) {}

    public static function configured(int $location): bool
    {
        return filled(config('services.square.token'))
            && filled(config('services.square.locations.'.$location))
            && in_array(config('services.square.environment'), ['sandbox', 'production'], true);
    }

    public function handle(ProjectPayment $attempt): bool
    {
        $attempt->refresh();
        $location = $attempt->project->location_id;
        if (! self::configured($location) || $attempt->provider !== ProjectPayment::SQUARE || $attempt->outcome !== ProjectPayment::PENDING || ! $attempt->isAwaitingApproval()) {
            return false;
        }

        $base = config('services.square.environment') === 'production' ? 'https://connect.squareup.com' : 'https://connect.squareupsandbox.com';
        try {
            $response = Http::withToken(config('services.square.token'))->acceptJson()->withoutRedirecting()
                ->connectTimeout(3)->timeout(8)->get($base.'/v2/payments/'.rawurlencode((string) $attempt->reference));
        } catch (ConnectionException) {
            return false;
        }

        if (! $response->successful() && ! in_array($response->status(), [400, 404], true)) {
            return false;
        }

        $data = $response->successful() ? $response->json('payment') : null;
        $matches = is_array($data)
            && ($data['id'] ?? null) === $attempt->reference
            && ($data['location_id'] ?? null) === config('services.square.locations.'.$location)
            && ($data['total_money']['amount'] ?? null) === $attempt->amount_cents
            && ($data['total_money']['currency'] ?? null) === 'USD'
            && ($data['source_type'] ?? null) === 'CARD'
            && ($data['refunded_money']['amount'] ?? 0) === 0;
        $linked = $matches && ($data['reference_id'] ?? null) === 'invoice-'.$attempt->project_invoice_id;

        $status = $matches ? ($data['status'] ?? null) : null;
        if (in_array($status, ['APPROVED', 'PENDING'], true)) {
            return true;
        }

        $confirmed = DB::transaction(function () use ($attempt, $status, $location, $linked, $matches, $data): ?ProjectPayment {
            $job = Project::query()->with('location')->lockForUpdate()->findOrFail($attempt->project_id);
            $payment = $job->payments()->lockForUpdate()->findOrFail($attempt->id);
            if ($payment->outcome !== ProjectPayment::PENDING || ! $payment->isAwaitingApproval()) {
                return null;
            }

            $invoice = $payment->invoice;
            $canApply = $job->location_id === $location && ! $job->isCancelled() && ! $invoice->isVoided()
                && Payments::for($job)->paidOnCents($invoice, true) <= $invoice->amount_cents;
            if ($status === 'COMPLETED' && $canApply && $linked) {
                $payment->forceFill(['outcome' => null, 'approved_at' => now(), 'approved_by_name' => 'Square']);
            } elseif (in_array($status, ['CANCELED', 'FAILED'], true)) {
                $payment->forceFill(['outcome' => ProjectPayment::FAILED, 'reversed_at' => now(), 'reversed_by_name' => 'Square',
                    'reversed_reason' => __('Square did not complete the payment.')]);
            } else {
                $conflict = is_array($data) && (! $matches || (! $linked && filled($data['reference_id'] ?? null)));
                $payment->forceFill(['outcome' => $conflict ? ProjectPayment::CONFLICT : ProjectPayment::REVIEW]);
            }
            $payment->save();
            $this->audit->handle(AuditAction::ProjectPaymentReviewed, $job, actor: null, after: [
                'payment_id' => $payment->id, 'provider' => 'Square', 'outcome' => $payment->statusLabel(), 'amount_cents' => $payment->amount_cents,
            ], location: $job->location);

            if (! $payment->counts()) {
                return null;
            }
            $this->record->settle($job, null);

            return $payment;
        });

        if ($confirmed !== null) {
            $this->posting->afterCounting($confirmed);
        }

        return true;
    }
}
