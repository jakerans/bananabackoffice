<?php

namespace App\Actions\Projects;

use App\Actions\Attachments\AttachFile;
use App\Actions\Audit\RecordAuditEvent;
use App\Enums\AuditAction;
use App\Models\Location;
use App\Models\MonthlyClose;
use App\Models\Project;
use App\Models\ProjectCost;
use App\Models\Purchase;
use App\Models\User;
use App\Support\Money;
use App\Support\Projects\JobCosting;
use App\Support\Projects\RoughTimeframe;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ManagePurchases
{
    public function __construct(private RecordAuditEvent $audit, private AttachFile $files) {}

    public function reserve(Project $job, User $actor, string $vendor, string $amount, string $kind, string $reason): Purchase
    {
        return DB::transaction(function () use ($job, $actor, $vendor, $amount, $kind, $reason): Purchase {
            $job = Project::query()->with('location')->lockForUpdate()->findOrFail($job->id);
            Gate::forUser($actor)->authorize('manageCosts', $job);
            abort_unless($actor->can('manageLocation', [Purchase::class, $job->location]) || $actor->id === $job->production_manager_id, 403);
            $budget = JobCosting::for($job);
            if ($budget->state() !== JobCosting::OPEN) {
                self::refuse('Only open jobs can reserve purchases.');
            }
            $vendor = trim($vendor);
            $reason = trim($reason);
            validator(compact('vendor', 'reason', 'kind'), ['vendor' => 'required|string|max:120', 'reason' => 'required|string|max:500', 'kind' => ['required', Rule::in(array_keys(ProjectCost::KINDS))]])->validate();
            $cents = Money::toCents($amount) ?? self::refuse('Enter a valid amount.');
            $over = max(0, $cents - $budget->remainingCents());
            $purchase = new Purchase;
            $purchase->forceFill(['location_id' => $job->location_id, 'project_id' => $job->id, 'requested_by' => $actor->id, 'vendor' => $vendor, 'kind' => $kind, 'amount_cents' => $cents, 'cap_cents' => $cents, 'over_cents' => $over, 'reason' => $reason, 'state' => $over ? 'requested' : 'reserved'])->save();
            $this->record($purchase, $actor);

            return $purchase;
        });
    }

    /** Called while the job is locked, including expenses entered directly on the job. */
    public function capture(ProjectCost $cost, JobCosting $before, User $actor): void
    {
        $order = Purchase::query()->where('project_id', $cost->project_id)->where('state', 'reserved')->lockForUpdate()->get()->first(fn (Purchase $p): bool => $p->number() === $cost->purchase_order);
        if (! $order && preg_match('/^PO-\d+-\d+$/iD', (string) $cost->purchase_order)) {
            throw ValidationException::withMessages(['costPurchaseOrder' => __('Check the purchase number. It must be open on this job.')]);
        }
        if ($order && ($order->kind !== $cost->kind || mb_strtolower($order->vendor) !== mb_strtolower($cost->vendor))) {
            throw ValidationException::withMessages(['costPurchaseOrder' => __('Check the vendor and category on this purchase order.')]);
        }
        $purchase = $order ?? new Purchase;
        $over = max(0, $cost->amount_cents - ($before->remainingCents() + ($order->cap_cents ?? 0)));
        $approved = $order?->approved_by !== null && $cost->amount_cents <= $order->cap_cents;
        $purchase->forceFill(['location_id' => $before->project->location_id, 'project_id' => $cost->project_id, 'project_cost_id' => $cost->id, 'requested_by' => $order->requested_by ?? $actor->id, 'vendor' => $cost->vendor, 'kind' => $cost->kind, 'spent_on' => $cost->spent_on, 'amount_cents' => $cost->amount_cents, 'over_cents' => $over, 'state' => $over && ! $approved ? 'overrun' : 'review'])->save();
        $this->record($purchase, $actor);
    }

    public function void(ProjectCost $cost, User $actor): void
    {
        $purchase = Purchase::query()->where('project_cost_id', $cost->id)->lockForUpdate()->first();
        if (! $purchase) {
            return;
        }
        if (in_array($purchase->state, ['posting', 'posted'], true)) {
            throw ValidationException::withMessages(['costReason' => __('Check the QuickBooks posting with Finance before correcting this purchase.')]);
        }
        $purchase->forceFill(['state' => 'void', 'identity' => null])->save();
        $this->record($purchase, $actor);
    }

    public function decide(int $id, string $decision, User $actor, string $expected): void
    {
        DB::transaction(function () use ($id, $decision, $actor, $expected): void {
            $jobId = Purchase::query()->findOrFail($id)->project_id;
            $job = $jobId ? Project::query()->lockForUpdate()->findOrFail($jobId) : null;
            $p = Purchase::query()->lockForUpdate()->findOrFail($id);
            $gate = Gate::forUser($actor);
            $gate->authorize('view', $p);
            if ($p->state !== $expected) {
                self::refuse('This purchase changed. Refresh and check it.');
            }
            if ($decision === 'void' && ! $job && $p->state === 'review') {
                $gate->authorize($p->corporate ? 'corporate' : 'manageLocation', [Purchase::class, $p->location]);
                $p->forceFill(['identity' => null]);
                $p->state = 'void';
            } elseif ($decision === 'cancel' && in_array($p->state, ['requested', 'reserved'], true) && $job) {
                $gate->authorize('manageCosts', $job);
                $p->state = 'cancelled';
            } elseif (in_array($decision, ['approve', 'decline'], true) && in_array($p->state, ['requested', 'overrun', 'disputed'], true) && $job) {
                $gate->authorize('approve', $p);
                if ($p->state === 'requested') {
                    $budget = JobCosting::for($job);
                    if ($decision === 'approve' && ($job->isCancelled() || $budget->state() !== JobCosting::OPEN)) {
                        self::refuse('The job no longer accepts purchases.');
                    }
                    $p->over_cents = max(0, $p->amount_cents - $budget->remainingCents());
                    $p->state = $decision === 'approve' ? 'reserved' : 'declined';
                } else {
                    $p->state = $decision === 'approve' ? 'review' : 'disputed';
                }
                if ($decision === 'approve') {
                    $p->approved_by = $actor->id;
                }
            } elseif ($decision === 'review' && $p->state === 'review') {
                $gate->authorize('review', $p);
                if ($actor->id === $p->requested_by || $actor->id === $p->cost?->recorded_by) {
                    self::refuse('A different Finance reviewer must approve this expense.');
                }
                if (! $p->method || ! ($p->cost ?? $p)->receipts()->exists()) {
                    self::refuse('Add a receipt and payment details first.');
                }
                $p->state = 'ready';
                if (! $p->project_id && $p->spent_on) {
                    MonthlyClose::carry($p->spent_on->format('Y-m'), $p->corporate ? null : $p->location_id, $p->amount_cents, purchase: $p->id);
                }
                $p->reviewed_by = $actor->id;
            } else {
                self::refuse('Check the purchase status.');
            }
            $p->save();
            $this->record($p, $actor);
        });
    }

    /** @param array<string,mixed> $data */
    public function expense(Location $location, User $actor, array $data, ?UploadedFile $receipt, ?int $id = null): Purchase
    {
        return DB::transaction(function () use ($location, $actor, $data, $receipt, $id): Purchase {
            $location = Location::query()->lockForUpdate()->findOrFail($location->id);
            $bookOwner = (int) (DB::table('quickbooks_locations')->where('location_id', $location->id)->value('owner_id') ?? $location->id);
            if ($id) {
                $p = Purchase::query()->where('location_id', $location->id)->lockForUpdate()->findOrFail($id);
                Gate::forUser($actor)->authorize('view', $p);
                if (! in_array($p->state, ['review', 'overrun', 'disputed'], true)) {
                    self::refuse('This purchase is no longer editable.');
                }
            } else {
                $corporate = ($data['corporate'] ?? false) === true;
                Gate::forUser($actor)->authorize($corporate ? 'corporate' : 'manageLocation', [Purchase::class, $location]);
                $p = new Purchase;
                $p->corporate = $corporate;
            }
            $data = validator($data, ['vendor' => $id ? 'exclude' : 'required|string|max:120', 'amount' => $id ? 'exclude' : 'required|string', 'kind' => $id ? 'exclude' : ['required', Rule::in(array_keys(Purchase::OVERHEAD))], 'spent' => $id ? 'exclude' : 'required|date_format:Y-m-d|before_or_equal:'.RoughTimeframe::today($location)->toDateString(), 'method' => ['required', Rule::in(array_keys(Purchase::METHODS))], 'funding' => ['nullable', 'string', 'max:64', 'not_regex:/\\d(?:[ -]?\\d){5,}/'], 'reference' => 'required|string|max:80', 'due' => 'nullable|required_if:method,bill|date_format:Y-m-d'])->validate();
            if (! $id) {
                $p->forceFill(['location_id' => $location->id, 'requested_by' => $actor->id, 'kind' => $data['kind'], 'vendor' => trim($data['vendor']), 'spent_on' => $data['spent'], 'amount_cents' => Money::toCents($data['amount']) ?? self::refuse('Enter a valid amount.'), 'state' => 'review']);
            }
            $reference = trim($data['reference']);
            $identity = Purchase::identity($bookOwner, $p->vendor, $reference);
            if ($data['method'] === 'bill' && $data['due'] < $p->spent_on?->toDateString()) {
                self::refuse('The due date cannot precede the bill date.');
            }
            if (Purchase::query()->where('identity', $identity)->when($id, fn ($q) => $q->whereKeyNot($id))->exists()) {
                self::refuse('That vendor reference is already recorded. Review the original.');
            }
            $p->forceFill(['funding_label' => trim($data['funding'] ?? '') ?: null, 'reference' => $reference, 'identity' => $identity, 'method' => $data['method'], 'due_on' => $data['method'] === 'bill' ? $data['due'] : null])->save();
            if ($receipt) {
                if ($p->cost) {
                    $this->files->handle($p->cost, ProjectCost::RECEIPT, $receipt, 'manageCosts', $actor);
                } else {
                    $this->files->handle($p, 'receipt', $receipt, 'view', $actor);
                }
            }
            $this->record($p, $actor);

            return $p;
        });
    }

    public function record(Purchase $p, User $actor): void
    {
        $this->audit->handle(AuditAction::PurchaseChanged, $p, actor: $actor, after: $p->only(['state', 'corporate', 'vendor', 'amount_cents', 'over_cents', 'kind', 'method', 'funding_label', 'project_id', 'project_cost_id', 'due_on', 'quickbooks_id', 'balance_cents']), location: $p->location, reason: $p->reason);
    }

    public static function refuse(string $message): never
    {
        throw ValidationException::withMessages(['purchase' => __($message)]);
    }
}
