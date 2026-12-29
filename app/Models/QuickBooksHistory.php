<?php

namespace App\Models;

use Database\Factories\QuickBooksHistoryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * @property int $id
 * @property string $identity
 * @property string $source
 * @property string $kind
 * @property string $posted_on
 * @property int $amount_cents
 * @property array<string,mixed> $original
 * @property string|null $classification
 * @property int $revision
 * @property list<array<string,mixed>>|null $reviews
 */
class QuickBooksHistory extends Model
{
    /** @use HasFactory<QuickBooksHistoryFactory> */
    use HasFactory;

    public const array EXPENSE = ['project' => 'Project cost', 'location' => 'Location overhead', 'corporate' => 'Corporate overhead', 'transfer' => 'Transfer between accounts', 'other' => 'Other balance sheet activity', 'existing' => 'Already recorded'];

    public const array INVOICE = ['project' => 'Project invoice', 'existing' => 'Already recorded'];

    protected $hidden = ['original', 'reviews'];

    protected function casts(): array
    {
        return ['original' => 'encrypted:array', 'reviews' => 'encrypted:array'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $item): void {
            if ($item->isDirty(['identity', 'source', 'kind', 'posted_on', 'amount_cents', 'original', 'imported_by'])) {
                throw new LogicException('Preserve the original QuickBooks record.');
            }
        });
        static::deleting(function (): never {
            throw new LogicException('Keep the QuickBooks review history.');
        });
    }

    /** @return array<string,string> */
    public function options(): array
    {
        return $this->kind === 'invoice' ? self::INVOICE : self::EXPENSE;
    }
}
