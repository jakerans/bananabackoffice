<?php

namespace App\Models;

use App\Actions\Estimates\EmailEstimate;
use App\Enums\AgreementEmailOutcome;
use App\Support\Pricing\EstimatePricing;
use Carbon\CarbonInterface;
use Database\Factories\EstimateEmailFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;

/**
 * One explicit delivery attempt. An empty outcome means that the mailer
 * has not returned a result, so we cannot claim the message was sent.
 *
 * @property int $id
 * @property int $estimate_id
 * @property int|null $sent_by
 * @property string|null $to_address
 * @property AgreementEmailOutcome|null $outcome
 * @property array{subject: string, body: string, total: int, files: list<string>, captions?: list<array{title: ?string, description: ?string}>}|null $message
 * @property string $version
 * @property CarbonInterface $created_at
 * @property CarbonInterface|null $opened_at
 * @property CarbonInterface|null $declined_at
 * @property string|null $decline_reason
 * @property-read User|null $sender
 * @property-read Estimate $estimate
 */
class EstimateEmail extends Model
{
    /** @use HasFactory<EstimateEmailFactory> */
    use HasFactory;

    protected $hidden = ['message', 'decline_reason'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'outcome' => AgreementEmailOutcome::class,
            'opened_at' => 'datetime',
            'declined_at' => 'datetime',
            'decline_reason' => 'encrypted',
            'message' => 'encrypted:array',
        ];
    }

    /** @return BelongsTo<Estimate, $this> */
    public function estimate(): BelongsTo
    {
        return $this->belongsTo(Estimate::class);
    }

    /** @return BelongsTo<User, $this> */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    public function expiresAt(): CarbonInterface
    {
        return $this->created_at->copy()->addDays(30);
    }

    public function customerUrl(): string
    {
        return URL::temporarySignedRoute('customer.estimate', $this->expiresAt(), ['delivery' => $this->id]);
    }

    /** Check again on every interaction, including downloads and signing. */
    public function reviewableEstimate(): Estimate
    {
        abort_unless($this->outcome === AgreementEmailOutcome::Sent && $this->declined_at === null && $this->expiresAt()->isFuture()
            && $this->sender?->isActive() && filled($this->to_address), 410);

        $estimate = $this->estimate()->with(['lead.property', 'location', 'proposal.property', 'discounts',
            'options.areas.surfaces', 'options.lineItems'])->firstOrFail();
        abort_unless(Gate::forUser($this->sender)->allows('update', $estimate)
            && $this->to_address === trim((string) $estimate->recipientEmail())
            && $estimate->options->count() === 1
            && ! self::query()->where('estimate_id', $estimate->id)->where('id', '>', $this->id)
                ->where('outcome', AgreementEmailOutcome::Sent)->exists(), 410);
        $option = $estimate->options->sole()->setRelation('estimate', $estimate);
        abort_unless($this->version === EmailEstimate::version($estimate, $option), 410);
        $quoted = $this->message['total'] ?? $option->total_cents;
        abort_unless($quoted === $option->total_cents && $quoted > 0
            && $quoted === app(EstimatePricing::class)->price($estimate, $option)->totalCents, 410);

        return $estimate;
    }

    public function status(): string
    {
        return match ($this->outcome) {
            null => __('Estimate delivery unconfirmed'),
            AgreementEmailOutcome::Sent => __('Estimate sent'),
            default => __('Estimate not sent because :reason.', ['reason' => $this->outcome->notSentReason(estimateRecipient: true)]),
        };
    }
}
