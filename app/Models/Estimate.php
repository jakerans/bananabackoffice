<?php

namespace App\Models;

use App\Enums\AgreementEmailOutcome;
use App\Enums\EstimateType;
use App\Enums\ProposalResult;
use App\Support\Attachments\Attachable;
use App\Support\Money;
use App\Support\Pricing\EstimateText;
use App\Support\Sales\VisitContext;
use Database\Factories\EstimateFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * An estimate built on a Lead in the Sales Workspace
 * (docs/slice-31-estimating-plan.md, step 31c; decision 204). It has one or
 * more options, each a set of areas and line items of its own; the
 * discounts, the tax and the hourly rate are the estimate's and apply to
 * every option. It keeps the prices it was built with: a change in the price
 * book reaches it only when someone reprices it.
 *
 * Once presented it has a proposal, the record of what became of it (step
 * 31e; decision 207). While that is pending it can still be changed; once
 * sold or lost it cannot.
 *
 * @property int $id
 * @property int $lead_id
 * @property int|null $recipient_contact_id
 * @property string|null $recipient_name
 * @property string|null $recipient_email
 * @property int|null $appointment_id The visit this estimate was started for.
 * @property int $location_id
 * @property int|null $price_book_id The price book it was priced from.
 * @property EstimateType $estimate_type
 * @property int $hourly_rate_cents
 * @property string|null $tax_name
 * @property string|null $tax_percent Null for no tax.
 * @property Carbon $priced_at When its prices were last taken from the price book.
 * @property int|null $deposit_percent The deposit the salesperson chose, as a percent of the price before tax; null for the Location's policy (slice 38, step 38c).
 * @property int|null $deposit_flat_cents A flat deposit instead; 0 for none.
 * @property array<string, string>|null $homeowner_presentation Text and public references explicitly chosen for this estimate.
 * @property string|null $crew_note
 * @property string|null $product_description
 * @property string|null $internal_notes
 * @property Carbon|null $quickbooks_tax_at When its tax rate was last taken from QuickBooks (slice 38).
 * @property Carbon|null $archived_at
 * @property int $draft_revision Archived estimates at revision zero are retired pre-launch records.
 * @property bool $draft_deleted
 * @property int|null $created_by
 * @property string $created_by_name
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Lead $lead
 * @property-read Location $location
 * @property-read PriceBook|null $priceBook
 * @property-read Proposal|null $proposal
 * @property-read EstimateEmail|null $latestDelivery
 */
class Estimate extends Model implements Attachable
{
    /** @use HasFactory<EstimateFactory> */
    use HasFactory;

    public function recipientName(): ?string
    {
        return $this->recipient_name ?? $this->lead->displayName();
    }

    /** A chosen contact without email must never fall back to the original lead's address. */
    public function recipientEmail(): ?string
    {
        return $this->recipient_name === null ? $this->lead->inquiry_email : $this->recipient_email;
    }

    public function attachmentAuditSubject(): Lead
    {
        return $this->lead;
    }

    public function attachmentAuditLocation(): Location
    {
        return $this->location;
    }

    public function attachmentDescription(string $kind): string
    {
        return __('Estimate #:number', ['number' => $this->id]);
    }

    /** What the tax is called when QuickBooks worked out its rate from the job's address (slice 38, step 38b). */
    public const string QUICKBOOKS_TAX_NAME = 'Sales tax';

    /** Customer-visible scope shared by every option and kept when an agreement is signed. */
    public const array PRESENTATION_SCOPE = [
        'recap' => 'Your project',
        'preparation' => 'Preparation and protection',
        'exclusions' => 'Outside the scope of this estimate',
    ];

    public const array PRESENTATION_REFERENCES = [
        'project' => 'Local project example',
        'review' => 'Published customer review',
        'warranty' => 'Published warranty information',
    ];

    /** @return array<string, string> */
    public function presentationScope(): array
    {
        return array_map(EstimateText::plain(...), array_intersect_key($this->homeowner_presentation ?? [], self::PRESENTATION_SCOPE));
    }

    public function belongsToVisit(Appointment $appointment): bool
    {
        if ($this->archived_at !== null || $this->lead_id !== $appointment->lead_id || $this->location_id !== $appointment->location_id || $this->isSettled()) {
            return false;
        }

        if ($this->appointment_id !== null) {
            return $this->appointment_id === $appointment->id;
        }

        return $this->proposal === null && VisitContext::estimateVisit($this->lead, $this) === $appointment->id;
    }

    /**
     * The estimate types an estimate can be started for. Commercial
     * estimates wait (docs/slice-31-estimating-plan.md).
     *
     * @return list<EstimateType>
     */
    public static function offeredTypes(): array
    {
        return [EstimateType::ResidentialInterior, EstimateType::ResidentialExterior];
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'estimate_type' => EstimateType::class,
            'hourly_rate_cents' => 'integer',
            'tax_percent' => 'decimal:4',
            'priced_at' => 'datetime',
            'deposit_percent' => 'integer',
            'deposit_flat_cents' => 'integer',
            'homeowner_presentation' => 'array',
            'quickbooks_tax_at' => 'datetime',
            'archived_at' => 'datetime',
            'draft_revision' => 'integer',
            'draft_deleted' => 'boolean',
        ];
    }

    /** A deposit under this share of the price, or none, pays no commission advance (decision 235). */
    public const int ADVANCE_DEPOSIT_PERCENT = 25;

    /**
     * The deposit asked for on a price before tax, in cents: the flat amount
     * or percent chosen for this estimate, or else the Location's policy.
     */
    public function depositCentsOn(int $priceCents): int
    {
        if ($this->deposit_flat_cents !== null) {
            return min($this->deposit_flat_cents, max(0, $priceCents));
        }

        return intdiv(max(0, $priceCents) * ($this->deposit_percent ?? (int) $this->location->deposit_percent), 100);
    }

    /**
     * Whether the deposit was chosen for this estimate, not left to the Location's policy.
     */
    public function depositIsChosen(): bool
    {
        return $this->deposit_percent !== null || $this->deposit_flat_cents !== null;
    }

    /**
     * How the deposit is set, in words: "50% (the Location's)", "30%", "$2,000", "None".
     */
    public function depositWords(): string
    {
        return match (true) {
            $this->deposit_flat_cents === 0 => __('None'),
            $this->deposit_flat_cents !== null => Money::format($this->deposit_flat_cents),
            $this->deposit_percent !== null => $this->deposit_percent.'%',
            default => __(':percent% (the Location\'s)', ['percent' => (int) $this->location->deposit_percent]),
        };
    }

    /**
     * Whether its tax rate came from QuickBooks, not the price book's list.
     */
    public function taxIsFromQuickBooks(): bool
    {
        return $this->quickbooks_tax_at !== null;
    }

    /**
     * @return BelongsTo<Lead, $this>
     */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    /**
     * @return BelongsTo<Location, $this>
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /**
     * @return BelongsTo<PriceBook, $this>
     */
    public function priceBook(): BelongsTo
    {
        return $this->belongsTo(PriceBook::class);
    }

    /**
     * @return HasMany<EstimateOption, $this>
     */
    public function options(): HasMany
    {
        return $this->hasMany(EstimateOption::class)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * @return HasMany<EstimateDiscount, $this>
     */
    public function discounts(): HasMany
    {
        return $this->hasMany(EstimateDiscount::class)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * The record of it having been presented, and of what became of it: the
     * one a manager has not marked "added in error". None until presented.
     *
     * @return HasOne<Proposal, $this>
     */
    public function proposal(): HasOne
    {
        return $this->hasOne(Proposal::class)->whereNull('proposals.added_in_error_at')->latestOfMany();
    }

    /** @return HasOne<EstimateEmail, $this> */
    public function latestDelivery(): HasOne
    {
        return $this->hasOne(EstimateEmail::class)->ofMany(
            ['id' => 'max'],
            fn (Builder $query) => $query->where('outcome', AgreementEmailOutcome::Sent),
        );
    }

    /**
     * Whether it can no longer be changed: sold, or lost (decision 207).
     */
    public function isSettled(): bool
    {
        return $this->proposal !== null && $this->proposal->result !== ProposalResult::Pending;
    }
}
