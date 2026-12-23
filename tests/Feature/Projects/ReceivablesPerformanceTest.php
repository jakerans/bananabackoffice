<?php

use App\Actions\Staff\RevokeAccess;
use App\Enums\Role;
use App\Models\Location;
use App\Models\Project;
use App\Models\User;
use App\Support\Access\CurrentLocation;
use App\Support\Access\LocationContext;
use App\Support\Attention\MyWorkToday;
use App\Support\Projects\OutstandingBalances;
use App\Support\Projects\Payments;
use App\Support\Projects\ProjectQueueReturn;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

test('paid history adds no per-project reads to Receivables or invoice follow-ups', function () {
    $this->travelTo('2026-11-02 15:00:00');
    $locations = Location::factory()->count(2)->create();
    $finance = User::factory()->withRoleEverywhere(Role::Finance)->create();
    $manager = User::factory()->withRoleEverywhere(Role::ProductionManager)->create();
    $examples = [];
    foreach ($locations as $location) {
        $examples[] = soldProject($location, User::factory()->withRoleAt(Role::SalesConsultant, $location)->create(), [
            'production_manager_id' => $manager->id, 'awaiting_deposit' => false,
        ]);
    }
    $this->actingAs($finance);
    $work = new MyWorkToday($manager, LocationContext::allLocations());
    $profile = getenv('BACKOFFICE_PROFILE') === '1';
    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });
    $measure = function (string $name, int $size, Closure $request) use (&$queries, $profile): int {
        $queries = 0;
        if ($profile) {
            memory_reset_peak_usage();
        }
        $started = hrtime(true);
        $request();
        if ($profile) {
            fprintf(STDERR, "%s %d jobs %d queries %.1f ms %.1f MiB peak\n", $name, $size, $queries, (hrtime(true) - $started) / 1e6, memory_get_peak_usage(true) / 1048576);
        }

        return $queries;
    };
    $previous = 0;
    $results = [];
    foreach ($profile ? [100, 1000, 10000] : [10, 100] as $size) {
        addInvoicedProjects($examples, $size - $previous, $previous === 0 ? 2 : 0);
        $previous = $size;
        foreach (['first', 'repeat'] as $pass) {
            $results[$size] = [
                $measure("Receivables $pass", $size, function () {
                    $this->get(route('finance.receivables', ['location' => 'all']))->assertOk()->assertSee('$80');
                }),
                $measure("Home tasks $pass", $size, function () use ($work) {
                    expect(collect($work->tasks())->filter(fn (array $task): bool => str_starts_with($task['action'], 'Follow up on invoice #INV-')))->toHaveCount(2);
                }),
            ];
        }
    }

    expect(end($results))->toBe(reset($results));
});

test('a page of balances retains every eligible cent and changing location returns to the first page', function () {
    $this->travelTo('2026-11-02 15:00:00');
    $location = Location::factory()->create();
    $viewer = User::factory()->withRoleAt(Role::Finance, $location)->create();
    $sample = soldProject($location, User::factory()->withRoleAt(Role::SalesConsultant, $location)->create());
    addInvoicedProjects([$sample], 26, 26);

    Livewire::actingAs($viewer)->test('pages::finance.receivables')
        ->set('locationId', 'all')
        ->assertSee('$1,040')->assertSee('Repaint 25')->assertDontSee('Repaint 26')
        ->call('nextPage', 'not_duePage')
        ->assertSee('$1,040')->assertDontSee('Repaint 25')->assertSee('Repaint 26')
        ->assertSee('queue_not_duePage=2')
        ->set('locationId', (string) $location->id)
        ->assertSee('Repaint 25')->assertDontSee('Repaint 26')
        ->set('locationId', (string) Location::factory()->create()->id)
        ->assertDontSee('Repaint')->assertDontSee('$1,040')->assertSee('$0');

    $queue = ProjectQueueReturn::parameters(['queue' => 'receivables', 'queue_location' => 'all', 'queue_not_duePage' => '2', 'queue_exceptionsPage' => '3', 'queue_other' => '3'], $viewer);
    expect(ProjectQueueReturn::link($queue)['url'])->toBe(route('finance.receivables', ['location' => 'all', 'not_duePage' => '2', 'exceptionsPage' => '3']));
});

test('summary and ledger agree on partial payments, approvals, reversals, voids and adjustments', function () {
    $this->travelTo('2026-11-02 15:00:00');
    $location = Location::factory()->create();
    $sample = soldProject($location, User::factory()->withRoleAt(Role::SalesConsultant, $location)->create());
    addInvoicedProjects([$sample], 1, 1);
    $job = Project::query()->where('title', 'Repaint 1')->sole();
    $invoice = $job->invoices()->sole();
    DB::table('project_invoices')->insert(['project_id' => $job->id, 'kind' => 'deposit', 'number' => 'old', 'amount_cents' => 6000, 'sent_on' => '2026-10-20', 'voided_at' => now()]);
    foreach ([[100, null, null], [501, now(), null], [200, now(), now()]] as [$cents, $approved, $reversed]) {
        DB::table('project_payments')->insert([
            'project_id' => $job->id, 'project_invoice_id' => $invoice->id, 'amount_cents' => $cents, 'method' => 'check',
            'received_on' => '2026-11-01', 'needs_approval' => true, 'approved_at' => $approved, 'reversed_at' => $reversed,
        ]);
    }

    foreach ([
        ['credit', 500, 'approved', null],
        ['credit', 600, 'declined', null],
        ['write_off', 200, 'approved', null],
        ['refund', 100, 'approved', null],
        ['refund', 220, 'approved', '2026-11-02'],
        ['credit', 300, 'requested', null],
    ] as [$kind, $amount, $status, $paid]) {
        DB::table('project_balance_adjustments')->insert([
            'project_id' => $job->id, 'kind' => $kind, 'amount_cents' => $amount, 'status' => $status, 'paid_on' => $paid, 'reason' => 'Correction',
        ]);
    }

    $expected = 10000 - 6000 - 501 - 500 - 200 + 220;
    expect(Payments::for($job)->balanceCents())->toBe($expected)
        ->and(OutstandingBalances::amounts(Project::query())->sole()['cents'])->toBe($expected);
    $viewer = User::factory()->withRoleAt(Role::Finance, $location)->create();
    Livewire::actingAs($viewer)->test('pages::finance.receivables')->assertSee('$30.19')->assertSee('Repaint 1');
});

test('finance access is location-specific on each page request and ends after the grant is removed', function () {
    $this->travelTo('2026-11-02 15:00:00');
    [$first, $other] = Location::factory()->count(2)->create();
    $viewer = User::factory()->withRoleAt(Role::Finance, $first)->withRoleAt(Role::SalesConsultant, $other)->create();
    $seller = User::factory()->withRoleAt(Role::SalesConsultant, $first)->create();
    addInvoicedProjects([soldProject($first, $seller), soldProject($other, $viewer)], 2, 2);

    $this->actingAs($viewer)->withSession([CurrentLocation::SESSION_KEY => $first->id]);
    $page = Livewire::withQueryParams(['location' => 'all'])->test('pages::finance.receivables')
        ->assertSee('Repaint 1')->assertDontSee('Repaint 2')->assertSee('$40')
        ->set('locationId', (string) $other->id)->assertDontSee('Repaint')->assertSee('$0');

    app(RevokeAccess::class)->handle($viewer->accessGrants()->where('role', Role::Finance)->sole());
    $this->actingAs($viewer->fresh());
    $page->set('locationId', 'all')->assertForbidden();
});
