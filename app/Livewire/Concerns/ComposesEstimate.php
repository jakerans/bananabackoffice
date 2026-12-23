<?php

namespace App\Livewire\Concerns;

use App\Actions\Estimates\EmailEstimate;
use App\Enums\AgreementEmailOutcome;
use App\Enums\AppointmentState;
use App\Enums\ProposalResult;
use App\Models\Estimate;
use App\Models\EstimateEmail;
use App\Models\EstimateOption;
use App\Support\Sales\VisitContext;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

/**
 * @property-read Estimate $estimate
 * @property-read EstimateOption $option
 * @property-read Collection<int, EstimateEmail> $emailHistory
 */
trait ComposesEstimate
{
    private const int EMAIL_HISTORY_LIMIT = 5;

    /** @var array{version: string, address: string, option: int, id: string}|null */
    #[Locked]
    public ?array $emailReview = null;

    public string $estimateSubject = '';

    public string $estimateMessage = '';

    /** @return Collection<int, EstimateEmail> */
    #[Computed]
    public function emailHistory(): Collection
    {
        return EstimateEmail::query()->with('sender')->where('estimate_id', $this->estimate->id)->latest('id')->limit(self::EMAIL_HISTORY_LIMIT)->get();
    }

    /** Only show delivery status for the current version of an unpresented estimate. */
    #[Computed]
    public function documentStatus(): string
    {
        if ($this->estimate->proposal !== null) {
            return match ($this->estimate->proposal->result) {
                ProposalResult::Pending => __(ProposalResult::ON_HOLD),
                ProposalResult::Sold => __('Accepted'),
                ProposalResult::Lost => __('Declined'),
            };
        }

        $sent = $this->latestSentEstimate;
        if (! $sent || $sent->version !== EmailEstimate::version($this->estimate, $this->option)) {
            return __('Draft');
        }

        return $sent->opened_at ? __('Viewed') : __('Sent');
    }

    #[Computed]
    public function latestSentEstimate(): ?EstimateEmail
    {
        $sent = $this->emailHistory->first(fn (EstimateEmail $email): bool => $email->outcome === AgreementEmailOutcome::Sent);
        if (! $sent && $this->emailHistory->count() === self::EMAIL_HISTORY_LIMIT) {
            return EstimateEmail::query()->where('estimate_id', $this->estimate->id)
                ->where('outcome', AgreementEmailOutcome::Sent)->latest('id')->first();
        }

        return $sent;
    }

    /** @return array{detail: string, report: ?string}|null */
    #[Computed]
    public function emailVisitNotice(): ?array
    {
        $estimate = $this->estimate;
        $lead = $estimate->lead;
        $visitId = VisitContext::estimateVisit($lead, $estimate);
        $visit = $visitId === null ? null : $lead->appointments()->find($visitId);

        if ($visit?->state === AppointmentState::Run) {
            return null;
        }

        if (! $visit?->stands()) {
            return ['detail' => __('Review only. Online signing requires an estimate linked to a completed visit.'), 'report' => null];
        }

        $report = VisitContext::reportable($lead, $visitId, $this->user());

        return [
            'detail' => __('The customer can review this estimate now. Online signing requires a visit report confirming the appointment took place.'),
            'report' => $report === null ? null : route('leads.report', [$lead, $report]),
        ];
    }

    /** @return array<string, string> */
    #[Computed]
    public function emailPlaceholders(): array
    {
        $name = (string) $this->estimate->recipientName();
        $user = $this->user();

        return array_filter([
            'Estimate Number' => (string) $this->estimate->id,
            'Client Full Name' => $name,
            'Client First Name' => Str::before($name, ' '),
            'Client Last Name' => str_contains($name, ' ') ? Str::after($name, ' ') : '',
            'Estimate Type' => Str::after($this->estimate->estimate_type->label(), 'Residential '),
            'Company Name' => EmailEstimate::company($this->estimate),
            'Estimator Email' => $user->email,
            'Estimator First Name' => Str::before($user->name, ' '),
            'Estimator Name' => $user->name,
            'Estimator Info' => $user->name."\n".$user->email,
        ], filled(...));
    }

    public function openEstimateEmail(): void
    {
        $this->authorize('update', $this->estimate);
        abort_unless($this->estimate->options->count() === 1, 403);
        if ($this->reviewedScope !== $this->option->scopeVersion()) {
            throw ValidationException::withMessages(['selection' => __('The estimate changed. Review the current work and prices before sending.')]);
        }

        $this->resetValidation();
        $this->prepareEstimateEmail();
        Flux::modal('send-estimate')->show();
    }

    private function prepareEstimateEmail(): void
    {
        $company = EmailEstimate::company($this->estimate);
        $this->emailReview = [
            'version' => EmailEstimate::version($this->estimate, $this->option),
            'address' => trim((string) $this->estimate->recipientEmail()),
            'option' => $this->option->id,
            'id' => (string) Str::uuid(),
        ];
        $this->estimateSubject = __('Your Estimate from :company', ['company' => $company]);
        $this->estimateMessage = __("Please review your estimate from :company below.\n\nBest regards,\n\n:company", ['company' => $company]);
    }

    public function sendEstimate(EmailEstimate $send): void
    {
        $review = $this->emailReview ?? abort(403);
        $this->resetValidation();
        $result = $send->handle($this->estimate, $review['option'], $review['version'],
            $this->estimateSubject, $this->estimateMessage, $this->user());

        unset($this->emailHistory, $this->latestSentEstimate, $this->documentStatus);
        if ($result->outcome !== AgreementEmailOutcome::Sent) {
            $this->addError('delivery', $result->status());

            return;
        }

        $this->reset('emailReview', 'estimateSubject', 'estimateMessage');
        Flux::modal('send-estimate')->close();
        Flux::toast(variant: 'success', text: __('Estimate sent to :email', ['email' => $result->to_address]));
    }
}
