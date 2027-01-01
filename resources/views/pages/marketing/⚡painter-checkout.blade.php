<?php

use App\Actions\ContactCenter\PainterDays;
use App\Actions\ContactCenter\TextPainterInvoice;
use App\Actions\QuickBooks\PainterDeposit;
use App\Models\Lead;
use App\Models\PainterDayBooking;
use App\Support\Queue\CallingHours;
use App\Support\QuickBooks\QuickBooksClient;
use App\Support\QuickBooks\QuickBooksUnavailable;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

return new class extends Component {
    #[Locked]
    public int $leadId;
    #[Locked]
    public ?string $holdToken = null;
    #[Locked]
    public string $terms;
    #[Locked]
    public ?int $bookingId = null;
    public string $path = '';
    public ?int $dayId = null;
    public string $priorities = '';
    public string $paint = '';
    public bool $accepted = false;
    public string $method = '';
    public bool $consent = false;
    public bool $privateCall = false;

    public function mount(Lead $lead, ?string $holdToken = null): void
    {
        $this->leadId = $lead->id;
        $this->holdToken = $holdToken;
        $this->refreshQuote();
    }

    private function lead(): Lead
    {
        $lead = Lead::query()->findOrFail($this->leadId);
        app(PainterDays::class)->authorize($lead, Auth::user() ?? abort(403));

        return $lead;
    }

    #[On('qualification-saved.{leadId}')]
    public function refreshQuote(): void
    {
        $lead = $this->lead();
        $this->resetExcept('leadId', 'terms', 'holdToken');
        $this->resetValidation();
        $this->terms = app(PainterDays::class)->terms($lead);
        $booking = PainterDayBooking::current($lead->id);
        $this->bookingId = $booking?->id;
        $this->method = $booking->method ?? '';
    }

    public function hold(PainterDays $days): void
    {
        $this->validate(['path' => 'in:day', 'dayId' => 'required|integer']);
        $this->bookingId = $days->hold(Auth::user() ?? abort(403), $this->leadId, (int) $this->dayId, $this->terms, $this->priorities, $this->paint, $this->accepted, $this->holdToken)->id;
        $this->reset('method', 'consent', 'privateCall');
    }

    public function updatedMethod(): void
    {
        $this->reset('consent', 'privateCall');
        $this->resetValidation();
    }

    public function requestDeposit(PainterDeposit $deposit): void
    {
        Flux::modal('request-painter-deposit')->close();
        try {
            $deposit->request(Auth::user() ?? abort(403), $this->leadId, $this->bookingId ?? abort(409), $this->method, $this->consent, $this->privateCall);
        } catch (QuickBooksUnavailable) {
            $this->addError('checkout', __('QuickBooks could not confirm the request. Check the original invoice before retrying.'));
        }
    }

    public function verify(PainterDeposit $deposit): void
    {
        try {
            $deposit->check(Auth::user() ?? abort(403), $this->leadId, $this->bookingId ?? abort(409));
        } catch (QuickBooksUnavailable) {
            $this->addError('checkout', __('QuickBooks could not verify the invoice. Check it before proceeding.'));
        }
    }

    /** @return array<string,mixed> */
    public function with(): array
    {
        $lead = $this->lead();
        $days = app(PainterDays::class);
        $booking = $this->bookingId ? PainterDayBooking::query()->where('lead_id', $lead->id)->findOrFail($this->bookingId) : null;
        $issue = $days->issue($lead);
        $changed = ! hash_equals($booking->terms_hash ?? $this->terms, $days->terms($lead));

        return [
            'lead' => $lead, 'booking' => $booking, 'issue' => $issue, 'changed' => $changed,
            'openings' => ! $issue && ! $booking && $this->path === 'day' ? $days->openings($lead) : collect(),
            'number' => app(TextPainterInvoice::class)->number($lead),
            'zone' => CallingHours::timezoneFor($lead->location),
            'quickBooks' => QuickBooksClient::isSandbox() ? 'https://sandbox.qbo.intuit.com/app/invoices' : 'https://qbo.intuit.com/app/invoices',
        ];
    }
};
?>

<section class="space-y-4 rounded-xl border border-zinc-200 bg-white p-4 text-sm dark:border-zinc-700 dark:bg-zinc-900" data-test="painter-checkout">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <flux:heading size="lg">{{ $booking ? __('Painter for a Day') : __('Choose a booking') }}</flux:heading>
        @if (! $booking || ! $booking->authorized_at)
            <flux:button size="sm" variant="ghost" icon="arrow-path" wire:click="refreshQuote">{{ __('Refresh') }}</flux:button>
        @endif
    </div>
    <flux:error name="checkout" />
    @if (! $booking)
        <p>{{ __('“Do you need a firm price to finish everything, or would you like one painter to work through your priorities for a day?”') }}</p>
        <flux:radio.group wire:model.live="path" label="What fits the job?">
            <flux:radio value="estimate" label="Estimate · fixed scope" />
            <flux:radio value="day" label="Painter for a Day · small brush work" :disabled="(bool) $issue || $changed" />
        </flux:radio.group>
        @if ($changed)
            <flux:text>{{ __('Job details changed. Refresh before quoting.') }}</flux:text>
        @elseif ($issue)
            <flux:text>{{ $issue }}</flux:text>
        @endif
        @if ($path === 'estimate')
            <p>{{ __('“Let’s have an estimator look at the whole job. Which time works for you?” Use the appointment calendar below once qualified.') }}</p>
        @elseif ($path === 'day' && ! $issue && ! $changed)
            <div class="space-y-3 rounded-lg bg-cream p-3 text-zinc-900">
                <strong>{{ '$'.number_format($lead->location->painter_day_price_cents / 100, 2) }} {{ __('before tax · 75% deposit') }}</strong>
                <p>{{ __('“One painter works from 8 AM to 5 PM. We start at the top of your list and get as far as we can. We can’t guarantee completion. What should we tackle first?”') }}</p>
                <p>{{ __('“We use brushes only and ladders up to 14 feet. We don’t spray, paint cabinets, limewash or do specialty staining. Standard prep materials are included. Extra prep costs more and we don’t supply primer.”') }}</p>
                <p>{{ __('“You can provide paint or we can buy it at retail. There’s no pickup fee, but shopping and travel count toward the day. Does that work for you?”') }}</p>
                <details><summary class="cursor-pointer font-medium">{{ __('If asked about overtime') }}</summary>{{ __('Up to two extra hours may be available for $150 per hour with approval before 4 PM. Never promise availability.') }}</details>
            </div>
            <flux:textarea wire:model="priorities" label="Work in priority order" rows="3" maxlength="1500" />
            <flux:select wire:model="paint" label="Paint" placeholder="Choose who supplies paint">
                <flux:select.option value="owner">{{ __('Homeowner supplies') }}</flux:select.option>
                <flux:select.option value="pickup">{{ __('Painter picks up at retail') }}</flux:select.option>
            </flux:select>
            <flux:checkbox wire:model="accepted" label="Small brush work fits these limits. Customer accepted the explanation." />
            @if ($openings->isEmpty())
                <flux:text>{{ __('No open days here. Ask the GM for availability or discuss an estimate.') }}</flux:text>
            @else
                <flux:select wire:model="dayId" label="Available days" placeholder="Choose a day">
                    @foreach ($openings as $opening)
                        <flux:select.option :value="$opening->id">{{ \Carbon\CarbonImmutable::parse($opening->work_date)->format('D, M j, Y') }} · {{ $opening->subcontractor->business_name }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:button wire:click="hold" variant="primary" class="w-full">{{ __('Hold for :minutes minutes', ['minutes' => $lead->location->painter_hold_minutes]) }}</flux:button>
            @endif
        @endif
    @else
        @php
            $amount = '$'.number_format($booking->deposit_cents / 100, 2);
            $date = \Carbon\CarbonImmutable::parse($booking->day->work_date)->format('D, M j, Y');
            $expires = $booking->expires_at->timezone($zone)->format('g:i:s A T');
        @endphp
        <div class="rounded-lg bg-cream p-3 text-zinc-900">
            <strong>{{ $date }} · {{ __('8 AM–5 PM') }}</strong>
            <p>{{ $booking->day->subcontractor->business_name }}</p>
            <p>{{ $booking->priorities }} · {{ $booking->paint === 'owner' ? __('Customer supplies paint') : __('Retail pickup') }}</p>
        </div>
        @if ($booking->confirmed_at)
            <flux:badge color="green">{{ __('Deposit verified · booked') }}</flux:badge>
            <p>{{ __('“Your :deposit deposit is verified. You’re booked for :date. We’ll start with your first priority.”', ['deposit'=>$amount, 'date'=>$date]) }}</p>
        @elseif ($booking->review_at)
            <flux:badge color="amber">{{ __('Payment received · day not booked') }}</flux:badge>
            <p>{{ __('Ask the GM to reconcile the payment and availability. Do not collect another deposit.') }}</p>
        @else
            @if ($booking->expires_at->isPast() || $changed || $issue)
                <p class="font-medium text-red-700">{{ __('Stop payment. The hold expired or the job changed.') }}</p>
                @if ($booking->authorized_at)
                    <p>{{ __('Check the invoice with the GM. A QuickBooks link can still accept payment after the hold ends.') }}</p>
                @else
                    <flux:button wire:click="refreshQuote">{{ __('Review new availability') }}</flux:button>
                @endif
            @else
                <div wire:poll.10s class="font-semibold">{{ __('Held until :time', ['time'=>$expires]) }}</div>
                <p>{{ __('“I’m holding :date at :address until :time. The day costs :price before tax. The 75% deposit is :deposit today. That leaves :balance plus applicable tax and any approved extras.”', [
                    'date'=>$date, 'address'=>$lead->property->address, 'time'=>$expires, 'price'=>'$'.number_format($booking->price_cents / 100, 2),
                    'deposit'=>$amount, 'balance'=>'$'.number_format(($booking->price_cents - $booking->deposit_cents) / 100, 2),
                ]) }}</p>
                @if ($booking->setter_id !== auth()->id())
                    <flux:text>{{ __('The original setter is handling payment.') }}</flux:text>
                @elseif (! $booking->invoice_ref || ($booking->method === 'sms' && ! $booking->sms_attempted_at))
                    <flux:radio.group wire:model.live="method" label="QuickBooks Payments">
                        <flux:radio value="sms" label="Text secure payment link" :disabled="$booking->method === 'manual'" />
                        <flux:radio value="manual" label="Enter card in QuickBooks" :disabled="$booking->method === 'sms'" />
                    </flux:radio.group>
                    @if ($method === 'sms')
                        <p>{{ __('“May I text a secure QuickBooks link to :phone for :amount? Enter your details privately. I’ll stay on the line and verify the payment.”', ['phone'=>$number ?? __('the confirmed mobile number'), 'amount'=>$amount]) }}</p>
                        <flux:checkbox wire:model.live="consent" label="Customer confirmed this mobile number and agreed to this one text." />
                    @elseif ($method === 'manual')
                        <p>{{ __('“Do you authorize a one-time card charge of :amount for this deposit? Please wait until I tell you the line is private.”', ['amount'=>$amount]) }}</p>
                        <flux:checkbox wire:model.live="consent" label="Customer authorized this amount." />
                        <flux:checkbox wire:model.live="privateCall" label="I verified recording and transcription are off. If unsure, use text." />
                        <flux:text>{{ __('Never type card details into Backoffice, including notes or chat.') }}</flux:text>
                    @endif
                    @if ($method)
                        <flux:modal.trigger name="request-painter-deposit">
                            <flux:button variant="primary" :disabled="! $consent || ($method === 'manual' && ! $privateCall)">{{ $method === 'sms' ? __('Text payment link') : __('Prepare card payment') }}</flux:button>
                        </flux:modal.trigger>
                        <x-confirmation-modal name="request-painter-deposit" title="Request deposit?" :description="$method === 'sms' ? __('Send the :amount QuickBooks invoice link to :phone?', ['amount'=>$amount, 'phone'=>$number]) : __('Prepare the :amount invoice for manual processing in QuickBooks. This does not charge a card.', ['amount'=>$amount])" action="requestDeposit" confirm-variant="primary" :confirm-label="$method === 'sms' ? __('Send text') : __('Prepare invoice')" />
                    @endif
                @elseif ($booking->method === 'manual')
                    <p>{{ __('Verify recording and transcription are still off. Open this invoice in QuickBooks, choose Receive payment, process the card for :amount once, then return here. Only enter card details in QuickBooks.', ['amount'=>$amount]) }}</p>
                    <flux:button :href="$quickBooks" target="_blank" rel="noopener noreferrer" icon="arrow-top-right-on-square">{{ __('Open QuickBooks invoices') }}</flux:button>
                @else
                    <flux:text>{{ $booking->sms_accepted_at ? __('Twilio accepted the text. Ask the customer to open it and pay privately.') : __('Text acceptance unconfirmed. Check Twilio before proceeding.') }}</flux:text>
                @endif
            @endif
            @if ($booking->invoice_ref)
                <p>{{ __('QuickBooks invoice') }} #{{ $booking->invoice_number ?: $booking->invoice_ref }} · {{ $amount }}</p>
                <flux:button variant="primary" wire:click="verify" class="w-full">{{ __('Check deposit in QuickBooks') }}</flux:button>
                <flux:text>{{ __('Check before the hold ends. Only a verified deposit confirms this day.') }}</flux:text>
            @endif
        @endif
    @endif
</section>
