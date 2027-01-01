<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\PainterDayBookingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $lead_id
 * @property int $setter_id
 * @property int $painter_day_id
 * @property int $deposit_cents
 * @property int $price_cents
 * @property string $terms_hash
 * @property string|null $realm_hash
 * @property string|null $invoice_ref
 * @property string|null $customer_ref
 * @property string|null $invoice_number
 * @property string|null $method
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $authorized_at
 * @property CarbonImmutable|null $confirmed_at
 * @property CarbonImmutable|null $review_at
 * @property CarbonImmutable|null $sms_attempted_at
 * @property CarbonImmutable|null $sms_accepted_at
 * @property-read Lead $lead
 * @property-read PainterDay $day
 */
class PainterDayBooking extends Model
{
    /** @use HasFactory<PainterDayBookingFactory> */
    use HasFactory;

    /** @return array<string,string> */
    protected function casts(): array
    {
        return array_fill_keys(['expires_at', 'authorized_at', 'sms_attempted_at', 'sms_accepted_at', 'confirmed_at', 'review_at'], 'immutable_datetime');
    }

    /** @return BelongsTo<PainterDay,$this> */
    public function day(): BelongsTo
    {
        return $this->belongsTo(PainterDay::class, 'painter_day_id');
    }

    /** @return BelongsTo<Lead,$this> */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public static function current(int $leadId): ?self
    {
        return self::query()->where('lead_id', $leadId)
            ->where(fn ($q) => $q->whereNotNull('authorized_at')->orWhere('expires_at', '>', now()))
            ->latest('id')->first();
    }
}
