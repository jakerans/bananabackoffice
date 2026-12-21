<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta name="referrer" content="no-referrer">
        @include('partials.head', ['title' => __('Estimate unavailable')])
    </head>
    <body class="bg-white text-ink">
        <main class="mx-auto max-w-lg space-y-4 px-6 py-20 text-center">
            <img class="mx-auto w-28" src="{{ asset('images/banana-painting-horizontal.png') }}" alt="{{ __('Banana Painting') }}">
            <h1 class="text-2xl font-semibold">{{ __('This estimate link is no longer available.') }}</h1>
            <p>{{ __('Please reply to your estimator for an updated link.') }}</p>
        </main>
    </body>
</html>
