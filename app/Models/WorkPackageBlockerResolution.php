<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * @property int $id
 * @property int $daily_update_id
 * @property Carbon $resolved_at
 * @property int|null $resolved_by
 * @property string $resolved_by_name
 */
class WorkPackageBlockerResolution extends Model
{
    public $timestamps = false;

    protected static function booted(): void
    {
        $guard = function (): never {
            throw new LogicException('A blocker resolution is kept as recorded.');
        };

        static::updating($guard);
        static::deleting($guard);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['resolved_at' => 'datetime'];
    }
}
