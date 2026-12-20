<?php

use App\Actions\Agreements\SignAgreement;
use App\Actions\Estimates\SaveEstimateOption;
use App\Actions\Proposals\PresentProposalAgain;
use App\Actions\Proposals\RecordProposalResult;
use App\Actions\QuickBooks\SyncEstimateToQuickBooks;
use App\Enums\Role;
use App\Models\AgreementWording;
use App\Models\AuditEvent;
use App\Models\Location;
use App\Models\Objection;
use App\Models\Proposal;
use App\Models\SalesLossReason;
use App\Models\User;
use App\Support\Proposals\ProposalValidity;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->travelTo('2026-10-07 14:00:00');
    $location = Location::factory()->create();
    $manager = User::factory()->withRoleAt(Role::LocationManager, $location)->create();
    $this->rep = User::factory()->withRoleAt(Role::SalesConsultant, $location)->create();
    $this->lead = bookableLead($location);
    bookAppointment($this->lead, $this->rep, $manager);
    $this->travelTo('2026-10-08 19:00:00');
    $this->visit = runAppointment($this->lead->fresh(), $this->rep);
    $this->lead->refresh();
    $this->migration = require database_path('migrations/2026_12_20_210601_archive_legacy_open_estimates.php');
});

test('the cutover archives old open work without deleting its history or hiding sold, signed, lost or new estimates', function () {
    $draft = estimateFor($this->lead, $this->rep);
    $pending = estimateFor($this->lead, $this->rep);
    $proposal = presentEstimate($pending, $this->rep);
    $lost = estimateFor($this->lead, $this->rep);
    app(RecordProposalResult::class)->handle($this->lead->fresh(), presentEstimate($lost, $this->rep), 'lost', [
        'lossReasonId' => SalesLossReason::query()->where('name', 'Price')->sole()->id,
        'objectionId' => Objection::query()->where('name', 'Wants to think it over')->sole()->id,
    ], $this->rep);
    $sold = estimateFor($this->lead->fresh(), $this->rep);
    AgreementWording::factory()->create();
    $agreement = app(SignAgreement::class)->handle($this->lead->fresh(), $sold, $sold->options()->sole(), 'Pat Customer', true, [array_fill(0, 12, [0.5, 0.5])], $this->rep);
    $audit = AuditEvent::query()->count();

    $this->migration->archiveExisting();

    expect($draft->fresh()->archived_at)->not->toBeNull()
        ->and($pending->fresh()->archived_at)->not->toBeNull()
        ->and($proposal->fresh()->estimate_id)->toBe($pending->id)
        ->and($this->lead->estimates()->pluck('id')->all())->toBe([$sold->id, $lost->id])
        ->and($this->lead->proposals()->pluck('id')->all())->not->toContain($proposal->id)
        ->and($this->visit->proposals()->pluck('proposals.id')->all())->not->toContain($proposal->id)
        ->and(Proposal::query()->counted()->whereKey($proposal->id)->exists())->toBeFalse()
        ->and(ProposalValidity::latestPending($this->lead))->toBeNull()
        ->and($agreement->fresh()->details)->toEqual($agreement->details)
        ->and(AuditEvent::query()->count())->toBe($audit);

    $this->actingAs($this->rep)->get(route('leads.estimate.present', [$this->lead, $pending]))->assertNotFound();
    $this->get(route('leads.estimate.sign', [$this->lead, $pending, $pending->options()->sole()]))->assertNotFound();
    $this->get(route('leads.estimate', [$this->lead, $draft]))->assertNotFound();
    $this->get(route('leads.estimate.present', [$this->lead, $sold]))->assertOk();
});

test('stale forms cannot revive archived estimates and a new estimate starts normally', function () {
    Http::fake();
    $draft = estimateFor($this->lead, $this->rep);
    $pending = estimateFor($this->lead, $this->rep);
    $proposal = presentEstimate($pending, $this->rep);
    $option = $pending->options()->sole();
    AgreementWording::factory()->create();
    $this->migration->archiveExisting();

    expect(fn () => presentEstimate($draft, $this->rep))->toThrow(ValidationException::class, 'This estimate is archived.')
        ->and(fn () => app(PresentProposalAgain::class)->handle($this->lead->fresh(), $proposal, $this->visit->id, $this->rep))->toThrow(ValidationException::class, 'This estimate is archived.')
        ->and(fn () => app(SaveEstimateOption::class)->handle($pending, $option, ['name' => 'Reopened'], $this->rep))->toThrow(AuthorizationException::class)
        ->and(fn () => app(SyncEstimateToQuickBooks::class)->handle($pending, $this->rep))->toThrow(AuthorizationException::class)
        ->and(fn () => app(SignAgreement::class)->handle($this->lead->fresh(), $pending, $option, 'Pat Customer', true, [array_fill(0, 12, [0.5, 0.5])], $this->rep))->toThrow(ValidationException::class, 'This estimate is archived.')
        ->and(fn () => app(RecordProposalResult::class)->handle($this->lead->fresh(), $proposal, 'sold', ['optionId' => $option->id], $this->rep))->toThrow(ValidationException::class, 'This estimate is archived.')
        ->and($proposal->fresh()->project)->toBeNull();

    Http::assertNothingSent();
    $new = estimateFor($this->lead->fresh(), $this->rep);
    expect($this->lead->estimates()->sole()->id)->toBe($new->id)
        ->and(presentEstimate($new, $this->rep)->estimate_id)->toBe($new->id);
});
