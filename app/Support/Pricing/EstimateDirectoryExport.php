<?php

namespace App\Support\Pricing;

use App\Enums\DiscountKind;
use App\Enums\EstimateType;
use App\Enums\ProposalResult;
use App\Enums\RateMeasure;
use App\Models\Estimate;
use App\Models\EstimateOption;
use App\Models\ProjectBalanceAdjustment;
use App\Models\ProjectChangeOrder;
use App\Models\ProjectPayment;
use App\Support\Money;
use App\Support\Projects\Payments;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class EstimateDirectoryExport
{
    public const array RELATIONS = [
        'discounts', 'options.areas.surfaces', 'options.lineItems', 'proposal.property',
        'proposal.project.location',
        'proposal.project.changeOrders:id,project_id,status,price_change_cents',
        'proposal.project.invoices:id,project_id,number,amount_cents,voided_at',
        'proposal.project.payments:id,project_id,amount_cents,reversed_at,needs_approval,approved_at',
        'proposal.project.balanceAdjustments:id,project_id,kind,status,amount_cents,paid_on',
    ];

    /** Keep the column order stable even when there is no corresponding Banana field. */
    private const array HEADERS = [
        'Number', 'Status', 'Date', 'Std Date', 'Creation Date', 'Std Creation Date', 'Acceptance Date',
        'Std Acceptance Date', 'Type', 'Client', 'Email', 'Address', 'Company', 'City', 'State', 'Zip Code', 'Phone Number',
        'Job Address', 'Accepted via', 'Estimator', 'Prep (Hours)', 'Labor (Hours)', 'Total (Hours)', 'Labor ($)',
        'Materials ($)', 'Sub Total ($)', 'Additional Work Labor ($)', 'Additional Work Materials ($)',
        'Additional Work Total ($)', 'After Additional Work ($)', 'Added Options Labor ($)', 'Added Options Materials ($)',
        'Added Options Total ($)', 'Discount Description', 'Discount Rate (%)', 'Discount Total ($)', 'After Discount ($)',
        'Tax Rate (%)', 'Tax Description', 'Total Tax ($)', 'After Tax ($)', 'Sales Rate ($/hr)',
        'Sales Rate After Discount ($/hr)', 'Amount Paid ($)', 'Balance Due ($)', 'Total Dimensions lnft',
        'Total Dimensions sqft', 'Total Dimensions sqft Walls', 'Total Dimensions sqft Ceiling',
        "Total Dimensions sqft Floor'", 'Interior ($)', 'Interior (Hours)', 'Exterior ($)', 'Exterior (Hours)',
        'Integration Source Provider', 'Integration Source ID', 'Parent Quote Number', 'Child Invoice Numbers',
    ];

    /** @param iterable<array{estimate: Estimate, value: int, state: string}> $entries Authorized directory entries in display order. */
    public function download(iterable $entries, bool $selected): StreamedResponse
    {
        $name = 'Estimates '.now(config('app.display_timezone'))->format('m_d_Y').($selected ? ' (selected)' : '').'.csv';

        return response()->streamDownload(function () use ($entries): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }

            fputcsv($out, self::HEADERS, escape: '');
            foreach ($entries as $entry) {
                $values = $this->row($entry['estimate'], $entry['state'], $entry['value']);
                $cells = [];
                foreach (self::HEADERS as $key) {
                    $value = $values[$key] ?? '';
                    if (is_string($value) && preg_match('/^[\p{Z}\p{C}]*[=+@\-＝＋＠－]/u', $value)) {
                        $value = "'".$value;
                    }
                    $cells[] = $value;
                }
                fputcsv($out, $cells, escape: '');
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    public static function invoiced(Estimate $estimate): bool
    {
        return (self::job($estimate)['invoices'] ?? '') !== '';
    }

    /** @return array{job: string, hours: string, added: string, additional: string, balance: string, paid: string} */
    public static function columns(Estimate $estimate): array
    {
        $job = self::job($estimate);
        $scope = self::scope($estimate);
        $money = static fn (?int $cents): string => $cents === null ? '' : Money::format($cents, showCents: true);

        return [
            'job' => $job ? '#'.$job['id'] : '',
            'hours' => $scope ? (string) $scope['hours'] : '',
            'added' => $money($scope['added'] ?? null),
            'additional' => $money($job['additional'] ?? null),
            'balance' => $money($job['balance'] ?? null),
            'paid' => $money($job['paid'] ?? null),
        ];
    }

    /** @return array{id: int, additional: int, paid: int, balance: int, invoices: string}|null */
    private static function job(Estimate $estimate): ?array
    {
        $project = $estimate->proposal?->project;
        if (! $project || $estimate->proposal->result !== ProposalResult::Sold || $project->isCancelled()
            || $project->location_id !== $estimate->location_id || $project->lead_id !== $estimate->lead_id
            || ! Gate::allows('view', $project)) {
            return null;
        }

        $invoices = $project->invoices->whereNull('voided_at');
        $paid = (int) $project->payments->filter(fn (ProjectPayment $payment): bool => $payment->counts())->sum('amount_cents');
        $adjustments = $project->balanceAdjustments->filter(fn (ProjectBalanceAdjustment $adjustment): bool => $adjustment->counts());
        $reductions = $adjustments->whereIn('kind', [ProjectBalanceAdjustment::CREDIT, ProjectBalanceAdjustment::WRITE_OFF]);

        return [
            'id' => $project->id,
            'additional' => (int) $project->changeOrders->where('status', ProjectChangeOrder::STATUS_SIGNED)->sum('price_change_cents'),
            'paid' => $paid,
            'balance' => Payments::netCents(
                (int) $invoices->sum('amount_cents'), $paid, (int) $reductions->sum('amount_cents'),
                (int) $adjustments->where('kind', ProjectBalanceAdjustment::REFUND)->sum('amount_cents'),
            ),
            'invoices' => $invoices->implode('number', ', '),
        ];
    }

    /**
     * Match the sold option or the highest quoted option used in the directory.
     *
     * @return array{priced: PricedEstimate, hours: float, added: int, addedMaterials: int, materials: int, dimensions: array<string, float>}|null
     */
    private static function scope(Estimate $estimate): ?array
    {
        $chosen = $estimate->proposal?->estimate_option_id;
        $option = $chosen ? $estimate->options->find($chosen) : $estimate->options->sortByDesc('total_cents')->first();
        if (! $option instanceof EstimateOption) {
            return null;
        }

        $priced = app(EstimatePricing::class)->price($estimate, $option);
        $hours = round($priced->hours + $priced->prepHours, 4);
        $materials = $priced->materialsCents;
        $added = $addedMaterials = 0;
        $dimensions = array_fill_keys(array_column(RateMeasure::cases(), 'value'), 0.0);
        foreach ($priced->areas as $index => $area) {
            $room = $option->areas[$index];
            foreach ($area->surfaces as $position => $surface) {
                if (! $surface->isCounted) {
                    continue;
                }
                $dimensions[$surface->input->rate->measure->value] += $surface->amount;
                if ($room->scope_status === 'added' || $room->surfaces[$position]->scope_status === 'added') {
                    $added += $surface->totalCents();
                    $addedMaterials += $surface->materialsCents;
                }
            }
        }
        foreach ($priced->lineItems as $index => $line) {
            if (! $line->isCounted) {
                continue;
            }
            $cost = 0;
            foreach ($line->input->materials as $material) {
                $cost += (int) round((float) $material['quantity'] * 100) * $material['unit_price_cents'];
            }
            $lineMaterials = (int) round($cost / 100);
            $materials += $lineMaterials;
            if ($option->lineItems[$index]->scope_status === 'added') {
                $added += $line->priceCents;
                $addedMaterials += $lineMaterials;
            }
        }

        return compact('priced', 'hours', 'added', 'addedMaterials', 'materials', 'dimensions');
    }

    /** @return array<string, int|float|string|null> */
    private function row(Estimate $estimate, string $state, int $value): array
    {
        $lead = $estimate->lead;
        $timeZone = config('app.display_timezone');
        $created = $estimate->created_at?->timezone($timeZone);
        $accepted = $state === 'accepted' ? $estimate->proposal?->result_at?->timezone($timeZone) : null;
        $type = in_array($estimate->estimate_type, [EstimateType::ResidentialInterior, EstimateType::CommercialInterior], true) ? 'Interior' : 'Exterior';
        $job = self::job($estimate);
        $row = [
            'Number' => $estimate->id, 'Status' => $state === ProposalResult::Pending->value ? ProposalResult::ON_HOLD : ucfirst($state),
            'Date' => $created?->format('m/d/Y'), 'Std Date' => $created?->toDateString(),
            'Creation Date' => $created?->format('m/d/Y'), 'Std Creation Date' => $created?->toDateString(),
            'Acceptance Date' => $accepted?->format('m/d/Y'), 'Std Acceptance Date' => $accepted?->toDateString(),
            'Type' => $type, 'Client' => $estimate->recipientName(), 'Email' => $estimate->recipientEmail(),
            'Address' => $lead->inquiry_address, 'Company' => $lead->inquiry_business_name, 'City' => $lead->address_city,
            'State' => $lead->address_state, 'Zip Code' => $lead->address_postal_code, 'Phone Number' => $lead->displayPhone(),
            'Job Address' => $estimate->proposal->property->address ?? $lead->property?->address,
            'Estimator' => $estimate->created_by_name,
            'Additional Work Total ($)' => $job ? $job['additional'] / 100 : null,
            'Amount Paid ($)' => $job ? $job['paid'] / 100 : null,
            'Balance Due ($)' => $job ? $job['balance'] / 100 : null,
            'Child Invoice Numbers' => $job['invoices'] ?? null,
        ];

        $scope = self::scope($estimate);
        if ($scope === null) {
            return $row;
        }

        $priced = $scope['priced'];
        $hours = $scope['hours'];
        $beforeTax = $priced->subtotalCents - $priced->discountCents;
        $percentages = $estimate->discounts->where('kind', DiscountKind::Percentage);

        return $row + [
            'Prep (Hours)' => $priced->prepHours, 'Labor (Hours)' => $priced->hours, 'Total (Hours)' => $hours,
            'Labor ($)' => ($priced->subtotalCents - $scope['materials']) / 100,
            'Materials ($)' => $scope['materials'] / 100,
            'Sub Total ($)' => $priced->subtotalCents / 100,
            'Added Options Labor ($)' => ($scope['added'] - $scope['addedMaterials']) / 100,
            'Added Options Materials ($)' => $scope['addedMaterials'] / 100,
            'Added Options Total ($)' => $scope['added'] / 100,
            'Discount Description' => $estimate->discounts->implode('name', ', '),
            'Discount Rate (%)' => (float) $percentages->sum('value'),
            'Discount Total ($)' => $priced->discountCents / 100,
            'After Discount ($)' => $beforeTax / 100, 'Tax Rate (%)' => (float) $estimate->tax_percent,
            'Tax Description' => $estimate->tax_name, 'Total Tax ($)' => $priced->taxCents / 100,
            'After Tax ($)' => ($state === 'accepted' ? $priced->totalCents : $value) / 100,
            'Sales Rate ($/hr)' => $hours > 0 ? round($priced->subtotalCents / 100 / $hours, 2) : null,
            'Sales Rate After Discount ($/hr)' => $hours > 0 ? round($beforeTax / 100 / $hours, 2) : null,
            'Total Dimensions lnft' => $scope['dimensions'][RateMeasure::LinearFeet->value],
            'Total Dimensions sqft Walls' => $scope['dimensions'][RateMeasure::WallArea->value],
            'Total Dimensions sqft Ceiling' => $scope['dimensions'][RateMeasure::CeilingArea->value],
            "Total Dimensions sqft Floor'" => $scope['dimensions'][RateMeasure::FloorArea->value],
            $type.' ($)' => $priced->subtotalCents / 100, $type.' (Hours)' => $hours,
        ];
    }
}
