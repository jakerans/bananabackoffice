<?php

namespace App\Models;

use Database\Factories\ReconciliationSourceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $kind
 * @property string $name
 * @property string $first_month
 */
class ReconciliationSource extends Model
{
    /** @use HasFactory<ReconciliationSourceFactory> */
    use HasFactory;

    public const array KINDS = [
        'bank' => 'Bank account',
        'card' => 'Card statement',
        'processor' => 'Processor settlements',
        'supplier' => 'Supplier account',
        'books' => 'QuickBooks transactions',
        'payroll' => 'Payroll totals',
    ];
}
