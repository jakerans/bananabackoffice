<?php

namespace App\Actions\Locations;

use App\Actions\Audit\RecordAuditEvent;
use App\Enums\AuditAction;
use App\Enums\Permission;
use App\Enums\Role;
use App\Models\Location;
use App\Models\Territory;
use App\Models\User;
use App\Support\ServiceAreas\PostalCode;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class SaveTerritory
{
    public function __construct(private RecordAuditEvent $audit) {}

    /** @return Collection<int, User> */
    public function eligible(Location $location, Role $role): Collection
    {
        return User::query()->where('is_active', true)->whereRelation('accessGrants', 'role', $role)
            ->with('accessGrants')->orderBy('name')->get()
            ->filter(fn (User $user): bool => $user->holdsRoleAt($role, $location))->values();
    }

    /**
     * @param  list<int>  $salespeople
     * @param  list<int>  $managers
     */
    public function handle(Location $location, ?int $id, int $revision, string $name, string $postalCodes, bool $largeOnly, bool $active, array $salespeople, array $managers, User $actor): Territory
    {
        return DB::transaction(function () use ($location, $id, $revision, $name, $postalCodes, $largeOnly, $active, $salespeople, $managers, $actor): Territory {
            $location = Location::query()->lockForUpdate()->findOrFail($location->id);
            Gate::forUser($actor)->authorize(Permission::ManageTerritories, $location);
            $territory = $id === null ? new Territory : $location->territories()->lockForUpdate()->findOrFail($id);
            if ($id !== null && $territory->revision !== $revision) {
                throw ValidationException::withMessages(['name' => __('This territory changed. Reopen it before saving.')]);
            }
            $name = trim($name);
            if ($name === '' || mb_strlen($name) > 100 || $location->territories()->when($id !== null, fn ($query) => $query->where('id', '!=', $id))->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->exists()) {
                throw ValidationException::withMessages(['name' => __('Choose a unique territory name for this location.')]);
            }
            $codes = [];
            foreach (preg_split('/[\s,;]+/', $postalCodes, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $value) {
                $code = PostalCode::normalize($value);
                if ($code === null) {
                    throw ValidationException::withMessages(['postalCodes' => __('Enter five-digit ZIP codes or ZIP+4.')]);
                }
                $codes[] = $code;
            }
            $codes = array_values(array_unique($codes));
            sort($codes, SORT_STRING);
            if ($active && $codes === []) {
                throw ValidationException::withMessages(['postalCodes' => __('An active territory needs at least one ZIP.')]);
            }
            $existing = $location->servicePostalCodes()->whereIn('postal_code', $codes)->lockForUpdate()->get();
            foreach ($existing as $row) {
                if ($row->territory_id !== null && $row->territory_id !== $id) {
                    throw ValidationException::withMessages(['postalCodes' => __('ZIP :zip already belongs to :name. Remove it there first.', ['zip' => $row->postal_code, 'name' => $row->territory?->name])]);
                }
            }
            foreach (['salespeople' => Role::SalesConsultant, 'managers' => Role::ProductionManager] as $field => $role) {
                $ids = $field === 'salespeople' ? $salespeople : $managers;
                if ($ids !== [] && array_diff($ids, $this->eligible($location, $role)->modelKeys()) !== []) {
                    throw ValidationException::withMessages([$field => __('Select active staff with the correct role at this location.')]);
                }
            }
            $before = $id === null ? [] : $this->snapshot($territory);
            $territory->location_id = $location->id;
            $territory->name = $name;
            $territory->large_only = $largeOnly;
            $territory->is_active = $active;
            $territory->revision = $revision + 1;
            $territory->save();
            $territory->postalCodes()->whereNotIn('postal_code', $codes)->delete();
            foreach (array_diff($codes, $existing->pluck('postal_code')->all()) as $code) {
                $row = $location->servicePostalCodes()->make();
                $row->postal_code = $code;
                $row->territory_id = $territory->id;
                $row->save();
            }
            $location->servicePostalCodes()->whereIn('postal_code', $codes)->whereNull('territory_id')->update(['territory_id' => $territory->id]);
            $territory->salespeople()->sync($salespeople);
            $territory->managers()->sync($managers);
            $after = $this->snapshot($territory);
            if ($before !== $after) {
                $this->audit->handle(AuditAction::TerritoryChanged, $location, $actor, $before, $after, $location);
            }

            return $territory;
        });
    }

    /** @return array<string,mixed> */
    private function snapshot(Territory $territory): array
    {
        return [
            'territory_id' => $territory->id, 'name' => $territory->name, 'large_only' => $territory->large_only,
            'is_active' => $territory->is_active, 'zips' => $territory->postalCodes()->pluck('postal_code')->all(),
            'salespeople' => $territory->salespeople()->orderBy('users.id')->pluck('users.id')->all(),
            'managers' => $territory->managers()->orderBy('users.id')->pluck('users.id')->all(),
        ];
    }
}
