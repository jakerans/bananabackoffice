<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * @property int $id
 * @property int $work_package_id
 * @property Carbon $work_day
 * @property string $work_done
 * @property string|null $blocker
 * @property int|null $photo_id
 * @property int|null $recorded_by
 * @property string $recorded_by_name
 * @property Carbon $created_at
 * @property-read Attachment|null $photo
 * @property-read WorkPackage $workPackage
 * @property-read WorkPackageBlockerResolution|null $resolution
 */
class WorkPackageDailyUpdate extends Model
{
    public const int NOTE_LENGTH = 2000;

    /** @param Builder<self> $query */
    #[Scope]
    protected function openBlockers(Builder $query): void
    {
        $query->whereNotNull('blocker')->whereRaw("trim(blocker) <> ''")->whereDoesntHave('resolution');
    }

    /** @return BelongsTo<WorkPackage, $this> */
    public function workPackage(): BelongsTo
    {
        return $this->belongsTo(WorkPackage::class);
    }

    /** @return HasOne<WorkPackageBlockerResolution, $this> */
    public function resolution(): HasOne
    {
        return $this->hasOne(WorkPackageBlockerResolution::class, 'daily_update_id');
    }

    protected static function booted(): void
    {
        $guard = function (): never {
            throw new LogicException('Daily updates are kept as recorded. Log another update to add a correction.');
        };

        static::updating($guard);
        static::deleting($guard);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['work_day' => 'date'];
    }

    /** @return BelongsTo<Attachment, $this> */
    public function photo(): BelongsTo
    {
        return $this->belongsTo(Attachment::class)->whereNull('removed_at');
    }
}
