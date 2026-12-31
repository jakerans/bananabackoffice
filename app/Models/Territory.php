<?php

namespace App\Models;

use App\Enums\Role;
use Database\Factories\TerritoryFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $location_id
 * @property string $name
 * @property bool $is_active
 * @property bool $large_only
 * @property int $revision
 * @property-read Location $location
 * @property-read Collection<int, ServiceAreaPostalCode> $postalCodes
 * @property-read Collection<int, User> $salespeople
 * @property-read Collection<int, User> $managers
 */
class Territory extends Model
{
    /** @use HasFactory<TerritoryFactory> */
    use HasFactory;

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'large_only' => 'boolean', 'revision' => 'integer'];
    }

    /** @return BelongsTo<Location, $this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /** @return HasMany<ServiceAreaPostalCode, $this> */
    public function postalCodes(): HasMany
    {
        return $this->hasMany(ServiceAreaPostalCode::class)->orderBy('postal_code');
    }

    /** @return BelongsToMany<User, $this> */
    public function salespeople(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withPivotValue('role', Role::SalesConsultant->value);
    }

    /** @return BelongsToMany<User, $this> */
    public function managers(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withPivotValue('role', Role::ProductionManager->value);
    }
}
