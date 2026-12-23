<?php

namespace App\Models;

use App\Support\Attachments\Attachable;
use App\Support\Money;
use Database\Factories\PurchaseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property bool $corporate
 * @property int $location_id
 * @property int|null $project_id
 * @property int|null $project_cost_id
 * @property int|null $requested_by
 * @property int|null $approved_by
 * @property int|null $reviewed_by
 * @property string $state
 * @property string $kind
 * @property string $vendor
 * @property string|null $reason
 * @property string|null $method
 * @property string|null $reference
 * @property string|null $funding_label
 * @property int $amount_cents
 * @property int $over_cents
 * @property int|null $cap_cents
 * @property int|null $balance_cents
 * @property string|null $quickbooks_id
 * @property string|null $realm_hash
 * @property array<string,mixed>|null $posting
 * @property Carbon|null $spent_on
 * @property Carbon|null $due_on
 * @property-read Location $location
 * @property-read Project|null $project
 * @property-read ProjectCost|null $cost
 */
class Purchase extends Model implements Attachable
{
    /** @use HasFactory<PurchaseFactory> */
    use HasFactory;

    public const array LABELS = ['requested' => 'GM approval needed', 'reserved' => 'Authorized', 'declined' => 'Declined', 'cancelled' => 'Cancelled', 'overrun' => 'Unapproved spending', 'disputed' => 'Disputed cost', 'review' => 'Finance review', 'ready' => 'Ready to post', 'posting' => 'Verify posting', 'posted' => 'Posted', 'void' => 'Voided'];

    public const array OVERHEAD = ['office' => 'Office supplies', 'rent' => 'Rent', 'utilities' => 'Utilities', 'marketing' => 'Marketing', 'vehicles' => 'Vehicles', 'other' => 'Other overhead'];

    public const array METHODS = ['card' => 'Credit card', 'bank' => 'Debit card, bank or cash', 'bill' => 'Supplier bill'];

    protected function casts(): array
    {
        return ['corporate' => 'boolean', 'spent_on' => 'date', 'due_on' => 'date', 'posting' => 'array'];
    }

    /** @return BelongsTo<Location,$this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /** @return BelongsTo<Project,$this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return BelongsTo<ProjectCost,$this> */
    public function cost(): BelongsTo
    {
        return $this->belongsTo(ProjectCost::class, 'project_cost_id');
    }

    /** @return MorphMany<Attachment,$this> */
    public function receipts(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable')->whereNull('removed_at');
    }

    public static function identity(int $bookOwner, string $vendor, string $reference): string
    {
        return hash('sha256', json_encode([$bookOwner, mb_strtolower(trim($vendor)), mb_strtolower(trim($reference))], JSON_THROW_ON_ERROR));
    }

    public function number(): string
    {
        return 'PO-'.$this->location_id.'-'.$this->id;
    }

    public function attachmentAuditSubject(): Model
    {
        return $this;
    }

    public function attachmentAuditLocation(): ?Location
    {
        return $this->location;
    }

    public function attachmentDescription(string $kind): string
    {
        return $this->vendor.' · '.Money::format($this->amount_cents);
    }
}
