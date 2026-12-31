<?php

use App\Enums\Role;
use App\Models\Location;
use App\Models\User;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    Location::factory()->create();
    $this->owner = User::factory()->withRoleEverywhere(Role::Owner)->create();
    $this->origin = 'https://backoffice.test';
    app()->detectEnvironment(fn () => 'local');
    config([
        'app.url' => $this->origin,
        'auth.local_owner_email' => $this->owner->email,
        'auth.two_factor_required' => false,
    ]);
    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
        ->withHeaders(['Sec-Fetch-Mode' => 'navigate', 'Sec-Fetch-Site' => 'none', 'Sec-Fetch-Dest' => 'document']);
});

test('a local page visit signs in only the configured owner on SQLite and keeps password confirmation', function () {
    User::factory()->withRoleEverywhere(Role::Owner)->create();
    $response = $this->get($this->origin.'/settings/locations/territories');
    if (DB::connection()->getDriverName() !== 'sqlite') {
        $response->assertRedirect(route('login'));
        $this->assertGuest();

        return;
    }
    $response->assertOk()->assertSee('Territory Manager');
    $this->assertAuthenticatedAs($this->owner);
    $this->get($this->origin.'/settings/security')->assertRedirect(route('password.confirm'));
});

test('local sign in cannot open hosted environments or untrusted browser requests', function (string $condition) {
    $url = $this->origin.'/dashboard';
    match ($condition) {
        'production','staging' => app()->detectEnvironment(fn () => $condition),
        'not configured' => config(['auth.local_owner_email' => null]),
        'hosted origin' => config(['app.url' => 'https://staging.example.test']),
        'http' => $url = 'http://backoffice.test/dashboard',
        'wrong host' => $url = 'https://another.test/dashboard',
        'remote' => $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.12']),
        'proxy' => $this->withHeader('X-Forwarded-For', '127.0.0.1'),
        'cross site' => $this->withHeader('Sec-Fetch-Site', 'cross-site'),
        'frame' => $this->withHeader('Sec-Fetch-Dest', 'iframe'),
        'background' => $this->withHeader('Sec-Fetch-Mode', 'cors'),
        'required mfa' => config(['auth.two_factor_required' => true]),
        'pending mfa' => $this->withSession(['login.id' => $this->owner->id]),
        'enrolled mfa' => $this->owner->forceFill(['two_factor_secret' => encrypt('test')])->save(),
        'inactive' => $this->owner->forceFill(['is_active' => false])->save(),
        'unverified' => $this->owner->forceFill(['email_verified_at' => null])->save(),
        'not an owner' => config(['auth.local_owner_email' => User::factory()->create()->email]),
    };
    $this->get($url)->assertRedirect();
    $this->assertGuest();
})->with(['production', 'staging', 'not configured', 'hosted origin', 'http', 'wrong host', 'remote', 'proxy', 'cross site', 'frame', 'background', 'required mfa', 'pending mfa', 'enrolled mfa', 'inactive', 'unverified', 'not an owner']);

test('a public visit and an existing staff session never become owner sessions', function () {
    $this->get($this->origin.'/legal/privacy')->assertOk();
    $this->assertGuest();
    $staff = User::factory()->withRoleEverywhere(Role::CallCenterAgent)->create();
    $this->actingAs($staff)->get($this->origin.'/dashboard')->assertOk();
    $this->assertAuthenticatedAs($staff);
});

test('explicit local sign out remains effective on the next page visit', function () {
    $this->actingAs($this->owner)->withSession(['_token' => 'testing'])
        ->post($this->origin.'/logout', ['_token' => 'testing'])->assertRedirect();
    $this->get($this->origin.'/dashboard')->assertRedirect(route('login'));
    $this->assertGuest();
});
