<?php

namespace App\Models;

use Database\Factories\AccrualFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Finance's estimate and the one offset against it. The original month and cost stay intact.
 *
 * @property int $id
 * @property string $month
 * @property string $kind
 * @property int|null $location_id
 * @property int|null $project_id
 * @property string $reference
 * @property int $amount_cents
 * @property string $evidence
 * @property string|null $reversal_month
 * @property string|null $reversal_evidence
 * @property-read Location|null $location
 * @property-read User $approver
 * @property-read User|null $reverser
 */
class Accrual extends Model
{
    /** @use HasFactory<AccrualFactory> */
    use HasFactory;

    public const array DIRECT = ['payout' => 'Signed subcontractor payout'] + ProjectCost::KINDS;

    public const array OVERHEAD = ['payroll' => 'Earned payroll and employer costs', 'overhead' => 'Other incurred overhead'];

    protected $hidden = ['evidence', 'reversal_evidence', 'source_key'];

    protected function casts(): array
    {
        return ['evidence' => 'encrypted', 'reversal_evidence' => 'encrypted', 'reversed_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $entry): void {
            $fields = ['reversal_month', 'reversal_evidence', 'reversed_by', 'reversed_at'];
            if ($entry->getOriginal('reversal_month') !== null || array_diff(array_keys($entry->getDirty()), [...$fields, 'updated_at']) || array_diff($fields, array_keys($entry->getDirty()))) {
                throw new LogicException('Reverse an accrual once. Its original details are permanent.');
            }
        });
        static::deleting(function (): never {
            throw new LogicException('Keep the accrual and its reversal.');
        });
    }

    /** @return BelongsTo<Location,$this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /** @return BelongsTo<User,$this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** @return BelongsTo<User,$this> */
    public function reverser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reversed_by');
    }
}
