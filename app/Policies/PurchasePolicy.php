<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Enums\Role;
use App\Models\Location;
use App\Models\Purchase;
use App\Models\User;

class PurchasePolicy
{
    public function manageLocation(User $user, Location $location): bool
    {
        return $location->is_active && ($user->holdsRoleAt(Role::LocationManager, $location) || $user->holdsRoleAt(Role::Owner, $location));
    }

    public function view(User $user, Purchase $purchase): bool
    {
        return $this->manageLocation($user, $purchase->location) || $this->review($user, $purchase)
        || ($purchase->project && $purchase->project->production_manager_id === $user->id && $user->can('manageCosts', $purchase->project));
    }

    public function approve(User $user, Purchase $purchase): bool
    {
        return $this->manageLocation($user, $purchase->location) && $purchase->requested_by !== $user->id && $purchase->cost?->recorded_by !== $user->id;
    }

    public function review(User $user, Purchase $purchase): bool
    {
        return $user->hasPermissionAt(Permission::FinanceAccess, $purchase->location);
    }
}
