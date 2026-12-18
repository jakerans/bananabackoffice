<?php

namespace App\Models;

use App\Enums\Permission;
use App\Enums\Role;
use App\Support\Money;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * The deposit or the final invoice of a Project, as QuickBooks sent it
 * (docs/slice-17-customer-payments-plan.md, step 17a; decision 162).
 *
 * Its total includes the tax QuickBooks worked out, so it is recorded as
 * QuickBooks shows it. Only delivery and voiding change; never deleted.
 *
 * @property int $id
 * @property int $project_id
 * @property string $kind One of the KIND_ constants.
 * @property string $number QuickBooks' invoice number.
 * @property int $amount_cents The total, with tax.
 * @property Carbon $sent_on
 * @property int|null $recorded_by
 * @property string|null $recorded_by_name
 * @property string|null $quickbooks_invoice_id The invoice in QuickBooks, when Backoffice made it there (slice 38, step 38c).
 * @property Carbon|null $quickbooks_emailed_at When QuickBooks emailed it to the customer.
 * @property int|null $quickbooks_delivery_attempt_id The unresolved email receipt.
 * @property string|null $requested_email The recipient confirmed for this invoice.
 * @property-read User|null $recorder
 * @property Carbon|null $voided_at
 * @property int|null $voided_by
 * @property string|null $voided_by_name
 * @property string|null $voided_reason
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Project $project
 * @property-read Collection<int, ProjectPayment> $payments
 */
class ProjectInvoice extends Model
{
    public const string KIND_DEPOSIT = 'deposit';

    public const string KIND_FINAL = 'final';

    /** The kinds, with how each is said, in English. */
    public const array KINDS = [
        self::KIND_DEPOSIT => 'Deposit invoice',
        self::KIND_FINAL => 'Final invoice',
    ];

    /** The longest invoice number kept. */
    public const int NUMBER_LENGTH = 40;

    /** The longest reason kept. */
    public const int REASON_LENGTH = 1000;

    protected static function booted(): void
    {
        static::updating(function (self $invoice): void {
            $allowed = ['voided_at', 'voided_by', 'voided_by_name', 'voided_reason', 'quickbooks_emailed_at', 'quickbooks_delivery_attempt_id', 'requested_email', 'updated_at'];

            if (array_diff(array_keys($invoice->getDirty()), $allowed) !== [] || $invoice->getOriginal('voided_at') !== null) {
                throw new LogicException('An invoice is kept as it was. Void it and record it again.');
            }
        });

        static::deleting(function (): never {
            throw new LogicException('An invoice is kept. Void it instead.');
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'sent_on' => 'date',
            'voided_at' => 'datetime',
            'quickbooks_emailed_at' => 'datetime',
            'quickbooks_delivery_attempt_id' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * @return HasMany<ProjectPayment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(ProjectPayment::class)->orderBy('id');
    }

    public function isVoided(): bool
    {
        return $this->voided_at !== null;
    }

    public function label(): string
    {
        return self::KINDS[$this->kind] ?? $this->kind;
    }

    /** @return BelongsTo<User, $this> */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function canRequestEmail(): bool
    {
        return $this->kind === self::KIND_FINAL && ! $this->isVoided() && $this->quickbooks_invoice_id !== null
            && $this->quickbooks_emailed_at === null && $this->requested_email === null && ! $this->deliveryNeedsReview();
    }

    public function awaitsEmail(): bool
    {
        return $this->requested_email !== null && $this->quickbooks_emailed_at === null && ! $this->isVoided() && ! $this->deliveryNeedsReview();
    }

    public function deliveryNeedsReview(): bool
    {
        return $this->quickbooks_delivery_attempt_id !== null && $this->quickbooks_emailed_at === null && $this->quickbooks_invoice_id !== null;
    }

    public function canReviewDelivery(User $user, Project $job): bool
    {
        if ($this->project_id !== $job->id || ! $this->deliveryNeedsReview() || $this->isVoided() || $job->isCancelled() || ! $user->can('view', $job)) {
            return false;
        }

        return ($user->hasPermissionAt(Permission::FinanceAccess, $job->location) && $user->can('recordPayments', $job))
            || ($this->kind === self::KIND_DEPOSIT && $job->salesperson_id === $user->id && $user->holdsRoleAt(Role::SalesConsultant, $job->location));
    }

    private function namedSender(Project $job): ?User
    {
        $person = $this->recorder;

        return $person?->hasPermissionAt(Permission::FinanceAccess, $job->location) && $person->can('recordPayments', $job) ? $person : null;
    }

    public function senderLabel(Project $job): string
    {
        if ($this->kind === self::KIND_DEPOSIT && $this->deliveryNeedsReview() && $job->salesperson_id !== null) {
            $salesperson = User::query()->with('accessGrants')->find($job->salesperson_id);
            if ($salesperson?->holdsRoleAt(Role::SalesConsultant, $job->location) && $this->canReviewDelivery($salesperson, $job)) {
                return $salesperson->name;
            }
        }

        return $this->namedSender($job)->name ?? __('Finance at :location', ['location' => $job->location->name]);
    }

    public function isSender(User $user, Project $job): bool
    {
        if ($this->deliveryNeedsReview()) {
            return false;
        }

        $sender = $this->namedSender($job);

        return $user->hasPermissionAt(Permission::FinanceAccess, $job->location)
            && $user->can('recordPayments', $job) && ($sender === null || $sender->is($user));
    }

    public function amount(): string
    {
        return Money::format($this->amount_cents);
    }

    public function quickBooksDeliverySummary(): ?string
    {
        $delivery = $this->quickBooksDeliveryStatus();
        if ($delivery === null) {
            return null;
        }

        return __(':invoice #:number · :delivery · Issued :day', [
            'invoice' => __($this->label()),
            'number' => $this->number,
            'delivery' => $delivery,
            'day' => $this->sent_on->format('M j, Y'),
        ]);
    }

    public function quickBooksDeliveryStatus(): ?string
    {
        if ($this->quickbooks_invoice_id === null) {
            return null;
        }

        if ($this->deliveryNeedsReview()) {
            return __('Email delivery uncertain · check QuickBooks');
        }

        if ($this->awaitsEmail()) {
            return __('Email requested · awaiting delivery');
        }

        return $this->quickbooks_emailed_at === null ? __('Created, not emailed') : __('Emailed by QuickBooks');
    }
}
