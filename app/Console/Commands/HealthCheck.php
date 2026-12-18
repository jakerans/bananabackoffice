<?php

namespace App\Console\Commands;

use App\Models\SchedulerHeartbeat;
use App\Support\QuickBooks\QuickBooksClient;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('backoffice:health-check
    {--backup-status= : Latest backup result supplied by the external monitor (success or failed)}
    {--backup-completed-at= : UTC completion time of the latest successful backup, for example 2026-12-18T16:00:00Z}')]
#[Description('Read queue and payment heartbeats and check the supplied hourly backup observation. Return nonzero if any check fails.')]
class HealthCheck extends Command
{
    private const int PAYMENT_MINUTES = 30;

    private const int BACKUP_MINUTES = 90;

    public function handle(): int
    {
        $queue = $this->checkHeartbeat(SchedulerHeartbeat::QUEUE_TICK, 'Queue tick', ProductionCheck::SCHEDULER_MINUTES);
        $payments = ! QuickBooksClient::isConfigured()
            || $this->checkHeartbeat(SchedulerHeartbeat::QUICKBOOKS_PAYMENTS, 'QuickBooks payment sync', self::PAYMENT_MINUTES);
        $backup = $this->checkBackup();

        if (! $queue || ! $payments || ! $backup) {
            return self::FAILURE;
        }

        $this->components->info('All required heartbeats and the supplied backup observation are current.');

        return self::SUCCESS;
    }

    private function checkHeartbeat(string $name, string $label, int $minutes): bool
    {
        try {
            $last = SchedulerHeartbeat::lastRanAt($name);
        } catch (Throwable) {
            $this->components->error("{$label} heartbeat could not be read. Check the database.");

            return false;
        }

        if ($last === null || $last->isFuture() || $last->lessThan(now()->startOfSecond()->subMinutes($minutes))) {
            $this->components->error("{$label} needs a heartbeat within the last {$minutes} minutes. Check the scheduler and application logs.");

            return false;
        }

        return true;
    }

    private function checkBackup(): bool
    {
        $status = $this->option('backup-status');
        if ($status === 'failed') {
            $this->components->error('Latest backup failed. Check the backup provider.');

            return false;
        }

        if ($status !== 'success') {
            $this->components->error('Backup observation missing or invalid. Supply the latest result with --backup-status.');

            return false;
        }

        $value = $this->option('backup-completed-at');
        $format = 'Y-m-d\TH:i:s\Z';
        $completed = is_string($value) ? DateTimeImmutable::createFromFormat('!'.$format, $value, new DateTimeZone('UTC')) : false;

        if (! $completed || $completed->format($format) !== $value || $completed > now()) {
            $this->components->error('Supply a valid UTC --backup-completed-at timestamp no later than now.');

            return false;
        }

        if ($completed < now()->startOfSecond()->subMinutes(self::BACKUP_MINUTES)) {
            $this->components->error('No successful backup within the last '.self::BACKUP_MINUTES.' minutes. Check the backup schedule.');

            return false;
        }

        return true;
    }
}
