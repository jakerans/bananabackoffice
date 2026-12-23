<?php

use App\Enums\Permission;
use App\Enums\Role;
use App\Livewire\ProfitReportPage;
use App\Models\Location;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;

return new #[Title('Location profitability')] class extends ProfitReportPage {
    protected function centerPermission(): Permission
    {
        return Permission::ViewReports;
    }

    /** @return Collection<int, Location> */
    #[Computed]
    public function locations(): Collection
    {
        $offices = parent::locations()->filter(fn (Location $location): bool =>
            $this->user->holdsRoleAt(Role::LocationManager, $location) || $this->user->hasPermissionAt(Permission::FinanceAccess,$location)
        )->values();
        abort_if($offices->isEmpty(), 403);

        return $offices;
    }
}; ?>

<section class="mx-auto flex w-full max-w-6xl flex-col gap-6">
    <flux:heading size="xl" level="1">{{ __('Location profitability') }}</flux:heading>
    @include('partials.reports.filters')
    @include('partials.reports.profit')
</section>
