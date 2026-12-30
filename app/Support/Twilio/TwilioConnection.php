<?php

namespace App\Support\Twilio;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/** Read only the individual resources approved for Banana in the shared account. */
final class TwilioConnection
{
    private const string MONUMENTAL = 'https://app.monumentalgrowth.co/api/webhooks/twilio/';

    public static function isConfigured(): bool
    {
        return filled(config('services.twilio.key_secret')) && filled(config('services.twilio.key_sid'));
    }

    /** @return array{verified: bool, message: string, lines: array<string,string>} */
    public function check(): array
    {
        $account = (string) config('services.twilio.account_sid');
        $service = (string) config('services.twilio.service_sid');
        $lines = $this->lines();

        if (! self::isConfigured() || ! preg_match('/^SK[a-f0-9]{32}$/Di', (string) config('services.twilio.key_sid'))
            || ! preg_match('/^AC[a-f0-9]{32}$/Di', $account) || ! preg_match('/^MG[a-f0-9]{32}$/Di', $service)
            || $lines === []) {
            return ['verified' => false, 'message' => __('Check the Twilio credentials and both location maps on this server.'), 'lines' => []];
        }

        $base = "https://messaging.twilio.com/v1/Services/{$service}";
        $urls = ['service' => $base];

        foreach ($lines as $sid => $line) {
            $urls[$sid] = "https://api.twilio.com/2010-04-01/Accounts/{$account}/IncomingPhoneNumbers/{$sid}.json";
            $urls['sender'.$sid] = "{$base}/PhoneNumbers/{$sid}";
        }

        $responses = Http::pool(function (Pool $pool) use ($urls): void {
            foreach ($urls as $name => $url) {
                $pool->as($name)->acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(6)
                    ->withBasicAuth((string) config('services.twilio.key_sid'), (string) config('services.twilio.key_secret'))
                    ->get($url);
            }
        }, concurrency: 5);

        $settings = $responses['service'];
        $problem = $this->failure($settings);
        if ($problem !== null) {
            return ['verified' => false, 'message' => $problem, 'lines' => []];
        }

        if (! $settings instanceof Response || $settings->json('account_sid') !== $account
            || $settings->json('sid') !== $service || $settings->json('use_inbound_webhook_on_number') !== true) {
            return ['verified' => false, 'message' => __('Check the Messaging Service and its inbound routing.'), 'lines' => []];
        }

        $results = [];
        $verified = true;
        foreach ($lines as $sid => $line) {
            $phone = $responses[$sid];
            $sender = $responses['sender'.$sid];
            $problem = $this->failure($phone) ?? $this->failure($sender);
            if ($phone instanceof Response && $sender instanceof Response && $problem === null) {
                foreach ([$phone, $sender] as $record) {
                    if ($record->json('account_sid') !== $account || $record->json('sid') !== $sid
                        || $record->json('phone_number') !== $line['number']) {
                        $problem = __('Line identity mismatch.');
                        break;
                    }
                }

                $problem ??= $this->routingProblem($phone, $sender, $service);
            }

            $verified = $verified && $problem === null;
            $results[$line['location'].' · •••• '.substr($line['number'], -4)] = $problem ?? __('Verified');
        }

        return [
            'verified' => $verified,
            'message' => $verified ? __('All six lines verified. Calls and texts still route to Monumental OS.') : __('Some lines could not be verified.'),
            'lines' => $results,
        ];
    }

    /** @return array<string, array{location: string, number: string}> */
    private function lines(): array
    {
        $lines = [];
        $numbers = [];
        foreach (['albuquerque' => ['Albuquerque', 2], 'four_corners' => ['Four Corners', 4]] as $key => [$location, $count]) {
            $map = config('services.twilio.'.$key);
            if (! is_array($map) || count($map) !== $count) {
                return [];
            }

            foreach ($map as $number => $sid) {
                if (! is_string($number) || ! preg_match('/^\+1505\d{7}$/D', $number)
                    || ! is_string($sid) || ! preg_match('/^PN[a-f0-9]{32}$/D', $sid)
                    || isset($lines[$sid]) || isset($numbers[$number])) {
                    return [];
                }
                $numbers[$number] = true;
                $lines[$sid] = ['location' => $location, 'number' => $number];
            }
        }

        return $lines;
    }

    private function failure(Response|Throwable $response): ?string
    {
        return match (true) {
            ! $response instanceof Response => 'Could not reach Twilio. Try again.',
            $response->unauthorized(), $response->forbidden() => 'Check the Twilio API key and its read permissions.',
            $response->notFound() => 'Twilio could not find the requested resource.',
            ! $response->ok() || ! is_array($response->json()) => 'Twilio could not complete the check. Try again.',
            default => null,
        };

    }

    private function routingProblem(Response $phone, Response $sender, string $service): ?string
    {
        if ($sender->json('service_sid') !== $service) {
            return __('Messaging Service mismatch.');
        }

        if ($phone->json('capabilities.voice') !== true || $phone->json('capabilities.sms') !== true) {
            return __('Check voice and SMS capabilities.');
        }

        if ($phone->json('trunk_sid') || $phone->json('voice_application_sid') || $phone->json('sms_application_sid')
            || $phone->json('voice_url') !== self::MONUMENTAL.'voice/inbound' || $phone->json('voice_method') !== 'POST'
            || $phone->json('sms_url') !== self::MONUMENTAL.'sms/inbound' || $phone->json('sms_method') !== 'POST') {
            return __('Check the Monumental OS routes.');
        }

        return null;
    }
}
