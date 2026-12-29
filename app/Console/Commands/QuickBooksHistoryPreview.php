<?php

namespace App\Console\Commands;

use App\Support\Money;
use App\Support\QuickBooks\HistoryFile;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

#[Signature('backoffice:check-history {file : Private normalized QuickBooks JSON file}')]
#[Description('Validate source totals without storing transactions or contacting QuickBooks')]
class QuickBooksHistoryPreview extends Command
{
    public function handle(): int
    {
        $path = $this->argument('file');
        if (! is_string($path) || ! is_file($path) || ! is_readable($path) || filesize($path) > 2097152) {
            $this->error('Choose a readable history file up to 2 MB.');

            return self::FAILURE;
        }
        try {
            $summary = HistoryFile::read((string) file_get_contents($path))['summary'];
        } catch (ValidationException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }
        $this->line("{$summary['from']} to {$summary['through']} · {$summary['count']} records");
        foreach ($summary['totals'] as $source => $totals) {
            foreach ($totals as $kind => $values) {
                $this->line("{$source} {$kind}: {$values['count']} · ".Money::format($values['cents'], true));
            }
        }

        return self::SUCCESS;
    }
}
