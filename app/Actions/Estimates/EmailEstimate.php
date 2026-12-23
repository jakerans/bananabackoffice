<?php

namespace App\Actions\Estimates;

use App\Actions\Agreements\EmailAgreementCopy;
use App\Actions\Audit\RecordAuditEvent;
use App\Enums\AgreementEmailOutcome;
use App\Enums\AuditAction;
use App\Mail\CustomerEstimate;
use App\Models\AgreementWording;
use App\Models\Attachment;
use App\Models\Estimate;
use App\Models\EstimateEmail;
use App\Models\EstimateOption;
use App\Models\Lead;
use App\Models\User;
use App\Support\Attachments\EstimateMedia;
use App\Support\Pricing\EstimatePricing;
use App\Support\Pricing\EstimateText;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

class EmailEstimate
{
    public function __construct(private RecordAuditEvent $audit, private EstimatePricing $pricing) {}

    public static function company(Estimate $estimate): string
    {
        return trim(config('mail.customers.from_name').' '.$estimate->location->name);
    }

    public static function version(Estimate $estimate, EstimateOption $option): string
    {
        return self::fingerprint($estimate, $option->scopeVersion(), AgreementWording::current()?->id);
    }

    /**
     * For the directory only. Delivery, guest access and signing continue to
     * read the current wording and files afresh through version().
     *
     * @param  Collection<int, Estimate>  $estimates
     * @return array<int, string>
     */
    public static function directoryVersions(Collection $estimates): array
    {
        $delivered = $estimates->filter(fn (Estimate $estimate) => ! $estimate->proposal
            && $estimate->latestDelivery && $estimate->options->count() === 1);
        if ($delivered->isEmpty()) {
            return [];
        }

        $delivered->loadMissing(['discounts', 'options.areas.surfaces', 'options.lineItems']);
        $media = EstimateMedia::versions($delivered->modelKeys());
        $wording = AgreementWording::current()?->id;
        $versions = [];
        foreach ($delivered as $estimate) {
            $option = $estimate->options->sole()->setRelation('estimate', $estimate);
            $versions[$estimate->id] = self::fingerprint($estimate, $option->scopeVersionWithMedia($media[$estimate->id] ?? []), $wording);
        }

        return $versions;
    }

    private static function fingerprint(Estimate $estimate, string $scope, ?int $wording): string
    {
        return hash('sha256', json_encode([
            $estimate->only(['lead_id', 'appointment_id', 'location_id', 'estimate_type']), $scope, $estimate->recipientEmail(), $estimate->recipientName(),
            $estimate->proposal->property->address ?? $estimate->lead->property?->address,
            self::company($estimate), $wording,
            ...(($estimate->draft_revision ?? 0) > 0 ? [$estimate->draft_revision] : []),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Reserve one reviewed delivery before contacting the provider. No network
     * call runs under a database lock or inside a retried transaction.
     */
    public function handle(Estimate $estimate, int $optionId, string $version, string $subject, string $message, User $actor): EstimateEmail
    {
        Gate::forUser($actor)->authorize('update', $estimate);
        $subject = trim($subject);
        Validator::make(['estimateSubject' => $subject, 'estimateMessage' => $message], [
            'estimateSubject' => ['required', 'string', 'max:180', 'not_regex:/[\x00-\x1F\x7F]/'],
            'estimateMessage' => ['required', ...EstimateText::rules(5000)],
        ])->validate();
        $message = EstimateText::clean($message);
        if (blank(EstimateText::plain($message))) {
            throw ValidationException::withMessages(['estimateMessage' => __('Write a message for the customer.')]);
        }

        [$attempt, $mail, $copy] = DB::transaction(function () use ($estimate, $optionId, $version, $actor, $subject, $message): array {
            $lead = Lead::query()->lockForUpdate()->findOrFail($estimate->lead_id);
            $locked = $lead->estimates()->lockForUpdate()->findOrFail($estimate->id);
            $locked->setRelation('lead', $lead);
            Gate::forUser($actor)->authorize('update', $locked);
            $options = $locked->options()->lockForUpdate()->get();
            abort_unless($options->count() === 1 && $options->sole()->id === $optionId, 403);
            $option = $options->sole()->setRelation('estimate', $locked);

            if ($version !== self::version($locked, $option)) {
                throw ValidationException::withMessages(['delivery' => __('The estimate or recipient changed. Close this window and review it again before sending.')]);
            }
            $priced = $this->pricing->price($locked, $option);
            if ($priced->totalCents <= 0 || $priced->totalCents !== $option->total_cents) {
                throw ValidationException::withMessages(['delivery' => __('Review the price and save a positive total before sending.')]);
            }

            $address = trim((string) $locked->recipientEmail());
            if ($address !== '' && ! filter_var($address, FILTER_VALIDATE_EMAIL)) {
                throw ValidationException::withMessages(['delivery' => __('Correct the recipient email address before sending.')]);
            }

            $files = EstimateMedia::customer($option);
            if ($files->sum('size_bytes') > Attachment::MAX_BYTES) {
                throw ValidationException::withMessages(['delivery' => __('Choose up to 20 MB of customer files for this email.')]);
            }

            $recent = EstimateEmail::query()->where('estimate_id', $locked->id)
                ->where('created_at', '>', now()->subMinutes(5))
                ->where(fn ($query) => $query->whereNull('outcome')->orWhere('outcome', AgreementEmailOutcome::Sent))
                ->lockForUpdate()->first();
            if ($recent !== null) {
                throw ValidationException::withMessages(['delivery' => __('A send was already requested. Check Activity and wait five minutes before resending.')]);
            }

            $blocked = match (true) {
                $address === '' => AgreementEmailOutcome::NoAddress,
                ! config('mail.customers.enabled') => AgreementEmailOutcome::SwitchedOff,
                ! EmailAgreementCopy::mayEmail($address) => AgreementEmailOutcome::TestAddressesOnly,
                default => null,
            };
            $attempt = new EstimateEmail;
            $attempt->forceFill([
                'estimate_id' => $locked->id, 'sent_by' => $actor->id,
                'to_address' => $address === '' ? null : $address, 'version' => $version,
                'outcome' => $blocked,
            ])->save();
            $attempt->setRelation('estimate', $locked);
            if ($blocked) {
                $this->record($attempt, $actor);

                return [$attempt, null, null];
            }

            return [$attempt, new CustomerEstimate($locked, $option, $priced, $actor, $subject, $message, $files, $attempt->customerUrl()), [
                'subject' => $subject, 'body' => $message, 'total' => $priced->totalCents,
                'files' => $files->pluck('original_name')->values()->all(),
                'captions' => $files->map(fn (Attachment $file): array => [
                    'title' => $file->estimate_title,
                    'description' => $file->estimate_description,
                ])->values()->all(),
            ]];
        });

        if ($mail === null) {
            return $attempt;
        }

        try {
            Mail::mailer(config('mail.customers.mailer'))
                ->to([new Address((string) $attempt->to_address, $attempt->estimate->recipientName() ?? '')])
                ->send($mail);
            $outcome = AgreementEmailOutcome::Sent;
        } catch (Throwable $exception) {
            report($exception);
            $outcome = AgreementEmailOutcome::Failed;
        }

        return DB::transaction(function () use ($attempt, $actor, $outcome, $copy): EstimateEmail {
            $attempt->forceFill([
                'outcome' => $outcome,
                'message' => $outcome === AgreementEmailOutcome::Sent ? $copy : null,
            ])->save();
            $this->record($attempt, $actor);

            return $attempt;
        });
    }

    private function record(EstimateEmail $attempt, User $actor): void
    {
        $this->audit->handle(AuditAction::LeadEstimateEmailed, $attempt->estimate->lead, actor: $actor,
            after: [
                'estimate' => $attempt->estimate_id, 'delivery' => $attempt->id,
                'to' => $attempt->to_address, 'outcome' => $attempt->outcome?->value,
            ], location: $attempt->estimate->location);
    }
}
