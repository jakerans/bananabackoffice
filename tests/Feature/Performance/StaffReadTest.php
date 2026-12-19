<?php

use App\Actions\Queue\ClaimNextLead;
use App\Enums\Role;
use App\Models\Location;
use App\Models\QuickBooksConnection;
use App\Models\User;
use App\Support\Queue\QueueClaim;
use Illuminate\Http\Client\Request;
use Illuminate\Process\Pool;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;

/** Make the fixture's invoices visible to the payment poller. Only the two partial ones need a read. */
function connectStaffInvoices(): void
{
    DB::table('project_invoices')->whereNull('quickbooks_invoice_id')->update(['quickbooks_invoice_id' => DB::raw('id')]);
    DB::table('project_payments')->whereNull('quickbooks_payment_id')->update(['quickbooks_payment_id' => DB::raw('id')]);

    foreach (Location::query()->whereNotIn('id', QuickBooksConnection::query()->select('location_id'))->get() as $location) {
        (new QuickBooksConnection)->forceFill([
            'location_id' => $location->id, 'realm_id' => (string) $location->id,
            'access_token' => fake()->uuid(), 'refresh_token' => fake()->uuid(),
            'access_token_expires_at' => now()->addHours(2), 'connected_at' => now(),
        ])->save();
    }
}

function fakeStaffInvoiceReads(): void
{
    config(['services.quickbooks.client_id' => fake()->uuid(), 'services.quickbooks.client_secret' => fake()->uuid(), 'services.quickbooks.environment' => 'sandbox']);
    Http::preventStrayRequests();
    Http::fake(['sandbox-quickbooks.api.intuit.com/*/invoice/*' => function (Request $request) {
        expect($request->method())->toBe('GET');

        return Http::response(['Invoice' => ['Id' => basename(parse_url($request->url(), PHP_URL_PATH))]]);
    }]);
}

test('the payment poller reads only outstanding invoices as settled history grows', function () {
    $branch = Location::factory()->create();
    $sample = soldProject($branch, User::factory()->withRoleAt(Role::SalesConsultant, $branch)->create());
    fakeStaffInvoiceReads();
    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });
    $previous = 0;
    $counts = [];
    $profile = getenv('BACKOFFICE_PROFILE') === '1';
    foreach ($profile ? [100, 1000, 10000] : [10, 100] as $size) {
        addInvoicedProjects([$sample], $size - $previous, $previous === 0 ? 2 : 0);
        connectStaffInvoices();
        $previous = $size;
        $queries = 0;
        if ($profile) {
            memory_reset_peak_usage();
        }
        $start = hrtime(true);
        expect(Artisan::call('backoffice:quickbooks-payments'))->toBe(0);
        expect(Artisan::output())->toContain('2 jobs checked, 0 read, 0 removed, 0 sent.');
        if ($profile) {
            fprintf(STDERR, "Payment sync %d jobs %d queries %.1f ms %.1f MiB peak\n", $size, $queries, (hrtime(true) - $start) / 1e6, memory_get_peak_usage(true) / 1048576);
        }
        $counts[] = $queries;
    }
    Http::assertSentCount(count($counts) * 2);
    expect(end($counts))->toBe(reset($counts));
});

/**
 * @return list<array{int, string, string}>
 */
function staffReadCases(int $jobs, bool $concurrent): array
{
    $branch = Location::factory()->create(['timezone' => 'America/New_York']);
    $other = Location::factory()->create();
    $seller = User::factory()->withRoleAt(Role::SalesConsultant, $branch)->create();
    $receiver = User::factory()->withRoleAt(Role::CallCenterAgent, $branch)->create();
    bookAppointment(bookableLead($branch), $seller, $receiver);
    dueLead($branch);
    $visit = soldProject($branch, $seller);
    $examples = [soldProject($branch, $seller), soldProject($other, User::factory()->withRoleAt(Role::SalesConsultant, $other)->create())];
    addInvoicedProjects($examples, $jobs, 2);

    $cases = [];
    foreach ([
        [3, Role::CallCenterAgent, 'leads', [], 'leads-scope'],
        [2, Role::LocationManager, 'sales.calendar', [], 'calendar-views'],
        [3, Role::CallCenterAgent, 'marketing.call_center.queue', [], 'next-lead'],
        [2, Role::LocationManager, 'customers.journey', ['account' => $visit->account_id, 'project' => $visit->id], 'customer-journey'],
        [2, Role::Finance, 'finance.reports', [], 'finance-reports'],
        [3, Role::Finance, 'finance.receivables', ['location' => 'all'], 'receivables-total'],
    ] as [$count, $role, $name, $parameters, $marker]) {
        foreach (range(1, $concurrent ? $count : 1) as $i) {
            $staff = $role === Role::Finance ? User::factory()->withRoleEverywhere($role) : User::factory()->withRoleAt($role, $branch);
            $cases[] = [$staff->create()->id, route($name, $parameters), $marker];
        }
    }

    return $cases;
}

/**
 * Each child starts in the normal in-memory test database. Switch to the
 * parent's disposable database after Pest boots. Only the scheduler and the three setters may write.
 */
function useStaffReadDatabase(string $dir): void
{
    config(['database.connections.staff_read' => ['driver' => 'sqlite', 'database' => $dir.'/sample.sqlite', 'foreign_key_constraints' => true]]);
    DB::setDefaultConnection('staff_read');
    Schema::clearResolvedInstance('db.schema');
}

/** @param list<array{int, string, string}> $cases */
function runStaffReaders(string $id, string $dir, array $cases): void
{
    $pool = Process::pool(function (Pool $pool) use ($id, $cases, $dir): void {
        foreach (array_keys($cases) as $index) {
            $views = $dir.'/views-'.$index;
            File::makeDirectory($views);
            $pool->as((string) $index)->path(base_path())->timeout(150)->env([
                'APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'DB_URL' => '',
                'BACKOFFICE_READ_RUN' => $id, 'BACKOFFICE_READ_WORKER' => (string) $index, 'VIEW_COMPILED_PATH' => $views,
            ])->command([PHP_BINARY, 'vendor/bin/pest', __FILE__, '--filter=staff can read', '--do-not-cache-result', '--compact', '--colors=never']);
        }
    })->start();
    $results = $pool->wait();
    foreach (array_keys($cases) as $index) {
        $results[$index]->throw();
    }
    expect(File::glob($dir.'/samples-*'))->toHaveCount(count($cases) - 1);
    $samples = collect(File::glob($dir.'/samples-*'))->flatMap(fn (string $file): array => File::json($file));
    expect($samples)->toHaveCount((count($cases) - 1) * 32);
    $schedule = collect(File::json($dir.'/schedule.json'));
    expect($schedule->where('task', 'tick'))->toHaveCount(31);
    expect($schedule->where('task', 'sync'))->toHaveCount(3);
    foreach ($schedule->groupBy('task') as $task => $runs) {
        fprintf(STDERR, "%s %d runs, max %.1f ms\n", $task, $runs->count(), $runs->max('ms'));
    }
    $claims = $samples->whereNotNull('claim');
    expect($claims)->toHaveCount(3);
    expect($claims->where('claim', QueueClaim::GIVEN))->toHaveCount(1);
    expect($claims->where('claim', QueueClaim::NOTHING_DUE))->toHaveCount(2);
    foreach ($samples->groupBy('page')->put('overall', $samples) as $page => $rows) {
        $times = $rows->where('round', '>', 0)->pluck('ms')->sort()->values();
        fprintf(STDERR, "%s %d warm reads, p50 %.1f ms, p95 %.1f ms, max %d queries, %.1f MiB peak, first p50 %.1f ms\n",
            $page, $times->count(), $times->median(), $times[(int) ceil(.95 * $times->count()) - 1],
            $rows->where('round', '>', 0)->max('queries'), $rows->max('memory'), $rows->where('round', 0)->median('ms'));
    }
}

/** Opt into the synchronized SQLite lab with BACKOFFICE_STAFF_READS=15. */
test('staff can read their daily screens with a mixed two-location payment history', function () {
    $this->travelTo('2026-11-02 15:00:00');
    $run = getenv('BACKOFFICE_READ_RUN');
    $id = $run === false ? bin2hex(random_bytes(12)) : $run;
    $worker = (int) getenv('BACKOFFICE_READ_WORKER');
    $peak = getenv('BACKOFFICE_STAFF_READS') === '15';
    $original = DB::getDefaultConnection();
    $created = false;
    $dir = sys_get_temp_dir().'/staff-read-'.$id;

    try {
        if ($run !== false) {
            expect($run)->toMatch('/\A[a-f0-9]{24}\z/');
            useStaffReadDatabase($dir);
            [$userId, $url, $marker] = File::json($dir.'/cases.json')[$worker];
            if ($marker === 'scheduler') {
                fakeStaffInvoiceReads();
            } elseif ($marker !== 'next-lead') {
                DB::statement('PRAGMA query_only = ON');
            }
        } elseif ($peak) {
            $created = File::makeDirectory($dir);
            expect($created)->toBeTrue();
            touch($dir.'/sample.sqlite');
            useStaffReadDatabase($dir);
            expect(Artisan::call('migrate', ['--database' => 'staff_read', '--no-interaction' => true]))->toBe(0);
            $cases = staffReadCases(10000, true);
            connectStaffInvoices();
            $cases[] = [0, '', 'scheduler'];
            File::put($dir.'/cases.json', json_encode($cases, JSON_THROW_ON_ERROR));
            runStaffReaders($id, $dir, $cases);

            return;
        } else {
            $cases = staffReadCases(10, false);
            foreach ($cases as [$userId, $url, $marker]) {
                $this->actingAs(User::query()->findOrFail($userId))->get($url)->assertSeeHtml('data-test="'.$marker.'"');
            }

            return;
        }

        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });
        $samples = [];
        $startTime = now()->toImmutable();
        foreach (range(0, 31) as $round) {
            $this->travelTo($startTime->addMinutes($round));
            if ($marker !== 'scheduler') {
                $this->actingAs(User::query()->findOrFail($userId));
            }
            touch($dir.'/ready-'.$round.'-'.$worker);
            $deadline = microtime(true) + 60;
            while (count(File::glob($dir.'/ready-'.$round.'-*')) < 16) {
                if (microtime(true) > $deadline) {
                    throw new RuntimeException('Timed out waiting for the staff read group.');
                }
                usleep(1000);
            }
            if ($marker === 'scheduler') {
                if ($round > 0) {
                    $start = hrtime(true);
                    expect(Artisan::call('backoffice:queue-tick'))->toBe(0);
                    expect(Artisan::output())->toContain(' 0 failures.');
                    $samples[] = ['task' => 'tick', 'ms' => (hrtime(true) - $start) / 1e6];
                    if ($round % 15 === 1) {
                        $start = hrtime(true);
                        expect(Artisan::call('backoffice:quickbooks-payments'))->toBe(0);
                        expect(Artisan::output())->toContain('2 jobs checked, 0 read, 0 removed, 0 sent.');
                        $samples[] = ['task' => 'sync', 'ms' => (hrtime(true) - $start) / 1e6];
                    }
                }

                continue;
            }
            memory_reset_peak_usage();
            $queries = 0;
            $start = hrtime(true);
            $claim = $round === 31 && $marker === 'next-lead' ? app(ClaimNextLead::class)->handle(auth()->user())->status : null;
            $response = $this->get($url);
            $samples[] = ['claim' => $claim, 'page' => $marker, 'round' => $round, 'ms' => (hrtime(true) - $start) / 1e6,
                'queries' => $queries, 'memory' => memory_get_peak_usage(true) / 1048576];
            if ($claim === QueueClaim::GIVEN) {
                $response->assertOk();
            } else {
                $response->assertSeeHtml('data-test="'.$marker.'"');
            }
        }
        if ($marker === 'scheduler') {
            Http::assertSentCount(6);
        }
        File::put($marker === 'scheduler' ? $dir.'/schedule.json' : $dir.'/samples-'.$worker, json_encode($samples, JSON_THROW_ON_ERROR));
    } finally {
        DB::setDefaultConnection($original);
        DB::purge('staff_read');
        Schema::clearResolvedInstance('db.schema');
        if ($created) {
            File::deleteDirectory($dir);
        }
    }
});
