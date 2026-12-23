<?php

namespace App\Actions\QuickBooks;

use App\Actions\Audit\RecordAuditEvent;
use App\Enums\AuditAction;
use App\Models\Lead;
use App\Models\Location;
use App\Models\LocationProfitAndLoss;
use App\Models\Purchase;
use App\Models\QuickBooksConnection;
use App\Models\User;
use App\Support\QuickBooks\QuickBooksClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ShareQuickBooks
{
    public function __construct(private QuickBooksClient $client, private RecordAuditEvent $audit) {}

    /** @return array<int|string,string> */
    public function departments(Location $owner, User $actor): array
    {
        Gate::forUser($actor)->authorize('update', $owner);
        $connection = QuickBooksConnection::query()->where('location_id', $owner->id)->whereNull('failed_at')->firstOrFail();
        $items = $this->client->query($connection, 'Department', 'select * from Department where Active = true maxresults 1000');
        $result = [];
        foreach ($items as $item) {
            if (($item['Active'] ?? false) === true && filled($item['Name'] ?? null) && preg_match('/^\d{1,32}$/D', (string) ($item['Id'] ?? ''))) {
                $result[$item['Id']] = $item['FullyQualifiedName'] ?? $item['Name'];
            }
        }

        return $result;
    }

    public function handle(Location $owner, Location $second, string $firstId, string $secondId, User $actor, string $expectedRealm): void
    {
        Gate::forUser($actor)->authorize('update', $second);
        $choices = $this->departments($owner, $actor);
        if ($owner->is($second) || $firstId === $secondId || ! isset($choices[$firstId],$choices[$secondId])) {
            throw ValidationException::withMessages(['mapping' => __('Select two different active QuickBooks locations.')]);
        }
        DB::transaction(function () use ($owner, $second, $firstId, $secondId, $actor, $choices, $expectedRealm): void {
            $locations = Location::query()->whereKey([$owner->id, $second->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach ($locations as $location) {
                Gate::forUser($actor)->authorize('update', $location);
            }
            $company = QuickBooksConnection::query()->where('location_id', $owner->id)->whereNull('failed_at')->lockForUpdate()->firstOrFail();
            $hash = hash('sha256', $company->realm_id);
            if ($locations->count() !== 2 || ! hash_equals($hash, $expectedRealm) || QuickBooksConnection::query()->where('location_id', $second->id)->exists()
            || DB::table('quickbooks_locations')->whereIn('location_id', $locations->keys())->exists()
            || Lead::query()->where('location_id', $second->id)->whereNotNull('quickbooks_customer_id')->exists()
            || Purchase::query()->where('location_id', $second->id)->whereNotNull('realm_hash')->exists()
            || DB::table('project_invoices')->join('projects', 'projects.id', '=', 'project_invoices.project_id')->where('projects.location_id', $second->id)->whereNotNull('quickbooks_invoice_id')->exists()) {
                throw ValidationException::withMessages(['mapping' => __('Check both connections and existing accounting links before sharing books. Historical transactions require migration review.')]);
            }
            $expenses = Purchase::query()->whereIn('location_id', $locations->keys())->whereNotNull('identity')->orderBy('id')->lockForUpdate()->get();
            $references = [];
            foreach ($expenses as $expense) {
                $key = Purchase::identity($owner->id, $expense->vendor, (string) $expense->reference);
                if (isset($references[$key])) {
                    throw ValidationException::withMessages(['mapping' => __('Resolve duplicate vendor references across these locations before sharing books.')]);
                }
                $references[$key] = true;
                $expense->forceFill(['identity' => $key])->save();
            }
            foreach ([$owner->id => $firstId, $second->id => $secondId] as $id => $department) {
                DB::table('quickbooks_locations')->insert(['location_id' => $id, 'owner_id' => $owner->id, 'realm_hash' => $hash, 'department_id' => $department, 'department_name' => $choices[$department]]);
                $this->audit->handle(AuditAction::BooksMapped, $locations->findOrFail($id), actor: $actor, after: ['company_location' => $owner->id, 'department' => $choices[$department]], location: $locations->findOrFail($id));
            }
            LocationProfitAndLoss::query()->whereIn('location_id', $locations->keys())->update(['stale_books' => true]);
        });
    }
}
