<?php

use App\Actions\QuickBooks\ReadPaymentsFromQuickBooks;
use App\Models\SchedulerHeartbeat;

beforeEach(function () {
    $this->travelTo('2026-12-18 16:00:00');
    config(['services.quickbooks.client_id' => null, 'services.quickbooks.client_secret' => null]);
});

test('an external monitor can confirm recent work without updating the timers', function () {
    SchedulerHeartbeat::query()->forceCreate(['name' => SchedulerHeartbeat::QUEUE_TICK, 'last_ran_at' => now()->subMinutes(5)]);

    $this->artisan('backoffice:health-check', ['--backup-status' => 'success', '--backup-completed-at' => '2026-12-18T14:30:00Z'])
        ->assertSuccessful();

    expect(SchedulerHeartbeat::query()->sole()->last_ran_at->toDateTimeString())->toBe('2026-12-18 15:55:00');
});

test('an unverified hourly backup fails the check even when the scheduler is current', function (array $options, string $alert) {
    SchedulerHeartbeat::query()->forceCreate(['name' => SchedulerHeartbeat::QUEUE_TICK, 'last_ran_at' => now()]);

    $this->artisan('backoffice:health-check', $options)
        ->expectsOutputToContain($alert)->doesntExpectOutputToContain('invalid-input')->assertFailed();
})->with([
    'missing observation' => [[], 'Backup observation missing'],
    'unsuccessful latest backup' => [['--backup-status' => 'failed', '--backup-completed-at' => '2026-12-18T15:45:00Z'], 'Latest backup failed'],
    'missing completion time' => [['--backup-status' => 'success'], 'valid UTC'],
    'malformed completion time' => [['--backup-status' => 'success', '--backup-completed-at' => 'invalid-input'], 'valid UTC'],
    'invalid date' => [['--backup-status' => 'success', '--backup-completed-at' => '2026-11-48T15:30:00Z'], 'valid UTC'],
    'future completion' => [['--backup-status' => 'success', '--backup-completed-at' => '2026-12-18T16:00:01Z'], 'valid UTC'],
    'overdue backup' => [['--backup-status' => 'success', '--backup-completed-at' => '2026-12-18T14:29:59Z'], 'No successful backup'],
]);

test('all missing observations are reported together when payments are configured', function () {
    config(['services.quickbooks.client_id' => 'configured', 'services.quickbooks.client_secret' => 'configured']);

    $this->artisan('backoffice:health-check')
        ->expectsOutputToContain('Queue tick')->expectsOutputToContain('QuickBooks payment sync')
        ->expectsOutputToContain('Backup observation missing')->assertFailed();
});

test('an overdue or future timer fails even when the other timer is healthy', function (int $tickAge, int $syncAge, string $alert) {
    config(['services.quickbooks.client_id' => 'configured', 'services.quickbooks.client_secret' => 'configured']);
    SchedulerHeartbeat::query()->forceCreate(['name' => SchedulerHeartbeat::QUEUE_TICK, 'last_ran_at' => now()->subSeconds($tickAge)]);
    SchedulerHeartbeat::query()->forceCreate(['name' => SchedulerHeartbeat::QUICKBOOKS_PAYMENTS, 'last_ran_at' => now()->subSeconds($syncAge)]);

    $this->artisan('backoffice:health-check', ['--backup-status' => 'success', '--backup-completed-at' => '2026-12-18T15:30:00Z'])
        ->expectsOutputToContain($alert)->assertFailed();
})->with([
    'stopped tick' => [301, 0, 'Queue tick'],
    'future tick' => [-1, 0, 'Queue tick'],
    'stopped payments' => [0, 1801, 'QuickBooks payment sync'],
    'future payments' => [0, -1, 'QuickBooks payment sync'],
]);

test('unconfigured payment checks never record a success', function () {
    $this->artisan('backoffice:quickbooks-payments')->assertSuccessful();

    expect(SchedulerHeartbeat::lastRanAt(SchedulerHeartbeat::QUICKBOOKS_PAYMENTS))->toBeNull();
});

test('only a fully successful payment sync refreshes its heartbeat', function () {
    config(['services.quickbooks.client_id' => 'configured', 'services.quickbooks.client_secret' => 'configured']);
    $success = ['projects' => 1, 'read' => 1, 'removed' => 0, 'sent' => 0, 'failed' => []];
    $partial = [...$success, 'failed' => ['Sample job title']];
    $this->mock(ReadPaymentsFromQuickBooks::class)->shouldReceive('open')->times(3)->andReturn($success, $partial, $success);

    $this->artisan('backoffice:quickbooks-payments')->assertSuccessful();
    $this->travel(15)->minutes();
    $this->artisan('backoffice:quickbooks-payments')->doesntExpectOutputToContain('Sample job title')->assertFailed();
    expect(SchedulerHeartbeat::lastRanAt(SchedulerHeartbeat::QUICKBOOKS_PAYMENTS)->toDateTimeString())->toBe('2026-12-18 16:00:00');

    $this->travel(15)->minutes();
    $this->artisan('backoffice:quickbooks-payments')->assertSuccessful();
    expect(SchedulerHeartbeat::query()->sole()->last_ran_at->toDateTimeString())->toBe('2026-12-18 16:30:00');
});
