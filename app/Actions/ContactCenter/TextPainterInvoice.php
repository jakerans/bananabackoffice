<?php

namespace App\Actions\ContactCenter;

use App\Models\Lead;
use App\Models\PainterDayBooking;
use App\Support\Contact\PhoneNumber;
use App\Support\Queue\CallingHours;
use App\Support\QuickBooks\QuickBooksClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

final class TextPainterInvoice
{
    public function number(Lead $lead): ?string
    {
        $phone = PhoneNumber::normalize($lead->contact?->phone);

        return preg_match('/^\+1\d{10}$/', (string) $phone) ? $phone : null;
    }

    public function ready(Lead $lead): void
    {
        $config = config('services.painter_sms');
        if (! $this->number($lead) || ! filter_var($lead->contact?->email, FILTER_VALIDATE_EMAIL)) {
            throw ValidationException::withMessages(['checkout' => __('Confirm the contact’s US mobile number and invoice email first.')]);
        }
        if (! $config['enabled'] || (! app()->runningUnitTests() && (! app()->isProduction() || QuickBooksClient::isSandbox()))
            || ! preg_match('/^AC[a-f0-9]{32}$/i', (string) $config['account'])
            || ! preg_match('/^SK[a-f0-9]{32}$/i', (string) $config['key']) || blank($config['secret'])
            || ! preg_match('/^\+1\d{10}$/', $config['senders'][$lead->location_id] ?? '')) {
            throw ValidationException::withMessages(['checkout' => __('Payment texting is not enabled for this location. No text was sent.')]);
        }
    }

    public function handle(Lead $lead, PainterDayBooking $booking, string $link): void
    {
        $this->ready($lead);
        $config = config('services.painter_sms');
        if (! filter_var($link, FILTER_VALIDATE_URL) || ! preg_match('~^https://(?:[a-z0-9-]+\.)+intuit\.com/[^\s\\\\]+$~iD', $link)) {
            throw ValidationException::withMessages(['checkout' => __('QuickBooks did not supply a secure payment link. Check the invoice.')]);
        }
        if (! PainterDayBooking::query()->whereKey($booking)->whereNull('sms_attempted_at')->whereNull('confirmed_at')
            ->where('expires_at', '>', now())->update(['sms_attempted_at' => now()])) {
            throw ValidationException::withMessages(['checkout' => __('Check the existing payment request before proceeding.')]);
        }
        $until = $booking->expires_at->timezone(CallingHours::timezoneFor($lead->location))->format('g:i A T');
        try {
            $response = Http::asForm()->withBasicAuth($config['key'], $config['secret'])->withoutRedirecting()->timeout(8)
                ->post('https://api.twilio.com/2010-04-01/Accounts/'.$config['account'].'/Messages.json', [
                    'To' => $this->number($lead), 'From' => $config['senders'][$lead->location_id],
                    'Body' => 'Banana Painting · Painter for a Day deposit $'.number_format($booking->deposit_cents / 100, 2).' via QuickBooks. Pay before '.$until.' today. After that, call us first. '.$link.' Reply STOP to opt out.',
                    'ContentRetention' => 'discard',
                ]);
            if ($response->successful() && filled($response->json('sid')) && ! in_array($response->json('status'), ['failed', 'undelivered', 'canceled'], true)) {
                $booking->forceFill(['sms_accepted_at' => now()])->save();

                return;
            }
        } catch (ConnectionException) {
            // An unknown outcome must never automatically send a second message.
        }
        throw ValidationException::withMessages(['checkout' => __('Text acceptance is unconfirmed. Check Twilio and the existing invoice. Do not charge again.')]);
    }
}
