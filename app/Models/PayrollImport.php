<?php

namespace App\Models;

use Database\Factories\PayrollImportFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * @property int $id
 * @property string $provider
 * @property string $reference
 * @property string $starts_on
 * @property string $ends_on
 * @property string $paid_on
 * @property int $total_cents
 * @property array<string,mixed> $breakdown
 * @property bool|null $active
 * @property string|null $void_reason
 */
class PayrollImport extends Model
{
    /** @use HasFactory<PayrollImportFactory> */
    use HasFactory;

    public const array PROVIDERS = ['gusto' => 'Gusto', 'quickbooks' => 'QuickBooks Payroll'];

    protected $hidden = ['breakdown', 'void_reason'];

    protected function casts(): array
    {
        return ['breakdown' => 'encrypted:array', 'active' => 'boolean', 'void_reason' => 'encrypted'];
    }

    public static function allocations(): Builder
    {
        return DB::table('payroll_allocations')->join('payroll_imports', 'payroll_imports.id', '=', 'payroll_import_id')->where('payroll_imports.active', true);
    }

    public static function covers(int $projectId, string $date): bool
    {
        return self::allocations()->where('project_id', $projectId)->where('earned_month', substr($date, 0, 7))
            ->where('starts_on', '<=', $date)->where('ends_on', '>=', $date)->exists();
    }
}
