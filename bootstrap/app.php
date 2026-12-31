<?php

use App\Http\Middleware\ApplyImpersonation;
use App\Http\Middleware\EnsureStaffIsActive;
use App\Http\Middleware\RefuseAccountChangesWhileImpersonating;
use App\Http\Middleware\RequireTwoFactorForSensitiveRoles;
use App\Http\Middleware\SignInLocalOwner;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // In this order: decide who the request is served as, then check that person, then guard their sign-in details.
        $middleware->web(append: [
            SignInLocalOwner::class,
            ApplyImpersonation::class,
            EnsureStaffIsActive::class,
            RefuseAccountChangesWhileImpersonating::class,
            RequireTwoFactorForSensitiveRoles::class,
        ]);

        $middleware->prependToPriorityList(AuthenticatesRequests::class, SignInLocalOwner::class);

        // Both run after sign-in is checked and before a route looks up its records
        // or checks a permission, so nothing is ever worked out for the wrong person.
        $middleware->prependToPriorityList(SubstituteBindings::class, ApplyImpersonation::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, RefuseAccountChangesWhileImpersonating::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (HttpExceptionInterface $exception, Request $request): ?Response {
            $status = $exception->getStatusCode();
            if ($request->routeIs('customer.estimate', 'customer.estimate.file')
                && in_array($status, [403, 404, 410], true) && ! $request->expectsJson()) {
                return response()->view('errors.estimate-link', [], $status, ['Cache-Control' => 'private, no-store']);
            }

            return null;
        });

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
