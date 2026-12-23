<?php

namespace App\Console\Commands;

use App\Actions\QuickBooks\ReadPaymentsFromQuickBooks;
use App\Models\SchedulerHeartbeat;
use App\Support\QuickBooks\QuickBooksClient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('backoffice:quickbooks-payments {--include-paid}')]
#[Description('Read the payments customers made in QuickBooks onto their jobs, and send QuickBooks what Backoffice recorded')]
class QuickBooksPayments extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(ReadPaymentsFromQuickBooks $readPaymentsFromQuickBooks): int
    {
        if (! QuickBooksClient::isConfigured()) {
            $this->components->info('QuickBooks is not set up on this server; nothing read.');

            return self::SUCCESS;
        }

        $done = $readPaymentsFromQuickBooks->open((bool) $this->option('include-paid'));

        $this->components->info(sprintf('QuickBooks payments: %d jobs checked, %d read, %d removed, %d sent.', $done['projects'], $done['read'], $done['removed'], $done['sent']));

        if ($done['failed'] !== []) {
            $this->components->warn(sprintf('QuickBooks could not be checked for %d jobs. Check the application logs.', count($done['failed'])));

            return self::FAILURE;
        }

        SchedulerHeartbeat::query()->upsert(
            [['name' => SchedulerHeartbeat::QUICKBOOKS_PAYMENTS, 'last_ran_at' => now()]],
            ['name'],
            ['last_ran_at'],
        );

        return self::SUCCESS;
    }
}
