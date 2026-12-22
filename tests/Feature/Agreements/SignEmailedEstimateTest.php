<?php

use App\Actions\Agreements\SignEmailedEstimate;
use App\Actions\Estimates\EmailEstimate;
use App\Actions\Estimates\SaveEstimateLineItem;
use App\Actions\Proposals\RecordProposalResult;
use App\Enums\AgreementEmailOutcome;
use App\Enums\AppointmentState;
use App\Enums\ProposalResult;
use App\Enums\Role;
use App\Models\Agreement;
use App\Models\AgreementWording;
use App\Models\EstimateEmail;
use App\Models\Location;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    Mail::fake();
    Http::fake();
    $this->travelTo('2026-10-07 14:00:00');
    $location = Location::factory()->create();
    $manager = User::factory()->withRoleAt(Role::LocationManager, $location)->create();
    $rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $lead = bookableLead($location);
    $this->visit = bookAppointment($lead, $rep, $manager)->appointment;
    $lead->refresh()->forceFill(['inquiry_email' => 'homeowner@example.org'])->save();
    $estimate = estimateFor($lead, $rep, ['Living room' => '1009']);
    $this->doors = app(SaveEstimateLineItem::class)->handle($estimate, $estimate->options->sole(), null, [
        'name' => 'Doors', 'pricing' => 'price', 'price' => '290', 'scope_status' => 'optional',
    ], $rep);
    AgreementWording::factory()->create();

    $this->travelTo('2026-10-08 19:30:00');
    $this->rep = $rep;
    $this->lead = $lead;
    $this->estimate = $estimate;
    $this->sendQuote = function () use ($estimate, $rep, $lead): EstimateEmail {
        $estimate->refresh();

        return EstimateEmail::factory()->create([
            'sent_by' => $rep->id, 'estimate_id' => $estimate->id,
            'to_address' => $lead->inquiry_email, 'outcome' => AgreementEmailOutcome::Sent,
            'version' => EmailEstimate::version($estimate, $estimate->options->sole()->setRelation('estimate', $estimate)),
        ]);
    };
    $this->choices = [$this->doors->scopeKey()];
    $this->accept = fn (EstimateEmail $delivery): Agreement => app(SignEmailedEstimate::class)->handle(
        $delivery, $this->choices, 'Pat Customer', true, [array_map(fn (int $step): array => [$step / 10, 0.5], range(0, 9))],
        '127.0.0.1', 'Test browser', 129900,
    );
});

test('the amount shown at signature must match the final selected work or the whole sale rolls back', function () {
    runAppointment($this->lead, $this->rep);
    $delivery = ($this->sendQuote)();
    expect(fn () => app(SignEmailedEstimate::class)->handle(
        $delivery, $this->choices, 'Pat Customer', true, [], null, null, 129899, typed: true,
    ))->toThrow(ValidationException::class, 'The total has changed.');
    expect($this->doors->refresh()->scope_status)->toBe('optional')
        ->and($this->estimate->fresh()->options->sole()->total_cents)->toBe(100900)
        ->and(Agreement::count())->toBe(0)
        ->and(Project::count())->toBe(0);
});

test('a guest can sign the selected work once after the original visit', function (bool $pending) {
    runAppointment($this->lead, $this->rep);
    if ($pending) {
        presentEstimate($this->estimate, $this->rep, [$this->visit->id]);
    }
    $delivery = ($this->sendQuote)();
    $this->travel(1)->days();
    expect(SignEmailedEstimate::eligible($delivery, $this->choices))->toBeTrue()
        ->and($this->doors->fresh()->scope_status)->toBe('optional');
    $agreement = ($this->accept)($delivery);
    $this->assertGuest();
    expect($agreement->signed_by)->toBe($this->rep->id)
        ->and($agreement->signed_ip)->toBe('127.0.0.1')
        ->and($agreement->appointment_id)->toBe($this->visit->id)
        ->and($agreement->total_cents)->toBe(129900)
        ->and($this->doors->fresh()->scope_status)->toBe('added')
        ->and($this->estimate->fresh()->proposal->result)->toBe(ProposalResult::Sold)
        ->and(Project::sole()->proposal_id)->toBe($agreement->proposal_id)
        ->and(SignEmailedEstimate::eligible($delivery, $this->choices))->toBeFalse()
        ->and(fn () => ($this->accept)($delivery))->toThrow(HttpException::class)
        ->and(Agreement::count())->toBe(1);
})->with([false, true]);

test('opening and signing an email cannot close out a booked visit', function () {
    $delivery = ($this->sendQuote)();
    expect(SignEmailedEstimate::eligible($delivery, $this->choices))->toBeFalse()
        ->and(fn () => ($this->accept)($delivery))->toThrow(ValidationException::class)
        ->and($this->visit->fresh()->state)->toBe(AppointmentState::Booked)
        ->and($this->doors->fresh()->scope_status)->toBe('optional')
        ->and($this->estimate->fresh()->proposal)->toBeNull();
    Mail::assertNothingSent();
    Http::assertNothingSent();
});

test('a stale delivery or unknown extra cannot change the quote', function () {
    runAppointment($this->lead, $this->rep);
    $delivery = ($this->sendQuote)();
    $this->choices[] = 'missing';
    expect(fn () => ($this->accept)($delivery))->toThrow(ValidationException::class);
    $this->choices = [$this->doors->scopeKey()];
    $this->doors->forceFill(['name' => 'Door frames'])->save();
    expect(fn () => ($this->accept)($delivery))->toThrow(HttpException::class)
        ->and($this->doors->fresh()->scope_status)->toBe('optional')
        ->and(Agreement::count())->toBe(0);
    Mail::assertNothingSent();
    Http::assertNothingSent();
});

test('online signing never requests new tax figures for changed work', function () {
    connectQuickBooksFor($this->lead->location, '12345');
    runAppointment($this->lead, $this->rep);
    $delivery = ($this->sendQuote)();
    expect(SignEmailedEstimate::eligible($delivery, []))->toBeFalse();
    $this->estimate->forceFill(['quickbooks_tax_at' => now()])->save();
    $this->estimate->options->sole()->forceFill(['quickbooks_synced_at' => now()])->save();
    expect(SignEmailedEstimate::eligible($delivery, []))->toBeTrue()
        ->and(SignEmailedEstimate::eligible($delivery, $this->choices))->toBeFalse()
        ->and(fn () => ($this->accept)($delivery))->toThrow(ValidationException::class)
        ->and($this->doors->fresh()->scope_status)->toBe('optional')
        ->and(Agreement::count())->toBe(0);
    Http::assertNothingSent();
    Mail::assertNothingSent();
});

test('a failed sale rolls back the extra and presentation without contacting external services', function () {
    runAppointment($this->lead, $this->rep);
    $delivery = ($this->sendQuote)();
    $this->mock(RecordProposalResult::class)->shouldReceive('apply')->once()->andReturnUsing(function (): never {
        expect($this->doors->fresh()->scope_status)->toBe('added')
            ->and($this->estimate->fresh()->proposal->price_cents)->toBe(129900);

        throw ValidationException::withMessages(['signature' => 'Sale refused']);
    });

    expect(fn () => ($this->accept)($delivery))->toThrow(ValidationException::class, 'Sale refused')
        ->and($this->doors->fresh()->scope_status)->toBe('optional')
        ->and($this->estimate->fresh()->proposal)->toBeNull()
        ->and(Agreement::count())->toBe(0);
    Mail::assertNothingSent();
    Http::assertNothingSent();
});

test('revoking the sender after preview stops the guest from signing', function () {
    runAppointment($this->lead, $this->rep);
    $delivery = ($this->sendQuote)();
    expect(SignEmailedEstimate::eligible($delivery, $this->choices))->toBeTrue();
    $this->rep->forceFill(['is_active' => false])->save();
    expect(SignEmailedEstimate::eligible($delivery, $this->choices))->toBeFalse()
        ->and(fn () => ($this->accept)($delivery))->toThrow(HttpException::class)
        ->and(Agreement::count())->toBe(0);
    Mail::assertNothingSent();
    Http::assertNothingSent();
});
