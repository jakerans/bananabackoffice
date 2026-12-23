<?php

namespace App\Models;

use App\Support\QuickBooks\QuickBooksUnavailable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A Location's connection to its own QuickBooks Online company
 * (docs/slice-28-quickbooks-plan.md, step 28a; decision 189): the company,
 * the keys QuickBooks gave when the Owner approved it, stored encrypted and
 * never shown, and when they last could not be renewed. Disconnecting
 * removes it.
 *
 * @property int $id
 * @property int $location_id
 * @property string $realm_id QuickBooks' number for the company.
 * @property string|null $company_name
 * @property string $access_token
 * @property string $refresh_token
 * @property Carbon $access_token_expires_at
 * @property Carbon|null $refresh_token_expires_at
 * @property int|null $connected_by
 * @property string|null $connected_by_name
 * @property Carbon $connected_at
 * @property string|null $deposit_item_id The company's non-taxable item deposits are invoiced on (slice 38, step 38c).
 * @property string|null $deposit_item_name
 * @property string|null $work_item_id The company's item estimates are priced on (slice 38).
 * @property string|null $work_item_name
 * @property Carbon|null $failed_at When QuickBooks last refused to renew it: it needs connecting again.
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Location $location
 */
class QuickBooksConnection extends Model
{
    public static function forOffice(int $locationId): ?self
    {
        $mapping = DB::table('quickbooks_locations')->where('location_id', $locationId)->first();
        $connection = self::query()->with('location')->where('location_id', $mapping->owner_id ?? $locationId)->first();
        if ($connection && $mapping && ! hash_equals($mapping->realm_hash, hash('sha256', $connection->realm_id))) {
            return null;
        }

        return $connection;
    }

    public static function available(int $locationId): bool
    {
        $connection = self::forOffice($locationId);

        return $connection !== null && $connection->failed_at === null;
    }

    /** @return array{DepartmentRef?:array{value:string}} */
    public function tags(int $locationId): array
    {
        $mapping = DB::table('quickbooks_locations')->where('location_id', $locationId)->first();
        if (! $mapping && $this->location_id === $locationId) {
            return [];
        }
        if (! $mapping || (int) $mapping->owner_id !== $this->location_id || ! hash_equals($mapping->realm_hash, hash('sha256', $this->realm_id))) {
            throw new QuickBooksUnavailable(__('Check this location’s QuickBooks mapping.'));
        }

        return ['DepartmentRef' => ['value' => $mapping->department_id]];
    }

    /** @return list<int> */
    public static function connectedOfficeIds(): array
    {
        $owners = self::query()->pluck('location_id');

        return array_values($owners->merge(DB::table('quickbooks_locations')->whereIn('owner_id', $owners)->pluck('location_id'))->map(fn ($id): int => (int) $id)->unique()->all());
    }

    /** It needs connecting again this long before QuickBooks stops renewing it. */
    public const int WARN_DAYS = 14;

    protected $table = 'quickbooks_connections';

    /** @var list<string> */
    protected $hidden = ['access_token', 'refresh_token'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'access_token_expires_at' => 'datetime',
            'refresh_token_expires_at' => 'datetime',
            'connected_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Location, $this>
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /**
     * Whether it must be connected again: QuickBooks refused to renew it, or
     * soon will.
     */
    public function needsReconnecting(): bool
    {
        return $this->failed_at !== null
            || ($this->refresh_token_expires_at !== null && $this->refresh_token_expires_at->lessThanOrEqualTo(now()->addDays(self::WARN_DAYS)));
    }
}
