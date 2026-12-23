<?php

namespace App\Actions\Projects;

use App\Actions\Audit\RecordAuditEvent;
use App\Enums\AuditAction;
use App\Models\Project;
use App\Models\ProjectPayment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ReviewBankTransfer
{
    public const string SETTLE = 'settle';

    public const string RETURN = 'return';

    public const string RECONCILE = 'reconcile';

    public function __construct(private RecordPayments $payments, private RecordAuditEvent $audit) {}

    public function handle(Project $project, int $paymentId, string $decision, User $actor): void
    {
        DB::transaction(function () use ($project, $paymentId, $decision, $actor): void {
            $job = Project::query()->with('location')->lockForUpdate()->findOrFail($project->id);
            Gate::forUser($actor)->authorize('approvePayments', $job);
            $payment = $job->payments()->where('method', 'ach')->lockForUpdate()->findOrFail($paymentId);
            $changes = match (true) {
                $decision === self::SETTLE && $payment->counts() && $payment->settled_at === null && ! $payment->posting_missing_at => ['settled_at' => now()],
                $decision === self::RETURN && $payment->counts() => [
                    'outcome' => ProjectPayment::RETURNED, 'reversed_at' => now(), 'reversed_by' => $actor->id,
                    'reversed_by_name' => $actor->name, 'reversed_reason' => __('Bank confirmed an ACH return.'),
                ],
                $decision === self::RECONCILE && $payment->outcome === ProjectPayment::RETURNED && ! $payment->reconciled_at => ['reconciled_at' => now()],
                default => throw ValidationException::withMessages(['payment' => __('This payment changed. Refresh and check the current status.')]),
            };
            $payment->forceFill($changes)->save();
            $this->audit->handle($decision === self::RETURN ? AuditAction::ProjectPaymentReversed : AuditAction::ProjectPaymentReviewed,
                $job, actor: $actor, before: ['method' => $payment->methodLabel(), 'amount_cents' => $payment->amount_cents], after: ['payment_id' => $payment->id, 'invoice' => $payment->invoice->label(),
                    'amount_cents' => $payment->amount_cents, 'method' => $payment->methodLabel(), 'decision' => $decision],
                location: $job->location, reason: $decision === self::RETURN ? $payment->reversed_reason : null);

            if ($decision === self::RETURN) {
                $this->payments->settle($job, $actor);
            }
        });
    }
}
