<?php

namespace App\Support\Projects;

use App\Models\ProjectPayment;
use Illuminate\Database\Eloquent\Builder;

final class PaymentExceptions
{
    /**
     * @param  list<int>  $locations
     * @return Builder<ProjectPayment>
     */
    public static function forLocations(array $locations): Builder
    {
        $paid = ProjectPayment::query()->counted()->whereColumn('project_invoice_id', 'project_invoices.id')->selectRaw('coalesce(sum(amount_cents), 0)');

        return ProjectPayment::query()
            ->whereHas('project', fn (Builder $jobs) => $jobs->whereIn('location_id', $locations))
            ->where(fn (Builder $issues) => $issues
                ->where(fn (Builder $returns) => $returns->where('outcome', ProjectPayment::RETURNED)
                    ->where(fn (Builder $open) => $open->whereNull('reconciled_at')
                        ->orWhereHas('invoice', fn (Builder $invoice) => $invoice->whereNull('voided_at')->where('amount_cents', '>', $paid))))
                ->orWhere(fn (Builder $conflict) => $conflict->where('outcome', ProjectPayment::CONFLICT)->whereNull('reversed_at'))
                ->orWhere(fn (Builder $missing) => $missing->whereNotNull('posting_missing_at')->whereNull('reversed_at'))
                ->orWhere(fn (Builder $late) => $late->counted()->whereNull('quickbooks_payment_id')
                    ->whereHas('invoice', fn (Builder $invoice) => $invoice->whereNotNull('quickbooks_invoice_id')->whereNull('voided_at'))))
            ->orderByRaw('case when outcome = ? then 0 else 1 end', [ProjectPayment::RETURNED])
            ->latest('id');
    }

    public static function action(ProjectPayment $payment): string
    {
        return match (true) {
            $payment->outcome === ProjectPayment::RETURNED && ! $payment->reconciled_at => __('ACH returned · check replacement and reconcile in QuickBooks'),
            $payment->outcome === ProjectPayment::RETURNED => __('ACH returned · collect the remaining balance'),
            $payment->posting_missing_at !== null => __('Verify missing QuickBooks payment'),
            $payment->outcome === ProjectPayment::CONFLICT => __('Resolve payment mismatch'),
            default => __('Payment received · check QuickBooks sync'),
        };
    }
}
