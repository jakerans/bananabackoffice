<?php

namespace App\Models;

use App\Enums\Role;
use App\Support\Attachments\Attachable;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Money received from the customer against one invoice
 * (docs/slice-17-customer-payments-plan.md, step 17a; decision 162; decision
 * 133).
 *
 * Finance verifies manual electronic receipts. Cash and check need a
 * photo of the receipt and count only once Finance approves them. A wrong
 * payment is reversed by Finance with a reason. Changed only to approve or
 * reverse it; never deleted.
 *
 * @property int $id
 * @property int $project_id
 * @property int $project_invoice_id
 * @property int $amount_cents
 * @property string $method One of the METHODS keys, or QUICKBOOKS.
 * @property Carbon $received_on
 * @property string|null $reference The processor's or QuickBooks' reference.
 * @property bool $needs_approval
 * @property string|null $provider
 * @property string|null $transaction_key
 * @property string|null $outcome
 * @property Carbon|null $settled_at
 * @property Carbon|null $posting_missing_at
 * @property Carbon|null $reconciled_at
 * @property Carbon|null $approved_at
 * @property int|null $approved_by
 * @property string|null $approved_by_name
 * @property Carbon|null $reversed_at
 * @property int|null $reversed_by
 * @property string|null $reversed_by_name
 * @property string|null $reversed_reason
 * @property string|null $quickbooks_payment_id The payment in QuickBooks: read from it, or sent to it (slice 38, step 38d).
 * @property bool $from_quickbooks Paid in QuickBooks and read back, not recorded here.
 * @property int|null $recorded_by
 * @property string|null $recorded_by_name
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Project $project
 * @property-read ProjectInvoice $invoice
 * @property-read Collection<int, Attachment> $receipts
 */
class ProjectPayment extends Model implements Attachable
{
    public const string SQUARE = 'square';

    public const string PENDING = 'pending';

    public const string FAILED = 'failed';

    public const string RETURNED = 'returned';

    public const string CONFLICT = 'conflict';

    public const string REVIEW = 'review';

    /** How a customer pays, with how each is said, in English (product-architecture.md, 9.2). */
    public const array METHODS = [
        'card' => 'Card',
        'ach' => 'Bank transfer (ACH)',
        'check' => 'Check',
        'cash' => 'Cash',
        'financing' => 'Financing',
    ];

    /** Paid in QuickBooks by a method Backoffice has no name for; never chosen by a person. */
    public const string QUICKBOOKS = 'quickbooks';

    /** The methods that need a receipt and Finance's approval (decision 133). */
    public const array NEEDS_APPROVAL = ['check', 'cash'];

    /** What a receipt photo is called. */
    public const string RECEIPT = 'receipt';

    /** The longest reference kept. */
    public const int REFERENCE_LENGTH = 100;

    /** The longest reason kept. */
    public const int REASON_LENGTH = 1000;

    protected static function booted(): void
    {
        static::updating(function (self $payment): void {
            $allowed = ['outcome', 'settled_at', 'posting_missing_at', 'reconciled_at', 'approved_at', 'approved_by', 'approved_by_name', 'reversed_at', 'reversed_by', 'reversed_by_name', 'reversed_reason', 'quickbooks_payment_id', 'updated_at'];
            if ($payment->from_quickbooks && $payment->quickbooks_payment_id !== null && $payment->getOriginal('quickbooks_payment_id') === null) {
                $allowed[] = 'from_quickbooks';
            }
            $changed = array_keys($payment->getDirty());

            // A reversal stays immutable apart from the accounting follow-up.
            if (array_diff($changed, $allowed) !== [] || ($payment->getOriginal('reversed_at') !== null && array_diff($changed, ['quickbooks_payment_id', 'reconciled_at', 'updated_at']) !== [])) {
                throw new LogicException('A payment is kept as it was. Reverse it instead.');
            }
        });

        static::deleting(function (): never {
            throw new LogicException('A payment is kept. Reverse it instead.');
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
            'received_on' => 'date',
            'needs_approval' => 'boolean',
            'from_quickbooks' => 'boolean',
            'approved_at' => 'datetime',
            'settled_at' => 'datetime',
            'posting_missing_at' => 'datetime',
            'reconciled_at' => 'datetime',
            'reversed_at' => 'datetime',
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
     * @return BelongsTo<ProjectInvoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(ProjectInvoice::class, 'project_invoice_id');
    }

    /**
     * Its receipt photos not removed.
     *
     * @return MorphMany<Attachment, $this>
     */
    public function receipts(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable')->where('kind', self::RECEIPT)->whereNull('removed_at')->orderBy('id');
    }

    /**
     * Cash reporting uses the day received, even if approval or sync came later.
     * SQLite may keep the date with midnight attached. Stop at the next day
     * so both date-only and timestamp values include the entire last day.
     *
     * @param  Builder<self>  $query
     * @param  list<int>  $locationIds
     */
    #[Scope]
    protected function collectedAt(Builder $query, array $locationIds, CarbonImmutable $first, CarbonImmutable $last): void
    {
        $query->counted()->whereHas('project', fn (Builder $project) => $project->whereIn('location_id', $locationIds))
            ->where('received_on', '>=', $first->toDateString())
            ->where('received_on', '<', $last->addDay()->toDateString());
    }

    /** @param  Builder<self>  $query */
    #[Scope]
    protected function counted(Builder $query): void
    {
        $query->whereNull('reversed_at')
            ->where(fn (Builder $payment) => $payment->where('needs_approval', false)->orWhereNotNull('approved_at'));
    }

    /**
     * Whether it counts toward what was paid: not reversed, and approved if
     * it needed to be.
     */
    public function counts(): bool
    {
        return ! $this->isReversed() && (! $this->needs_approval || $this->approved_at !== null);
    }

    public function isAwaitingApproval(): bool
    {
        return ! $this->isReversed() && $this->needs_approval && $this->approved_at === null;
    }

    /** @param  Builder<self>  $query */
    #[Scope]
    protected function readyForApproval(Builder $query): void
    {
        $query->where('needs_approval', true)->whereNull('approved_at')->whereNull('reversed_at')
            ->whereNull('posting_missing_at')
            ->where(fn (Builder $payment) => $payment->whereNull('outcome')->orWhereNotIn('outcome', [self::PENDING, self::CONFLICT]));
    }

    public function hasMismatch(): bool
    {
        return $this->outcome === self::CONFLICT || $this->posting_missing_at !== null;
    }

    public function requiresOtherApprover(User $viewer): bool
    {
        return $this->recorded_by === $viewer->id && ! $viewer->holdsRole(Role::Owner);
    }

    public function isReadyForApproval(): bool
    {
        return $this->isAwaitingApproval() && ! $this->hasMismatch() && $this->outcome !== self::PENDING;
    }

    public function isReversed(): bool
    {
        return $this->reversed_at !== null;
    }

    public function statusLabel(): string
    {
        return match (true) {
            $this->outcome === self::RETURNED => __('ACH returned'),
            $this->outcome === self::FAILED => __('Failed'),
            $this->isReversed() => __('Reversed'),
            $this->outcome === self::CONFLICT => __('Payment mismatch · verify and reverse the incorrect entry'),
            $this->outcome === self::PENDING => __('Waiting for Square'),
            $this->isAwaitingApproval() => __('Finance review'),
            $this->method === 'ach' && $this->settled_at !== null => __('ACH settled'),
            $this->method === 'ach' && $this->provider !== null => __('ACH accepted · settlement pending'),
            default => __('Confirmed'),
        };
    }

    public function methodLabel(): string
    {
        if ($this->provider === self::SQUARE) {
            return 'Square card';
        }

        return self::METHODS[$this->method] ?? ($this->method === self::QUICKBOOKS ? 'Paid in QuickBooks' : $this->method);
    }

    public function amount(): string
    {
        return Money::format($this->amount_cents);
    }

    public function attachmentAuditSubject(): Model
    {
        return $this->project;
    }

    public function attachmentAuditLocation(): ?Location
    {
        return $this->project->location;
    }

    public function attachmentDescription(string $kind): string
    {
        return 'Receipt for the '.$this->methodLabel().' payment of '.$this->amount();
    }
}
