<?php

namespace App\Models;

use App\Support\Compensation\PayPeriods;
use Database\Factories\MonthlyCloseFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * @property int $id
 * @property string $month
 * @property int $revision
 * @property array<int,array<string,mixed>>|null $reviews
 * @property array<string,mixed>|null $snapshot
 * @property Carbon|null $locked_at
 * @property int|null $locked_by
 */
#[Fillable(['month'])]
class MonthlyClose extends Model
{
    /** @use HasFactory<MonthlyCloseFactory> */
    use HasFactory;

    protected $hidden = ['reviews', 'snapshot'];

    protected function casts(): array
    {
        return ['reviews' => 'encrypted:array', 'snapshot' => 'encrypted:array', 'locked_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $close): void {
            if ($close->getOriginal('locked_at') || $close->isDirty('month')) {
                throw new LogicException('The finalized period is permanent.');
            }
        });
        static::deleting(function (): never {
            throw new LogicException('Keep the monthly close history.');
        });
    }

    /** Coordinate close and source writes inside their transactions. */
    public static function locked(string $month): ?self
    {
        $row = self::query()->where('month', $month)->lockForUpdate()->first();

        return $row?->locked_at ? $row : null;
    }

    public static function ensureOpen(string $month, string $field): void
    {
        if (self::locked($month)) {
            throw ValidationException::withMessages([$field => __('This month is final. Record corrections in the current period.')]);
        }
    }

    /** Preserve source dates. Recognize late overhead and office payroll in the current company month. */
    public static function carry(string $original, ?int $office, int $amount, ?int $purchase = null, ?int $allocation = null): void
    {
        $close = self::locked($original);
        if (! $close || ! $amount) {
            return;
        }
        DB::table('monthly_close_adjustments')->insert([
            'monthly_close_id' => $close->id, 'month' => PayPeriods::now(), 'location_id' => $office,
            'purchase_id' => $purchase, 'payroll_allocation_id' => $allocation, 'amount_cents' => $amount, 'created_at' => now(),
        ]);
    }
}
