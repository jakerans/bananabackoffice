<?php

use App\Actions\ContactCenter\PainterDays;
use App\Actions\Subcontractors\RecordCompliance;
use App\Enums\Role;
use App\Enums\SubcontractorStanding;
use App\Models\ComplianceRequirement;
use App\Models\Location;
use App\Models\PainterDay;
use App\Models\PainterDayBooking;
use App\Models\ProjectSize;
use App\Models\Subcontractor;
use App\Models\User;
use Database\Seeders\TerritorySeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-10-07 16:00:00');
    $this->office = Location::factory()->create(['name' => 'Four Corners, NM', 'painter_day_price_cents' => 80000]);
    $this->seed(TerritorySeeder::class);
    $this->gm = User::factory()->withRoleAt(Role::LocationManager, $this->office)->create();
    $this->setter = User::factory()->withRoleAt(Role::CallCenterAgent, $this->office)->create();
    $this->area = $this->office->territories()->where('name', 'Santa Fe')->sole();
    $this->painter = Subcontractor::factory()->at($this->office)->standing(SubcontractorStanding::Active)->create();
    foreach (ComplianceRequirement::query()->active()->get() as $requirement) {
        app(RecordCompliance::class)->handle($this->painter, $requirement->id, '2026-10-01', $requirement->expires ? '2027-09-30' : null, false, null, $this->gm);
    }
    $this->lead = bookableLead($this->office, $this->setter, ['project_size_id' => ProjectSize::forKey(ProjectSize::SMALL)->id, 'quickbooks_customer_id' => '27']);
    $this->lead->property->forceFill(['address_postal_code' => $this->area->postalCodes()->first()->postal_code])->save();
    $this->lead->contact->forceFill(['phone' => '5055550100', 'email' => 'person@example.test'])->save();
    $this->days = app(PainterDays::class);
    $this->date = now()->addDays(3)->toDateString();
});

test('an incomplete inquiry can save a job address and size inline only while held', function () {
    $lead = dueLead($this->office);
    $hold = nextLead($this->setter)->cadence;
    $zip = $this->area->postalCodes()->first()->postal_code;
    $page = Livewire::actingAs($this->setter)->test('pages::marketing.coverage-check', ['lead' => $lead, 'holdToken' => $hold->hold_token])
        ->set('zip', $zip)->assertSee('Santa Fe')->set('street', '123 Example St')->set('city', 'Santa Fe')->set('state', 'NM')
        ->set('sizeId', ProjectSize::forKey(ProjectSize::SMALL)->id)->set('serviceId', $lead->primaryService()->id)
        ->call('saveJob')->assertHasNoErrors()->assertDispatched('qualification-saved.'.$lead->id);
    expect($lead->refresh()->address_postal_code)->toBe($zip)->and($lead->projectSize->key)->toBe(ProjectSize::SMALL);
    $page->set('linking', true)->assertSeeLivewire('pages::leads.customer');
    $this->travel(6)->minutes();
    $page->call('saveJob')->assertHasErrors('stale');
});

function painterHold($test)
{
    $test->days->publish($test->gm, $test->office->id, $test->area->id, $test->painter->id, $test->date);
    enterQueue($test->lead);
    $test->claim = nextLead($test->setter)->cadence;

    return Livewire::actingAs($test->setter)->test('pages::marketing.painter-checkout', ['lead' => $test->lead, 'holdToken' => $test->claim->hold_token])
        ->set('path', 'day')->assertSee('Hold for 5 minutes')->set('dayId', PainterDay::sole()->id)
        ->set('paint', 'owner')->set('priorities', 'Bedroom first')->set('accepted', true)->call('hold')->assertHasNoErrors()
        ->assertSee('$600.00')->assertSee('Enter card in QuickBooks')->assertSee('Text secure payment link');
}

function painterPayments($test, bool $paid = true, bool $proof = true): void
{
    connectQuickBooksFor($test->office, '1234')->forceFill(['deposit_item_id' => '29'])->save();
    config(['services.painter_sms' => ['enabled' => true, 'account' => 'AC'.str_repeat('1', 32), 'key' => 'SK'.str_repeat('2', 32),
        'secret' => 'test', 'senders' => [$test->office->id => '+15055550101']]]);
    $invoice = ['Id' => '34', 'DocNumber' => '101', 'CustomerRef' => ['value' => '27'], 'TotalAmt' => 600, 'Balance' => $paid ? 0 : 600,
        'AllowOnlineCreditCardPayment' => true, 'InvoiceLink' => 'https://connect.intuit.com/pay/example',
        'LinkedTxn' => $paid ? [['TxnId' => '52', 'TxnType' => 'Payment']] : []];
    Http::fake([
        '*/invoice/34*' => Http::response(['Invoice' => $invoice]),
        '*/invoice?*' => Http::response(['Invoice' => $invoice]),
        '*/payment/52*' => Http::response(['Payment' => ['Id' => '52', 'CustomerRef' => ['value' => '27'], 'TotalAmt' => 600,
            'CreditCardPayment' => ['CreditChargeResponse' => ['CCTransId' => $proof ? 'receipt-1' : null]],
            'Line' => [['Amount' => 600, 'LinkedTxn' => [['TxnId' => '34', 'TxnType' => 'Invoice']]]]]]),
        'api.twilio.com/*' => Http::response(['sid' => 'SM123', 'status' => 'queued'], 201),
    ]);
}

test('only authorized managers control location pricing and availability across territories', function () {
    $this->actingAs($this->gm)->get(route('settings.painter-days', $this->office))->assertOk();
    $page = Livewire::actingAs($this->gm)->test('pages::settings.painter-days', ['location' => $this->office])
        ->set('area', $this->area->id)->set('painter', $this->painter->id)->set('date', $this->date)
        ->call('publish')->assertHasNoErrors()->assertSee('Open');
    $page->set('area', $this->office->territories()->whereKeyNot($this->area)->first()->id)
        ->set('date', $this->date)->call('publish')->assertHasErrors('schedule');
    $page->call('withdraw', PainterDay::sole()->id)->assertHasNoErrors()->call('savePrice')->assertForbidden();
    Livewire::actingAs(User::factory()->withRoleEverywhere(Role::Owner)->create())->test('pages::settings.painter-days', ['location' => $this->office])
        ->set('price', '749.95')->set('minutes', 7)->call('savePrice')->assertHasNoErrors();
    expect($this->office->refresh()->painter_day_price_cents)->toBe(74995)->and($this->office->painter_hold_minutes)->toBe(7);
    $this->actingAs($this->setter)->get(route('settings.painter-days', $this->office))->assertForbidden();
});

test('holds require accepted terms and eligible scope and block conflicting bookings until expiry', function () {
    painterHold($this);
    $day = PainterDay::sole();
    expect($day->occupied())->toBeTrue()->and($this->days->openings($this->lead))->toBeEmpty();
    $terms = $this->days->terms($this->lead);
    $attempt = fn (bool $accepted) => $this->days->hold($this->setter, $this->lead->id, $day->id, $terms, 'Trim', 'owner', $accepted);
    expect(fn () => $attempt(true))->toThrow(ValidationException::class);
    $this->travel(6)->minutes();
    expect($day->occupied())->toBeFalse();
    expect(fn () => $attempt(false))->toThrow(ValidationException::class);
    $this->area->forceFill(['large_only' => true])->save();
    expect(fn () => $attempt(true))->toThrow(ValidationException::class);
});

test('manual entry requires a private call and receipt evidence before confirming', function (bool $proof, bool $late) {
    $page = painterHold($this);
    painterPayments($this, true, $proof);
    $page->set('method', 'manual')->set('consent', true)->call('requestDeposit')->assertHasErrors('checkout');
    Http::assertNothingSent();
    $page->set('privateCall', true)->call('requestDeposit')->assertHasNoErrors()->assertSee('Open QuickBooks invoices');
    if ($late) {
        $this->travel(6)->minutes();
    }
    $page->call('verify');
    $booking = PainterDayBooking::sole();
    expect($this->claim->refresh()->isInQueue())->toBe(! $proof || $late);
    expect((bool) $booking->confirmed_at)->toBe($proof && ! $late)->and((bool) $booking->review_at)->toBe($proof && $late);
    if ($proof) {
        $page->call('verify')->assertHasNoErrors();
    } else {
        $page->assertHasErrors('checkout');
    }
})->with([[true, false], [false, false], [true, true]]);

test('one consented text uses the QuickBooks link and never counts as a deposit', function () {
    $page = painterHold($this);
    painterPayments($this, false);
    $page->set('method', 'sms')->call('requestDeposit')->assertHasErrors('checkout');
    Http::assertNothingSent();
    $page->set('consent', true)->call('requestDeposit')->assertHasNoErrors()->assertSee('Twilio accepted');
    $page->call('requestDeposit')->assertHasErrors('checkout');
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'api.twilio.com') && $r['To'] === '+15055550100' && str_contains($r['Body'], 'https://connect.intuit.com/pay/example'));
    Http::assertSentCount(3);
    expect(PainterDayBooking::sole()->confirmed_at)->toBeNull();
});
