<?php

namespace App\Models;

use Database\Factories\PainterDayFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $territory_id
 * @property int $subcontractor_id
 * @property string $work_date
 * @property bool $available
 * @property-read Territory $territory
 * @property-read Subcontractor $subcontractor
 */
class PainterDay extends Model
{
    /** @use HasFactory<PainterDayFactory> */
    use HasFactory;

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['available' => 'boolean'];
    }

    /** @return BelongsTo<Territory,$this> */
    public function territory(): BelongsTo
    {
        return $this->belongsTo(Territory::class);
    }

    /** @return BelongsTo<Subcontractor,$this> */
    public function subcontractor(): BelongsTo
    {
        return $this->belongsTo(Subcontractor::class);
    }

    /** @return HasMany<PainterDayBooking,$this> */
    public function bookings(): HasMany
    {
        return $this->hasMany(PainterDayBooking::class);
    }

    public function occupied(): bool
    {
        return $this->bookings()->where(fn ($q) => $q->whereNotNull('confirmed_at')->orWhere('expires_at', '>', now()))->exists();
    }
}
