<?php

namespace App\Actions\QuickBooks;

use App\Actions\Projects\ManagePurchases;
use App\Models\PayrollImport;
use App\Models\Purchase;
use App\Models\QuickBooksConnection;
use App\Models\User;
use App\Support\QuickBooks\QuickBooksClient;
use App\Support\QuickBooks\QuickBooksUnavailable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class SyncPurchase
{
    public function __construct(private QuickBooksClient $client, private ManagePurchases $purchases) {}

    /** @return array{vendors:array<int|string,string>,expenses:array<int|string,string>,accounts:array<int|string,string>,realm:string} */
    public function choices(Purchase $p, User $actor): array
    {
        Gate::forUser($actor)->authorize('review', $p);
        $company = $this->connection($p);
        $vendors = $expenses = $accounts = [];
        foreach ($this->client->query($company, 'Vendor', 'select * from Vendor where Active = true maxresults 1000') as $vendor) {
            $vendors[$vendor['Id']] = $vendor['DisplayName'];
        }
        foreach ($this->client->query($company, 'Account', 'select * from Account where Active = true maxresults 1000') as $account) {
            $type = $account['AccountType'];
            $name = $account['FullyQualifiedName'] ?? $account['Name'];
            if (in_array($type, ['Expense', 'Other Expense', 'Cost of Goods Sold'], true)) {
                $expenses[$account['Id']] = $name;
            }
            if ($type === ($p->method === 'card' ? 'Credit Card' : 'Bank')) {
                $accounts[$account['Id']] = $name;
            }
        }

        return compact('vendors', 'expenses', 'accounts') + ['realm' => hash('sha256', $company->realm_id)];
    }

    private function connection(Purchase $p): QuickBooksConnection
    {
        $company = QuickBooksConnection::forOffice($p->location_id);
        if (! QuickBooksClient::isSandbox() || ! $company || $company->failed_at || ($p->realm_hash && $p->realm_hash !== hash('sha256', $company->realm_id))) {
            throw new QuickBooksUnavailable(__('Expense posting needs the original connected sandbox company.'));
        }

        if ($p->corporate && ! $company->tags($p->location_id)) {
            throw new QuickBooksUnavailable(__('Connect the shared books before posting corporate overhead.'));
        }

        return $company;
    }

    public function handle(int $id, User $actor, string $vendor = '', string $expense = '', string $account = '', string $realm = ''): void
    {
        $lock = Cache::lock('sync-purchase-'.$id, 120);
        if (! $lock->get()) {
            ManagePurchases::refuse('A check is already running.');
        }
        try {
            $p = Purchase::query()->findOrFail($id);
            Gate::forUser($actor)->authorize('review', $p);
            $company = $this->connection($p);
            $bill = $p->method === 'bill';
            $entity = $bill ? 'Bill' : 'Purchase';
            $path = strtolower($entity);
            if ($p->state === 'ready') {
                $choices = $this->choices($p, $actor);
                if ($realm !== $choices['realm'] || ! isset($choices['vendors'][$vendor],$choices['expenses'][$expense]) || (! $bill && ! isset($choices['accounts'][$account]))) {
                    ManagePurchases::refuse('Verify the vendor and accounts in the connected company.');
                }
                $payload = [
                    ...($p->corporate ? [] : $company->tags($p->location_id)),
                    'TxnDate' => $p->spent_on?->toDateString(),
                    'PrivateNote' => 'Backoffice '.$p->number(),
                    'DocNumber' => mb_substr((string) $p->reference, 0, 21),
                    'Line' => [['Amount' => $p->amount_cents / 100, 'DetailType' => 'AccountBasedExpenseLineDetail', 'AccountBasedExpenseLineDetail' => ['AccountRef' => ['value' => $expense]]]],
                    ...($bill ? ['VendorRef' => ['value' => $vendor], 'DueDate' => $p->due_on?->toDateString()] :
                    ['EntityRef' => ['value' => $vendor, 'type' => 'Vendor'], 'PaymentType' => $p->method === 'card' ? 'CreditCard' : 'Cash', 'AccountRef' => ['value' => $account]])];
                DB::transaction(function () use ($p, $actor, $payload, $realm): void {
                    $p->refreshForUpdate();
                    Gate::forUser($actor)->authorize('review', $p);
                    if ($p->kind === 'labour' && $p->project_id && $p->spent_on && PayrollImport::covers($p->project_id, $p->spent_on->toDateString())) {
                        ManagePurchases::refuse('This labor is covered by payroll. Do not post it as a separate purchase.');
                    }
                    if ($p->state !== 'ready' || $p->requested_by === $actor->id || $p->cost?->recorded_by === $actor->id) {
                        ManagePurchases::refuse('Check the expense and its approval.');
                    }
                    $p->forceFill(['state' => 'posting', 'posting' => $payload, 'realm_hash' => $realm])->save();
                    $this->purchases->record($p, $actor);
                });
            }
            if (! in_array($p->state, ['posting', 'posted'], true) || ! $p->posting || ($p->state === 'posting' && ($p->requested_by === $actor->id || $p->cost?->recorded_by === $actor->id))) {
                ManagePurchases::refuse('Review the expense first.');
            }
            $company = $this->connection($p);
            $body = $p->posting;
            if (($body['DepartmentRef']['value'] ?? null) !== ($p->corporate ? null : ($company->tags($p->location_id)['DepartmentRef']['value'] ?? null))) {
                ManagePurchases::refuse('Accounting location changed. Check the original posting.');
            }
            if ($p->quickbooks_id) {
                $row = $this->client->get($company, $path.'/'.$p->quickbooks_id)[$entity] ?? [];
            } else {
                $day = $body['TxnDate'];
                $rows = $this->client->query($company, $entity, "select * from {$entity} where TxnDate = '{$day}' maxresults 1000");
                if (count($rows) >= 1000) {
                    ManagePurchases::refuse('Check this busy day in QuickBooks before posting.');
                }
                $matches = collect($rows)->filter(fn ($r) => ($r['PrivateNote'] ?? null) === $body['PrivateNote'] || ($r['DocNumber'] ?? null) === $body['DocNumber'] || ((string) ($r['VendorRef']['value'] ?? $r['EntityRef']['value'] ?? '') === (string) ($body['VendorRef']['value'] ?? $body['EntityRef']['value']) && (int) round(($r['TotalAmt'] ?? 0) * 100) === $p->amount_cents));
                if ($matches->count() > 1 || ($matches->isNotEmpty() && ($matches->first()['PrivateNote'] ?? null) !== $body['PrivateNote'])) {
                    ManagePurchases::refuse('Possible existing transaction. Check QuickBooks before proceeding.');
                }
                $row = $matches->first() ?? ($this->client->post($company, $path, $body, intent: 'purchase:'.$p->id)[$entity] ?? []);
            }
            if (blank($row['Id'] ?? null) || ($p->quickbooks_id && $p->quickbooks_id !== (string) $row['Id']) ||
            (int) round(($row['TotalAmt'] ?? 0) * 100) !== $p->amount_cents || ($row['TxnDate'] ?? null) !== $body['TxnDate'] ||
            ($row['DepartmentRef']['value'] ?? null) !== ($body['DepartmentRef']['value'] ?? null) ||
            ($row['VendorRef']['value'] ?? $row['EntityRef']['value'] ?? null) !== ($body['VendorRef']['value'] ?? $body['EntityRef']['value']) ||
            ($row['AccountRef']['value'] ?? null) !== ($body['AccountRef']['value'] ?? null) ||
            ($row['Line'][0]['AccountBasedExpenseLineDetail']['AccountRef']['value'] ?? null) !== $body['Line'][0]['AccountBasedExpenseLineDetail']['AccountRef']['value'] ||
            ($bill && ! is_numeric($row['Balance'] ?? null))) {
                throw new QuickBooksUnavailable(__('The accounting entry differs. Review the original before making any corrections.'));
            }
            DB::transaction(function () use ($p, $actor, $row, $bill): void {
                $p->refreshForUpdate();
                Gate::forUser($actor)->authorize('review', $p);
                if (($p->quickbooks_id && $p->quickbooks_id !== (string) $row['Id']) || ! in_array($p->state, ['posting', 'posted'], true)) {
                    ManagePurchases::refuse('The purchase changed. Check QuickBooks.');
                }
                $p->forceFill(['state' => 'posted', 'quickbooks_id' => (string) $row['Id'], 'balance_cents' => $bill ? (int) round($row['Balance'] * 100) : 0])->save();
                $this->purchases->record($p, $actor);
            });
        } finally {
            $lock->release();
        }
    }
}
