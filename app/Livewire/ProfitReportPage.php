<?php

namespace App\Livewire;

use App\Enums\Permission;
use App\Support\Reports\FinanceReport;
use App\Support\Reports\ManagementProfit;
use Livewire\Attributes\Computed;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * @property-read ManagementProfit $management
 */
abstract class ProfitReportPage extends ReportPage
{
    #[Computed]
    public function management(): ManagementProfit
    {
        $this->authorize($this->reportPermission());
        abort_if($this->shown->isEmpty(), 403);
        [$first, $last] = $this->days();
        $company = $this->locationId === '' && $this->user->hasPermissionAcrossAllLocations(Permission::FinanceAccess)
            && $this->user->hasPermissionAcrossAllLocations(Permission::ViewReports);

        return new ManagementProfit($this->shown, FinanceReport::for($this->shown, $first, $last)->months(), $company, $this->user);
    }

    protected static function locationCell(string $name): string
    {
        return preg_match('/^\s*[=+@-]/u', $name) ? "'".$name : $name;
    }

    public function exportManagement(): StreamedResponse
    {
        $report = $this->management;
        $rows = [[$report->status().' management P&L', 'Location', ...array_values(ManagementProfit::LINES)]];
        $period = implode(' to ', [$report->months[0], last($report->months)]);
        foreach ($report->columns as $id => $figures) {
            $name = $id ? $report->shown->firstOrFail('id', $id)->name : 'Company';
            $rows[] = [$period, self::locationCell($name), ...array_map(self::dollarsCell(...), array_values($figures))];
        }
        $label = $report->company ? 'Company' : 'Selected locations';
        foreach ($report->monthly as $month => $figures) {
            $rows[] = [$month, $label.(in_array($month, $report->finalMonths, true) ? ' · Final' : ''), ...array_map(self::dollarsCell(...), array_values($figures))];
        }
        $rows[] = [implode(' to ', [$report->priorMonths[0], last($report->priorMonths)]), 'Previous · '.$label, ...array_map(self::dollarsCell(...), array_values($report->previous))];

        return $this->csv('management-profit', $rows);
    }
}
