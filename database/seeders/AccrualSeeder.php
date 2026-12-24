<?php

namespace Database\Seeders;

use App\Enums\Permission;
use App\Models\Accrual;
use App\Models\User;
use App\Support\Compensation\PayPeriods;
use App\Support\Reports\ManageAccruals;
use Illuminate\Database\Seeder;

class AccrualSeeder extends Seeder
{
    public function run(ManageAccruals $accruals): void
    {
        if (! app()->environment('local', 'testing')) {
            return;
        }
        $finance = User::query()->get()->first(fn (User $user): bool => $user->hasPermissionAcrossAllLocations(Permission::FinanceAccess));
        if (! $finance) {
            return;
        }
        $month = PayPeriods::previous(PayPeriods::now());
        if (! Accrual::query()->where('reference', 'demo-'.$month)->exists()) {
            $accruals->approve($finance, ['month' => $month, 'scope' => 'corporate', 'kind' => 'overhead', 'target' => '', 'amount' => '125', 'reference' => 'demo-'.$month, 'evidence' => 'Demo service received before month end, invoice pending.']);
        }
    }
}
