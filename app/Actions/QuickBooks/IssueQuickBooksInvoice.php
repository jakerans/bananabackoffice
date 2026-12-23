<?php

namespace App\Actions\QuickBooks;

use App\Actions\Audit\RecordAuditEvent;
use App\Enums\AuditAction;
use App\Models\Project;
use App\Models\ProjectInvoice;
use App\Models\QuickBooksConnection;
use App\Models\User;
use App\Support\Queue\CallingHours;
use App\Support\QuickBooks\InvoiceLock;
use App\Support\QuickBooks\QuickBooksClient;
use App\Support\QuickBooks\QuickBooksUnavailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class IssueQuickBooksInvoice
{
    public function __construct(
        private QuickBooksClient $client,
        private RecordAuditEvent $recordAuditEvent,
    ) {}

    /**
     * One invoice per job and kind until voided. Hold a short-lived mutex
     * across the network call, never a database transaction. The provider ID
     * is reproducible even if we crash after QuickBooks accepts the request.
     *
     * @param  array<string, mixed>  $body
     */
    public function handle(QuickBooksConnection $connection, Project $project, string $kind, User $actor, array $body, bool $afterSale = false): ProjectInvoice
    {
        return InvoiceLock::forProject($project, function () use ($connection, $project, $kind, $actor, $body, $afterSale): ProjectInvoice {
            $generation = DB::transaction(function () use ($connection, $project, $kind, $actor, $afterSale): int {
                $job = $this->lockedJob($connection, $project, $kind, $actor, $afterSale);

                return (int) $job->invoices()->where('kind', $kind)->max('id');
            });

            $intent = "job:{$project->id}:{$kind}:after:{$generation}";
            $kept = $this->client->post($connection, 'invoice', [...$connection->tags($project->location_id), ...$body], intent: $intent)['Invoice'] ?? null;
            if (! is_array($kept) || ! filled($kept['Id'] ?? null) || ! is_numeric($kept['TotalAmt'] ?? null)) {
                throw new QuickBooksUnavailable(__('Check the invoice in QuickBooks. The invoice number or total could not be confirmed.'));
            }

            return DB::transaction(function () use ($connection, $project, $kind, $actor, $kept, $afterSale, $generation): ProjectInvoice {
                $job = $this->lockedJob($connection, $project, $kind, $actor, $afterSale);
                if ((int) $job->invoices()->where('kind', $kind)->max('id') !== $generation) {
                    throw new QuickBooksUnavailable(__('The invoice changed. Review this job in QuickBooks.'));
                }

                $invoice = new ProjectInvoice;
                $invoice->forceFill([
                    'project_id' => $job->id,
                    'kind' => $kind,
                    'number' => mb_substr((string) ($kept['DocNumber'] ?? $kept['Id']), 0, ProjectInvoice::NUMBER_LENGTH),
                    'amount_cents' => (int) round(((float) $kept['TotalAmt']) * 100),
                    'sent_on' => $kept['TxnDate'] ?? now()->setTimezone(CallingHours::timezoneFor($job->location))->toDateString(),
                    'quickbooks_invoice_id' => (string) $kept['Id'],
                    'recorded_by' => $actor->id,
                    'recorded_by_name' => $actor->name,
                ])->save();

                $details = ['invoice' => ProjectInvoice::KINDS[$kind], 'number' => $invoice->number, 'amount_cents' => $invoice->amount_cents, 'made_in' => 'QuickBooks'];
                if ($kind === ProjectInvoice::KIND_FINAL) {
                    $details['tax_cents'] = (int) round(((float) ($kept['TxnTaxDetail']['TotalTax'] ?? 0)) * 100);
                }
                $this->recordAuditEvent->handle(AuditAction::ProjectInvoiceRecorded, $job, actor: $actor, after: $details, location: $job->location);

                return $invoice;
            });
        });
    }

    private function lockedJob(QuickBooksConnection $connection, Project $project, string $kind, User $actor, bool $afterSale): Project
    {
        $job = Project::query()->with('location')->lockForUpdate()->findOrFail($project->id);
        if (! $afterSale || $kind !== ProjectInvoice::KIND_DEPOSIT) {
            Gate::forUser($actor)->authorize('recordPayments', $job);
        }

        if ($job->isCancelled() || QuickBooksConnection::forOffice($job->location_id)?->id !== $connection->id
            || ! QuickBooksConnection::query()->whereKey($connection->id)->where('realm_id', $connection->realm_id)->exists()
            || $job->invoices()->where('kind', $kind)->whereNull('voided_at')->exists()) {
            throw new QuickBooksUnavailable(__('This job, invoice or QuickBooks connection changed. Check the invoice before continuing.'));
        }

        return $job;
    }
}
