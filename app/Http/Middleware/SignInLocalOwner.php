<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/** Opt in on a single-user Herd workstation. Never select an account from the request. */
final class SignInLocalOwner
{
    private const string ORIGIN = 'https://backoffice.test';

    private const string SIGNED_OUT = 'local_owner.signed_out';

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $email = config('auth.local_owner_email');
        if (! app()->environment('local') || ! is_string($email) || trim($email) === ''
            || config('auth.two_factor_required') !== false || config('app.url') !== self::ORIGIN
            || $request->getSchemeAndHttpHost() !== self::ORIGIN
            || ! in_array($request->server('REMOTE_ADDR'), ['127.0.0.1', '::1'], true)
            || $this->forwarded($request)) {
            return $next($request);
        }

        if ($request->routeIs('logout') && $request->isMethod('POST')) {
            $response = $next($request);
            $request->session()->put(self::SIGNED_OUT, true);

            return $response;
        }

        if (! $this->isPageVisit($request) || $request->session()->hasAny([self::SIGNED_OUT, 'login.id'])
            || $request->user() !== null || DB::connection()->getDriverName() !== 'sqlite') {
            return $next($request);
        }

        $owner = User::query()->usableOwners()->where('email', $email)->whereNull('two_factor_secret')->first();
        if ($owner !== null) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            Auth::guard('web')->login($owner);
            if ($request->routeIs('login')) {
                return redirect()->route('dashboard');
            }
        }

        return $next($request);
    }

    private function isPageVisit(Request $request): bool
    {
        if (! $request->isMethod('GET') || $request->expectsJson()
            || $request->header('Sec-Fetch-Mode') !== 'navigate'
            || $request->header('Sec-Fetch-Dest') !== 'document'
            || ! in_array($request->header('Sec-Fetch-Site'), ['none', 'same-origin'], true)) {
            return false;
        }

        $middleware = $request->route()?->gatherMiddleware() ?? [];

        return $request->routeIs('login') || (in_array('auth', $middleware, true) && in_array('verified', $middleware, true));
    }

    private function forwarded(Request $request): bool
    {
        foreach ($request->headers->keys() as $header) {
            if (in_array($header, ['forwarded', 'x-real-ip', 'via'], true) || str_starts_with($header, 'x-forwarded-')) {
                return true;
            }
        }

        return false;
    }
}
