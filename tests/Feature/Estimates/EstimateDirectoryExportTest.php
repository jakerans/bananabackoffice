<?php

use App\Enums\Role;
use App\Models\Estimate;
use App\Models\EstimateArea;
use App\Models\EstimateLineItem;
use App\Models\EstimateOption;
use App\Models\EstimateSurface;
use App\Models\Location;
use App\Models\Project;
use App\Models\Proposal;
use App\Models\User;
use App\Support\Pricing\EstimateDirectoryExport;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

test('the selected CSV protects text cells and separates materials once for the whole line', function () {
    $location = Location::factory()->create();
    $lead = bookableLead($location, attributes: ['inquiry_name' => '  =SUM(1,2)', 'inquiry_business_name' => '+Example, "company"']);
    $estimate = Estimate::factory()->create([
        'location_id' => $location->id, 'lead_id' => $lead->id, 'created_by_name' => '@Example',
        'created_at' => '2026-05-19 17:00:00', 'internal_notes' => 'Excluded staff note',
    ]);
    $option = EstimateOption::factory()->create(['estimate_id' => $estimate->id, 'total_cents' => 39900]);
    EstimateLineItem::factory()->create([
        'estimate_option_id' => $option->id, 'price_cents' => 19600, 'hours' => '1',
        'materials' => [
            ['paint_product_id' => 1, 'name' => 'Paint', 'quantity' => '0.5', 'unit_price_cents' => 18700],
            ['paint_product_id' => 2, 'name' => 'Primer', 'quantity' => '0.5', 'unit_price_cents' => 21900],
        ],
    ]);
    EstimateLineItem::factory()->create(['estimate_option_id' => $option->id, 'scope_status' => 'optional']);

    $response = app(EstimateDirectoryExport::class)->download([
        ['estimate' => $estimate, 'value' => 39900, 'state' => 'viewed'],
    ], true);
    $csv = TestResponse::fromBaseResponse($response)->streamedContent();
    [$headers, $values] = array_map(fn (string $line) => str_getcsv($line, escape: ''), explode("\n", trim($csv)));

    expect($headers)->toHaveCount(58);
    expect(array_combine($headers, $values))->toMatchArray([
        'Status' => 'Viewed', 'Creation Date' => '05/19/2026', 'Std Creation Date' => '2026-05-19',
        'Client' => "'  =SUM(1,2)", 'Company' => "'+Example, \"company\"", 'Estimator' => "'@Example",
        'Type' => 'Interior', 'Total (Hours)' => '1', 'Labor ($)' => '196', 'Materials ($)' => '203',
        'After Tax ($)' => '399', 'Sales Rate ($/hr)' => '399', 'Added Options Total ($)' => '0',
        'Acceptance Date' => '', 'Balance Due ($)' => '', 'Integration Source ID' => '',
    ]);
    expect($csv)->not->toContain('Excluded staff note');
});

test('directory columns follow the sold scope and only expose project amounts to project viewers', function () {
    $location = Location::factory()->create();
    $lead = bookableLead($location);
    $estimate = Estimate::factory()->create(['lead_id' => $lead->id, 'location_id' => $location->id]);
    $option = EstimateOption::factory()->create(['estimate_id' => $estimate->id, 'total_cents' => 17500]);
    EstimateLineItem::factory()->create(['estimate_option_id' => $option->id, 'price_cents' => 7500, 'scope_status' => 'added']);
    $room = EstimateArea::factory()->create(['estimate_option_id' => $option->id, 'width' => 8, 'length' => 8, 'height' => 8]);
    EstimateSurface::factory()->create(['estimate_area_id' => $room->id, 'paint' => null]);
    EstimateOption::factory()->create(['estimate_id' => $estimate->id, 'total_cents' => 90000]);
    $proposal = Proposal::factory()->forLead($lead)->create([
        'estimate_id' => $estimate->id, 'estimate_option_id' => $option->id, 'result' => 'sold',
        'sold_cents' => 17500, 'result_at' => now(),
    ]);
    $job = Project::factory()->forProposal($proposal)->create(['sold_cents' => 17500]);
    $invoice = $job->invoices()->forceCreate(['kind' => 'final', 'number' => 'SAMPLE', 'amount_cents' => 17500, 'sent_on' => '2026-01-03']);
    $job->payments()->forceCreate(['project_invoice_id' => $invoice->id, 'amount_cents' => 5000, 'method' => 'card', 'received_on' => '2026-01-04']);
    $job->payments()->forceCreate(['project_invoice_id' => $invoice->id, 'amount_cents' => 2500, 'method' => 'cash', 'needs_approval' => true, 'received_on' => '2026-01-05']);

    $job->changeOrders()->forceCreate(['number' => 1, 'description' => 'Additional trim', 'status' => 'signed', 'price_change_cents' => 3000]);
    $job->changeOrders()->forceCreate(['number' => 2, 'description' => 'Additional doors', 'status' => 'draft', 'price_change_cents' => 9000]);
    $job->balanceAdjustments()->forceCreate(['kind' => 'credit', 'reason' => 'Courtesy credit', 'amount_cents' => 500, 'status' => 'approved']);

    $estimate->load(EstimateDirectoryExport::RELATIONS);
    $this->actingAs(User::factory()->withRoleAt(Role::LocationManager, $location)->create());
    expect(EstimateDirectoryExport::columns($estimate))->toMatchArray([
        'job' => '#'.$job->id, 'balance' => '$120.00', 'paid' => '$50.00', 'additional' => '$30.00', 'hours' => '2', 'added' => '$75.00',
    ]);

    Livewire::test('pages::leads.estimates')->set('status', 'invoiced')
        ->assertSeeHtml('data-test="estimate-'.$estimate->id.'"');

    $response = app(EstimateDirectoryExport::class)->download([
        ['estimate' => $estimate, 'state' => 'accepted', 'value' => 17500],
    ], false);
    $csv = TestResponse::fromBaseResponse($response)->streamedContent();
    [$headers, $values] = array_map(fn (string $line) => str_getcsv($line, escape: ''), explode("\n", trim($csv)));

    expect(array_combine($headers, $values))->toMatchArray([
        'Added Options Total ($)' => '75', 'Additional Work Total ($)' => '30', 'Total Dimensions sqft Walls' => '256',
        'Amount Paid ($)' => '50', 'Balance Due ($)' => '120', 'Child Invoice Numbers' => 'SAMPLE',
    ]);

    $invoice->forceFill(['voided_at' => now()])->save();
    Livewire::test('pages::leads.estimates')->set('status', 'invoiced')->assertSee('No estimates found.');
    $this->actingAs(User::factory()->withRoleAt(Role::CallCenterAgent, $location)->create());
    expect(EstimateDirectoryExport::columns($estimate))->toMatchArray([
        'job' => '', 'balance' => '', 'paid' => '', 'additional' => '',
    ]);
});
