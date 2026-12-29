<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta name="referrer" content="no-referrer">
        @include('partials.head', ['title' => __('Estimate unavailable')])
    </head>
    <body class="grid min-h-dvh place-items-center bg-cream px-4 py-10 text-ink">
        <main class="homeowner-offer w-full max-w-lg space-y-5 text-center">
            <img class="mx-auto w-36" src="{{ asset('images/banana-painting-horizontal.png') }}" alt="{{ __('Banana Painting') }}">
            <h1 class="homeowner-heading">{{ __('This estimate link is no longer available.') }}</h1>
            <p class="text-zinc-600">{{ __('Please reply to your estimator for an updated link.') }}</p>
        </main>
    </body>
</html>
