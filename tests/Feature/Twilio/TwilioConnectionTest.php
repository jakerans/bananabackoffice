<?php

use App\Enums\Role;
use App\Models\User;
use App\Support\Twilio\TwilioConnection;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function () {
    Http::preventStrayRequests();

    $lines = [];
    for ($i = 1; $i <= 6; $i++) {
        $lines['+1505555010'.$i] = 'PN'.str_repeat((string) $i, 32);
    }

    $account = 'AC'.str_repeat('a', 32);
    $service = 'MG'.str_repeat('b', 32);
    config(['services.twilio' => [
        'account_sid' => $account,
        'key_sid' => 'SK'.str_repeat('c', 32),
        'key_secret' => 'fake-for-test',
        'service_sid' => $service,
        'albuquerque' => array_slice($lines, 0, 2),
        'four_corners' => array_slice($lines, 2),
    ]]);

    $this->serviceUrl = "https://messaging.twilio.com/v1/Services/{$service}";
    $records = [$this->serviceUrl => [
        'sid' => $service, 'account_sid' => $account, 'use_inbound_webhook_on_number' => true,
    ]];
    foreach ($lines as $number => $sid) {
        $identity = ['sid' => $sid, 'account_sid' => $account, 'phone_number' => $number];
        $this->phoneUrl = "https://api.twilio.com/2010-04-01/Accounts/{$account}/IncomingPhoneNumbers/{$sid}.json";
        $this->senderUrl = $this->serviceUrl.'/PhoneNumbers/'.$sid;
        $records[$this->phoneUrl] = $identity + [
            'voice_url' => 'https://app.monumentalgrowth.co/api/webhooks/twilio/voice/inbound',
            'sms_url' => 'https://app.monumentalgrowth.co/api/webhooks/twilio/sms/inbound',
            'sms_method' => 'POST', 'voice_method' => 'POST', 'capabilities' => ['voice' => true, 'sms' => true],
            'friendly_name' => 'Private provider label',
        ];
        $records[$this->senderUrl] = $identity + ['service_sid' => $service];
    }
    $this->records = $records;
});

it('checks only the six configured lines and service on owner request and shows a masked result', function () {
    Http::fake($this->records);
    $this->actingAs(User::factory()->withRoleEverywhere(Role::Owner)->create());
    $component = Livewire::test('pages::settings.integrations')->assertSee('Check connection');
    Http::assertNothingSent();

    $component->call('checkTwilio')
        ->assertSee('All six lines verified')
        ->assertSee('Albuquerque · •••• 0101')
        ->assertSee('Four Corners · •••• 0106')
        ->assertDontSee('Private provider label')
        ->assertDontSee('fake-for-test')
        ->assertDontSee('+15055550101')
        ->assertDontSee(config('services.twilio.account_sid'))
        ->assertDontSee(config('services.twilio.key_sid'));

    Http::assertSentCount(13);
    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET' || ! isset($this->records[$request->url()]));
});

it('refuses the action without company integration access', function () {
    Http::fake();
    $this->actingAs(User::factory()->withRoleEverywhere(Role::CallCenterAgent)->create());
    Livewire::test('pages::settings.integrations')->call('checkTwilio')->assertForbidden();
    Http::assertNothingSent();
});

it('rejects an incomplete or ambiguous setup before any requests', function (string $scenario) {
    Http::fake();
    $settings = config('services.twilio');
    match ($scenario) {
        'missing secret' => $settings['key_secret'] = '',
        'missing lines' => $settings['four_corners'] = null,
        'invalid SID' => $settings['service_sid'] = '../services',
        'duplicate SID' => $settings['albuquerque']['+15055550101'] = $settings['four_corners']['+15055550103'],
        'duplicate line' => $settings['albuquerque'] = ['+15055550103' => 'PN'.str_repeat('9', 32), '+15055550102' => 'PN'.str_repeat('2', 32)],
    };
    config(['services.twilio' => $settings]);
    $this->artisan('backoffice:twilio-check')->assertFailed();
    Http::assertNothingSent();
})->with(['missing secret', 'missing lines', 'invalid SID', 'duplicate SID', 'duplicate line']);

it('does not verify a mismatched line or a routing override', function (string $resource, string $field, mixed $value) {
    $records = $this->records;
    $records[$this->{$resource}][$field] = $value;
    Http::fake($records);

    $result = app(TwilioConnection::class)->check();

    expect($result['verified'])->toBeFalse();
    expect(json_encode($result))->not->toContain('private.example');
})->with([
    ['phoneUrl', 'phone_number', '+15055550199'],
    ['phoneUrl', 'account_sid', 'another-account'],
    ['phoneUrl', 'voice_url', 'https://private.example'],
    ['phoneUrl', 'sms_method', 'GET'],
    ['phoneUrl', 'trunk_sid', 'another-trunk'],
    ['phoneUrl', 'voice_application_sid', 'another-application'],
    ['phoneUrl', 'sms_application_sid', 'another-application'],
    ['phoneUrl', 'capabilities', ['voice' => true, 'sms' => false]],
    ['senderUrl', 'service_sid', 'another-service'],
    ['senderUrl', 'sid', 'another-number'],
    ['serviceUrl', 'use_inbound_webhook_on_number', false],
]);

it('reports a failed check without exposing provider errors', function (int $status) {
    Http::fake([$this->serviceUrl => $status === 0 ? Http::failedConnection() : Http::response('private provider error', $status)] + $this->records);

    $this->artisan('backoffice:twilio-check')->doesntExpectOutputToContain('private provider error')->assertFailed();
})->with([0, 200, 302, 401, 403, 404, 429, 500]);
