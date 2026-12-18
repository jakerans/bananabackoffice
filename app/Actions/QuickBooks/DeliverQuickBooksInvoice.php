<?php

namespace App\Actions\QuickBooks;

use App\Actions\Audit\RecordAuditEvent;
use App\Enums\AuditAction;
use App\Models\Project;
use App\Models\ProjectInvoice;
use App\Models\QuickBooksConnection;
use App\Models\User;
use App\Support\QuickBooks\InvoiceLock;
use App\Support\QuickBooks\QuickBooksClient;
use App\Support\QuickBooks\QuickBooksUnavailable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Commit the attempt before contacting QuickBooks. A lost response or a
 * failed final commit leaves a receipt that requires explicit human review.
 */
final class DeliverQuickBooksInvoice
{
    public function __construct(
        private QuickBooksClient $client,
        private RecordAuditEvent $audit,
    ) {}

    public function send(Project $project, ProjectInvoice $invoice, User $actor, bool $afterSale = false): bool
    {
        return $this->deliver($project, $invoice, $actor, $afterSale);
    }

    public function resolve(Project $project, ProjectInvoice $invoice, User $actor, int $attemptId, bool $sent): void
    {
        $this->deliver($project, $invoice, $actor, false, $attemptId, $sent);
    }

    private function deliver(Project $project, ProjectInvoice $invoice, User $actor, bool $afterSale, ?int $reviewId = null, bool $sent = false): bool
    {
        return InvoiceLock::forProject($project, function () use ($project, $invoice, $actor, $afterSale, $reviewId, $sent): bool {
            $attempt = DB::transaction(fn () => $this->reserve($project, $invoice, $actor, $afterSale, $reviewId, $sent));
            if (is_bool($attempt)) {
                return $attempt;
            }

            [$connection, $remoteId, $address, $attemptId] = $attempt;

            try {
                $this->client->email($connection, 'invoice/'.$remoteId, $address);
            } catch (QuickBooksUnavailable) {
                throw new QuickBooksUnavailable(__('QuickBooks did not confirm the email. Check the invoice in QuickBooks before trying again.'));
            }

            DB::transaction(function () use ($project, $invoice, $attemptId): void {
                $current = $this->currentInvoice($project, $invoice);
                if ($current->quickbooks_delivery_attempt_id !== $attemptId) {
                    throw new QuickBooksUnavailable(__('The invoice changed. Check its email history in QuickBooks.'));
                }

                DB::table('quickbooks_operations')->where('id', $attemptId)->update(['outcome' => 'sent', 'updated_at' => now()]);
                $this->markSent($current);
            });

            return true;
        });
    }

    /** @return bool|array{QuickBooksConnection, string, string, int} */
    private function reserve(Project $project, ProjectInvoice $invoice, User $actor, bool $afterSale, ?int $reviewId, bool $sent): bool|array
    {
        $job = Project::query()->with('location')->lockForUpdate()->findOrFail($project->id);
        $actor = User::query()->with('accessGrants')->find($actor->id) ?? throw new AuthorizationException;
        $current = $this->currentInvoice($job, $invoice);
        $remoteId = (string) $current->quickbooks_invoice_id;
        $address = trim((string) ($current->requested_email ?? $job->billingEmail()));
        $recipient = hash_hmac('sha256', $address, (string) config('app.key'));

        if ($reviewId !== null) {
            if ($current->quickbooks_delivery_attempt_id !== $reviewId) {
                throw new QuickBooksUnavailable(__('This email attempt has already been reviewed. Refresh the job.'));
            }
            if (! $current->canReviewDelivery($actor, $job)) {
                throw new AuthorizationException;
            }
        } else {
            if (! $afterSale || $current->kind !== ProjectInvoice::KIND_DEPOSIT) {
                Gate::forUser($actor)->authorize('recordPayments', $job);
            }
            if ($current->quickbooks_emailed_at !== null) {
                return true;
            }
            if ($current->deliveryNeedsReview()) {
                throw new QuickBooksUnavailable(__('Check the previous email attempt in QuickBooks before sending again.'));
            }
            if ($current->awaitsEmail() && ! $current->isSender($actor, $job)) {
                throw new AuthorizationException;
            }
            if ($address === '') {
                return false;
            }
        }

        $connection = QuickBooksConnection::query()->with('location')->where('location_id', $job->location_id)->whereNull('failed_at')->first()
            ?? throw new QuickBooksUnavailable(__('Connect QuickBooks for this location first.'));
        $realm = hash('sha256', $connection->realm_id);
        if (DB::table('quickbooks_operations')->where('kind', 'invoice')->where('subject_id', $job->id)
            ->where('remote_id', $remoteId)->where('realm_hash', '!=', $realm)->exists()) {
            throw new QuickBooksUnavailable(__('The QuickBooks company changed. Check the original invoice before continuing.'));
        }

        if ($reviewId !== null) {
            $this->review($job, $current, $actor, $reviewId, $sent, $realm, $recipient);
            if ($sent) {
                $this->markSent($current);

                return true;
            }
        }

        $attemptId = DB::table('quickbooks_operations')->insertGetId([
            'kind' => 'email',
            'request_id' => bin2hex(random_bytes(24)),
            'realm_hash' => $realm,
            'payload_hash' => hash('sha256', $remoteId.'|'.$recipient),
            'subject_id' => $current->id,
            'actor_id' => $actor->id,
            'recipient_hash' => $recipient,
            'remote_id' => $remoteId,
            'outcome' => 'uncertain',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $current->forceFill(['quickbooks_delivery_attempt_id' => $attemptId])->save();

        return [$connection, $remoteId, $address, $attemptId];
    }

    private function review(Project $job, ProjectInvoice $invoice, User $actor, int $reviewId, bool $sent, string $realm, string $recipient): void
    {
        $receipt = DB::table('quickbooks_operations')->where('id', $reviewId)->where('kind', 'email')->where('outcome', 'uncertain')
            ->where('subject_id', $invoice->id)->where('remote_id', $invoice->quickbooks_invoice_id)->where('realm_hash', $realm)
            ->lockForUpdate()->first();
        if ($receipt === null) {
            throw new QuickBooksUnavailable(__('Check the original invoice and QuickBooks company before continuing.'));
        }
        if (! $sent && ! hash_equals($receipt->recipient_hash, $recipient)) {
            throw new QuickBooksUnavailable(__('The email address changed. Verify the original address before sending again.'));
        }

        $outcome = $sent ? 'verified_sent' : 'verified_unsent';
        DB::table('quickbooks_operations')->where('id', $reviewId)->update(['outcome' => $outcome, 'resolved_by' => $actor->id, 'updated_at' => now()]);
        $this->audit->handle(AuditAction::ProjectInvoiceEmailReviewed, $job, actor: $actor,
            after: ['invoice_id' => $invoice->id, 'attempt_id' => $reviewId, 'outcome' => $outcome], location: $job->location);
    }

    private function currentInvoice(Project $job, ProjectInvoice $invoice): ProjectInvoice
    {
        $current = $job->invoices()->whereKey($invoice->id)->lockForUpdate()->first();
        if ($current === null || $current->kind !== $invoice->kind || $current->quickbooks_invoice_id === null || $current->isVoided() || $job->isCancelled()) {
            throw new QuickBooksUnavailable(__('This invoice is no longer available to send.'));
        }

        return $current;
    }

    private function markSent(ProjectInvoice $invoice): void
    {
        $invoice->forceFill(['quickbooks_emailed_at' => now(), 'quickbooks_delivery_attempt_id' => null])->save();
    }
}
