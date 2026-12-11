<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <title>{{ __('Work order') }} · {{ $order->package->name }} · Banana Painting</title>
        <meta name="author" content="Banana Painting">
        <style>
            @page { margin: 0.55in 0.65in; }
            body { margin: 0; }
            {!! $documentStyles !!}
        </style>
    </head>
    <body>
        @include('partials.work-order-document', ['pdfCopy' => true])
    </body>
</html>
