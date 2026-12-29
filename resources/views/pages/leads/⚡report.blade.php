<?php

use App\Actions\Proposals\RecordNoDemoReason;
use App\Actions\Proposals\SubmitAfterActionReport;
use App\Enums\AppointmentState;
use App\Enums\LeadStatus;
use App\Enums\ProposalResult;
use App\Models\Agreement;
use App\Models\Appointment;
use App\Models\Estimate;
use App\Models\Lead;
use App\Models\Objection;
use App\Models\Proposal;
use App\Models\SalesLossReason;
use App\Support\Agreements\AgreementDetails;
use App\Support\Money;
use App\Support\Sales\VisitContext;
use App\Support\Sales\VisitReportDraft;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The after-action report (product-architecture.md, 5.6;
 * docs/slice-7-appointment-results-plan.md, step 7c): one short form for an
 * appointment whose time has come, made to be filled in on a phone straight
 * after it. It asks only what the answers so far make necessary.
 *
 * What was presented is ticked from the Lead's estimates (step 31e;
 * decision 207); nothing is typed in by hand. It does what the buttons on the
 * Lead page do, through the same rules, and is saved whole or not at all. For
 * the salesperson whose appointment it is, or a manager.
 */
return new #[Title('After-action report')] class extends Component {
    /** What an estimate in the report starts with. */
    private const array BLANK = ['presented' => false, 'result' => '', 'optionId' => '', 'soldAmount' => '', 'ambassadorTier' => 'none', 'ambassadorDiscount' => '', 'ambassadorItems' => [], 'ambassadorReason' => '', 'lossReasonId' => '', 'lostTo' => '', 'objectionId' => '', 'note' => ''];

    #[Locked]
    public int $leadId;

    #[Locked]
    public int $appointmentId;

    /** "run" or "no_show", once answered. */
    public string $outcome = '';

    /** "yes" or "no", once answered: whether anything was presented. */
    public string $presented = '';

    /** Why nothing was presented, when the answer is "no" (decision 133). */
    public string $noDemoReason = '';

    /** @var array<int, array<string, mixed>> The Lead's estimates not presented before, by ID. */
    public array $estimates = [];

    /** @var array<int, array<string, mixed>> The Lead's estimates from earlier visits that are still pending, by proposal ID. */
    public array $existing = [];

    public string $note = '';

    #[Locked]
    public int $draftRevision = 0;

    #[Locked]
    public bool $hasReturnEstimate = false;

    public bool $bookReturn = false;

    /** The Lead's lifecycle revision when the report was opened, so it refuses a Lead that has changed since. */
    #[Locked]
    public int $knownLifecycleVersion = 0;

    private bool $savedDraftThisRequest = false;

    public function mount(Lead $lead, Appointment $appointment): void
    {
        VisitContext::assertVisit($lead, $appointment->id);

        $this->authorize('closeOutAppointment', [$lead, $appointment]);

        $this->leadId = $lead->id;
        $this->appointmentId = $appointment->id;
        $this->knownLifecycleVersion = (int) $lead->lifecycle_version;

        $returnedEstimate = null;
        if (request()->has('estimate')) {
            $estimateId = filter_var(request()->query('estimate'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            abort_if($estimateId === false, 404);
            $returnedEstimate = $lead->estimates()->findOrFail($estimateId);
            abort_unless(VisitContext::estimateVisit($lead, $returnedEstimate, $appointment->id) === $appointment->id, 404);
        }

        // Already answered, or not yet started: there is nothing to report here.
        if (! $this->waiting) {
            if ($lead->account !== null && Auth::user()->can('viewJourney', $lead->account)) {
                $this->redirectRoute('customers.journey', ['account' => $lead->account, 'lead' => $lead, 'stage' => 'appointment', 'appointment' => $appointment], navigate: true);
            } else {
                $this->redirectRoute('leads.show', $lead, navigate: true);
            }

            return;
        }

        // Marked run when the customer signed: what happened is already known (slice 33, step 33b).
        if ($this->rest) {
            $this->outcome = AppointmentState::Run->value;
            $this->presented = 'yes';
        }

        foreach ($this->newEstimates as $estimate) {
            $this->estimates[$estimate->id] = self::BLANK;
        }

        foreach ($this->earlierProposals as $proposal) {
            $this->existing[$proposal->id] = [...self::BLANK, 'followUpOn' => $proposal->follow_up_on?->toDateString() ?? ''];
        }

        $draft = VisitReportDraft::read($appointment, Auth::user());
        if ($draft !== null) {
            $this->draftRevision = $draft['revision'];
            $answers = $draft['answers'];
            $this->note = $answers['note'];
            $this->noDemoReason = $answers['noDemoReason'];
            $this->bookReturn = $answers['bookReturn'] ?? false;
            if (! $this->rest) {
                $this->outcome = $answers['outcome'];
                $this->presented = $answers['presented'];
            }
            $this->estimates = array_replace($this->estimates, array_intersect_key($answers['estimates'], $this->estimates));
            $this->existing = array_replace($this->existing, array_intersect_key($answers['existing'], $this->existing));
        }

        if ($returnedEstimate !== null) {
            $estimateId = $returnedEstimate->id;
            $proposal = $this->earlierProposals->firstWhere('estimate_id', $estimateId);
            if (isset($this->estimates[$estimateId]) || $proposal !== null) {
                $this->outcome = AppointmentState::Run->value;
                $this->presented = 'yes';
                $this->hasReturnEstimate = true;
                if ($proposal === null) {
                    $this->estimates[$estimateId]['presented'] = true;
                } else {
                    $this->existing[$proposal->id]['presented'] = true;
                }
            }
        }
    }

    public function hydrate(): void
    {
        $this->authorize('closeOutAppointment', [$this->lead, $this->appointment]);
    }

    public function updated(): void
    {
        $this->resetValidation();
        $this->saveDraft();
    }

    private function saveDraft(): void
    {
        // Livewire applies every input in the request before calling updated once per field.
        if ($this->savedDraftThisRequest) {
            return;
        }

        $this->draftRevision = VisitReportDraft::save($this->appointment, Auth::user(), $this->draftRevision, $this->only(['outcome', 'presented', 'noDemoReason', 'estimates', 'existing', 'note', 'bookReturn']));
        $this->savedDraftThisRequest = true;
    }

    public function leave(bool $toEstimate = false): void
    {
        if ($this->getErrorBag()->has('draft')) {
            return;
        }

        if ($this->hasReturnEstimate && ! $this->savedDraftThisRequest) {
            $this->saveDraft();
        }

        $this->redirect($this->exitUrl($toEstimate), navigate: true);
    }

    private function exitUrl(bool $toEstimate = false): string
    {
        $lead = $this->lead;
        if ($lead->account === null || Auth::user()->cannot('viewJourney', $lead->account)) {
            return route('leads.show', $lead);
        }

        return route('customers.journey', ['account' => $lead->account_id, 'lead' => $lead->id, 'stage' => $toEstimate ? 'estimate' : 'appointment', 'appointment' => $this->appointmentId]).($toEstimate ? '#estimates' : '');
    }

    #[Computed]
    public function lead(): Lead
    {
        return Lead::query()->with(['location', 'account', 'property'])->findOrFail($this->leadId);
    }

    #[Computed]
    public function appointment(): Appointment
    {
        return $this->lead->appointments()->where('account_id', $this->lead->account_id)->where('location_id', $this->lead->location_id)->findOrFail($this->appointmentId);
    }

    /**
     * Whether the appointment is still waiting for its answer.
     */
    #[Computed]
    public function waiting(): bool
    {
        return VisitContext::reportIsDue($this->lead, $this->appointment);
    }

    /**
     * Whether the customer signed at the appointment, so it was marked run
     * then, and only the rest of the report is still due (slice 33, step 33b;
     * decision 211, question 1).
     */
    #[Computed]
    public function rest(): bool
    {
        return $this->appointment->rest_of_report_due && $this->appointment->state === AppointmentState::Run;
    }

    /**
     * The agreements signed at this appointment.
     *
     * @return Collection<int, Agreement>
     */
    #[Computed]
    public function signedHere(): Collection
    {
        return Agreement::query()->where('appointment_id', $this->appointmentId)->whereNull('voided_at')->oldest('signed_at')->get();
    }

    /**
     * The Lead's estimates that have not been presented yet, oldest first.
     *
     * @return Collection<int, Estimate>
     */
    #[Computed]
    public function newEstimates(): Collection
    {
        return $this->lead->estimates()->with('options')->whereDoesntHave('proposal')->where('location_id', $this->appointment->location_id)
            ->where(fn ($query) => $query->whereNull('appointment_id')->orWhere('appointment_id', $this->appointmentId))->oldest('id')->get();
    }

    /**
     * The Lead's estimates from earlier visits that are still pending, and
     * any proposal recorded by hand before step 31e.
     *
     * @return Collection<int, Proposal>
     */
    #[Computed]
    public function earlierProposals(): Collection
    {
        return $this->lead->proposals()->with('estimate.options')->pendingFromEarlierVisit($this->appointment)->get();
    }

    /**
     * @return Collection<int, SalesLossReason>
     */
    #[Computed]
    public function lossReasons(): Collection
    {
        return SalesLossReason::query()->active()->ordered()->get();
    }

    /**
     * @return Collection<int, Objection>
     */
    #[Computed]
    public function objections(): Collection
    {
        return Objection::query()->active()->ordered()->get();
    }

    /**
     * Save the report. The action checks everything again on the Lead as it
     * is at that moment, and saves all of it or none.
     */
    public function submit(SubmitAfterActionReport $submitAfterActionReport): void
    {
        $this->authorize('closeOutAppointment', [$this->lead, $this->appointment]);
        $this->resetValidation();

        $submitAfterActionReport->handle($this->lead, $this->appointment, [
            'outcome' => $this->outcome,
            'note' => $this->note,
            'presented' => $this->presented,
            'noDemoReason' => $this->noDemoReason,
            'estimates' => $this->estimates,
            'existing' => $this->existing,
        ], Auth::user(), $this->knownLifecycleVersion, $this->draftRevision);

        $lead = $this->lead->fresh();

        Flux::toast(variant: 'success', text: match (true) {
            $this->rest => __('Report saved.'),
            $this->outcome !== AppointmentState::Run->value => __('Report saved: no-show. The lead stays with its salesperson to be booked again.'),
            $lead->status === LeadStatus::Sold => __('Report saved. The lead now shows Sold.'),
            $this->presented === 'no' => __('Report saved: run, nothing presented.'),
            default => __('Report saved.'),
        });

        if ($lead->account === null || Auth::user()->cannot('view', $lead->account)) {
            $this->redirectRoute('leads.show', $lead, navigate: true);

            return;
        }

        $projects = $lead->projects()->standing()
            ->whereIn('proposal_id', $this->appointment->proposals()->select('proposals.id')->reorder())
            ->pluck('id');

        $booking = $this->bookReturn && $this->presented === 'yes' && $lead->status === LeadStatus::AppointmentRun
            && $projects->isEmpty() && Auth::user()->can('bookAppointment', $lead);
        if ($booking) {
            session()->flash('return_booking_after_report.'.$this->appointmentId, true);
        }

        $destination = route('customers.journey', [
            'account' => $lead->account_id,
            'lead' => $lead->id,
            'project' => $projects->count() === 1 ? $projects->first() : null,
            'stage' => match (true) {
                $projects->isNotEmpty() => 'handoff',
                $booking => 'appointment',
                $this->presented === 'yes' => 'estimate',
                default => 'appointment',
            },
        ]);
        $this->redirect($destination.($booking ? '#lead-appointment' : ''), navigate: true);
    }
}; ?>

<section class="mx-auto flex w-full max-w-3xl flex-col gap-6" data-test="after-action-report">
    @php
        $lead = $this->lead;
        $appointment = $this->appointment;
        $startsAt = $appointment->starts_at->copy()->timezone($appointment->timezone);
        $run = $outcome === AppointmentState::Run->value;
        $results = [ProposalResult::Sold->value => __('Sold'), ProposalResult::Pending->value => __('Still pending'), ProposalResult::Lost->value => __('Lost')];
        $range = fn (Estimate $estimate): string => $estimate->options->min('total_cents') === $estimate->options->max('total_cents')
            ? Money::format((int) $estimate->options->max('total_cents'))
            : __(':from to :to', ['from' => Money::format((int) $estimate->options->min('total_cents')), 'to' => Money::format((int) $estimate->options->max('total_cents'))]);
    @endphp

    <div>
        <flux:link :href="$this->exitUrl()" wire:click.prevent="leave" class="text-sm">&larr; {{ $lead->displayName() ?? __('Lead') }}</flux:link>
    </div>

    <div>
        <h1 class="mb-1 font-nav text-2xl font-bold tracking-tight sm:text-3xl">{{ __('After-action report') }}</h1>
        <flux:subheading>{{ $this->rest
            ? __('The sale is recorded. Add any visit notes and save the report to continue to the sales handoff.')
            : __('Your answers are saved as a private draft. Save the report to record the visit outcome.') }}</flux:subheading>
        @if ($hasReturnEstimate)
            <flux:text>{{ __('Confirm which estimate you showed and what the homeowner decided.') }}</flux:text>
        @endif
    </div>

    <div class="flex flex-wrap items-center gap-4 rounded-xl border border-zinc-200 bg-card p-4 shadow-sm sm:p-5" data-test="report-appointment">
        <time datetime="{{ $startsAt->toIso8601String() }}" class="flex size-13 shrink-0 flex-col items-center justify-center rounded-lg bg-banana/25 text-ink">
            <span class="text-xs font-medium uppercase">{{ $startsAt->format('M') }}</span>
            <span class="font-nav text-xl font-semibold leading-6 tabular-nums">{{ $startsAt->format('j') }}</span>
        </time>
        <div class="min-w-48 flex-1">
            <div class="font-semibold text-ink">{{ $lead->account?->display_name ?? $lead->displayName() }}</div>
            <div class="text-ink">{{ $startsAt->format('D, M j, Y') }} &middot; {{ $startsAt->format('g:i A T') }} &middot; {{ $appointment->salesperson_name }}</div>
            @if ($lead->property !== null)
                <div class="text-sm text-zinc-700">{{ $lead->property->summary() }}</div>
            @endif
        </div>
    </div>

    <form wire:submit="submit" class="flex flex-col gap-6">
        <flux:error name="stale" />
        <flux:error name="draft" />

        @if ($this->rest)
            <flux:callout icon="check-circle" color="green" data-test="report-signed">
                <flux:callout.heading>{{ __('Signed at this visit') }}</flux:callout.heading>
                <flux:callout.text>
                    @foreach ($this->signedHere as $signed)
                        <div wire:key="report-signed-{{ $signed->id }}">
                            <p>{{ __(':type estimate: sold for :option, :amount.', ['type' => $signed->details['estimate_type'], 'option' => $signed->details['option']['name'], 'amount' => Money::format($signed->total_cents)]) }}</p>
                            <p>{{ AgreementDetails::depositLine($signed->details) }}</p>
                        </div>
                    @endforeach
                    <span class="mt-1 block">{{ __('Finance checks any required deposit. You can prepare the handoff while payment is pending.') }}</span>
                </flux:callout.text>
            </flux:callout>
        @else
        <div class="flex flex-col gap-2 rounded-xl border border-zinc-200 bg-card p-4 shadow-sm sm:p-5" data-test="report-outcome">
            <flux:radio.group wire:model="outcome" wire:change="$refresh" :label="__('1. What happened?')">
                <flux:radio value="{{ AppointmentState::Run->value }}" :label="__('The appointment was run')" data-test="report-run" />
                <flux:radio value="{{ AppointmentState::NoShow->value }}" :label="__('No-show: the customer was not there')" data-test="report-no-show" />
            </flux:radio.group>
            <flux:error name="closeOutOutcome" />
        </div>
        @endif

        @if ($run && ! $this->rest)
            <div class="flex flex-col gap-2 rounded-xl border border-zinc-200 bg-card p-4 shadow-sm sm:p-5" data-test="report-presented">
                <flux:radio.group wire:model="presented" wire:change="$refresh" :label="__('2. Was anything presented?')">
                    <flux:radio value="yes" :label="__('Yes')" data-test="report-presented-yes" />
                    <flux:radio value="no" :label="__('No, nothing was presented')" data-test="report-presented-no" />
                </flux:radio.group>
                <flux:error name="presented" />

                @if ($presented === 'no')
                    <flux:textarea wire:model="noDemoReason" wire:input.debounce.600ms="$refresh" rows="3" maxlength="{{ RecordNoDemoReason::LENGTH }}" :label="__('Why was nothing presented? (required)')" :description="__('In your own words, for coaching.')" data-test="report-no-demo-reason" />

                    <flux:text class="text-sm">{{ __('The appointment will count as run with nothing presented, whatever the reason. An estimate can still be marked presented later from the lead.') }}</flux:text>
                @endif
            </div>
        @endif

        @if ($run && $presented === 'yes')
            @if ($this->earlierProposals->isNotEmpty())
                <div class="flex flex-col gap-4 rounded-xl border border-zinc-200 bg-card p-4 shadow-sm sm:p-5" data-test="report-existing">
                    <div>
                        <flux:heading size="lg" level="2">{{ __('From an earlier visit') }}</flux:heading>
                        <flux:subheading>{{ __('Tick each one that was presented again today.') }}</flux:subheading>
                    </div>

                    @foreach ($this->earlierProposals as $proposal)
                        <div wire:key="report-existing-{{ $proposal->id }}" class="flex flex-col gap-4 border-t border-zinc-200 pt-4 first:border-t-0 first:pt-0" data-test="report-existing-proposal">
                            <flux:checkbox
                                wire:model="existing.{{ $proposal->id }}.presented" wire:change="$refresh"
                                :label="$proposal->name.', '.$proposal->price()"
                                :description="$proposal->isFromEstimate() ? null : __('Recorded by hand')"
                            />
                            <flux:error name="existing.{{ $proposal->id }}.presented" />

                            @if ($existing[$proposal->id]['presented'] ?? false)
                                <div class="flex flex-col gap-1">
                                    <flux:radio.group wire:model="existing.{{ $proposal->id }}.result" wire:change="$refresh" :label="__('What became of it?')">
                                        @foreach ($results as $value => $label)
                                            <flux:radio :value="$value" :label="$label" wire:key="report-existing-{{ $proposal->id }}-{{ $value }}" />
                                        @endforeach
                                    </flux:radio.group>
                                    <flux:error name="existing.{{ $proposal->id }}.proposalResult" />
                                </div>

                                <x-proposal.result-fields
                                    model="existing.{{ $proposal->id }}"
                                    error-prefix="existing.{{ $proposal->id }}."
                                    :result="$existing[$proposal->id]['result'] ?? ''"
                                    :values="$existing[$proposal->id]"
                                    :reasons="$this->lossReasons"
                                    :objections="$this->objections"
                                    :price="ltrim($proposal->price(), '$')"
                                    :options="$proposal->estimate?->options"
                                />
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif

            @if (! $this->rest || $this->newEstimates->isNotEmpty())
            <div class="flex flex-col gap-4 rounded-xl border border-zinc-200 bg-card p-4 shadow-sm sm:p-5" data-test="report-estimates">
                <div>
                    <flux:heading size="lg" level="2">{{ match (true) { $this->rest => __('Anything else presented?'), $this->earlierProposals->isEmpty() => __('3. Which estimate was presented?'), default => __('New today') } }}</flux:heading>
                    <flux:subheading>{{ $this->rest ? __('Tick any other estimate presented, if there was one, and say what became of it.') : __('Tick each estimate presented, and say what became of it.') }}</flux:subheading>
                </div>

                @forelse ($this->newEstimates as $estimate)
                    <div wire:key="report-estimate-{{ $estimate->id }}" class="flex flex-col gap-4 border-t border-zinc-200 pt-4 first:border-t-0 first:pt-0" data-test="report-estimate">
                        <flux:checkbox
                            wire:model="estimates.{{ $estimate->id }}.presented" wire:change="$refresh"
                            :label="__(':type estimate, :price', ['type' => $estimate->estimate_type->label(), 'price' => $range($estimate)])"
                            :description="$estimate->options->pluck('name')->implode(' · ')"
                            data-test="report-estimate-{{ $estimate->id }}"
                        />
                        <flux:error name="estimates.{{ $estimate->id }}.estimate" />

                        @if ($estimates[$estimate->id]['presented'] ?? false)
                            <div class="flex flex-col gap-1">
                                <flux:radio.group wire:model="estimates.{{ $estimate->id }}.result" wire:change="$refresh" :label="__('What became of it?')">
                                    @foreach ($results as $value => $label)
                                        <flux:radio :value="$value" :label="$label" wire:key="report-estimate-{{ $estimate->id }}-{{ $value }}" data-test="report-estimate-{{ $estimate->id }}-{{ $value }}" />
                                    @endforeach
                                </flux:radio.group>
                                <flux:error name="estimates.{{ $estimate->id }}.proposalResult" />
                            </div>

                            <x-proposal.result-fields
                                model="estimates.{{ $estimate->id }}"
                                error-prefix="estimates.{{ $estimate->id }}."
                                :result="$estimates[$estimate->id]['result'] ?? ''"
                                :values="$estimates[$estimate->id]"
                                :reasons="$this->lossReasons"
                                :objections="$this->objections"
                                :options="$estimate->options"
                            />
                        @endif
                    </div>
                @empty
                    <flux:text class="text-sm" data-test="report-no-estimates">
                        {{ $this->earlierProposals->isEmpty()
                            ? __('There is no estimate to record yet. Your draft will be here when you return.')
                            : __('Nothing new: every estimate on this lead was presented before.') }}
                    </flux:text>
                    @if (! $this->rest && $this->earlierProposals->isEmpty() && $lead->account !== null && Auth::user()->can('viewJourney', $lead->account))
                        <flux:link :href="$this->exitUrl(true)" wire:click.prevent="leave(true)">{{ __('Create the estimate') }}</flux:link>
                    @endif
                @endforelse
            </div>
            @endif
        @endif

        @if ($outcome !== '')
            <div class="flex flex-col gap-2 rounded-xl border border-zinc-200 bg-card p-4 shadow-sm sm:p-5" data-test="report-notes">
                <flux:textarea wire:model="note" wire:input.debounce.600ms="$refresh" rows="3" :label="__('Short notes (optional)')" data-test="report-note" />

                @if ($run && $presented === 'yes' && $lead->status !== LeadStatus::Sold && ! collect([...$estimates, ...$existing])->contains(fn (array $row): bool => ($row['presented'] ?? false) && ($row['result'] ?? '') === 'sold'))
                    @can('bookAppointment', $lead)
                        <flux:checkbox wire:model="bookReturn" wire:change="$refresh" :label="__('Book a return visit after saving this report')" />
                    @endcan
                @endif
            </div>

            <div class="flex flex-wrap justify-end gap-2">
                <flux:button type="button" wire:click="leave" variant="ghost">{{ __('Leave visit report') }}</flux:button>
                <flux:button type="submit" variant="primary" data-test="report-submit">{{ $this->rest ? __('Save report and continue') : __('Save report') }}</flux:button>
            </div>
        @endif
    </form>
</section>
