@use(App\Models\Estimate)
@use(App\Support\Money)
@use(App\Support\Pricing\EstimateText)
@use(App\Support\Projects\EstimateWorkOrder)
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $title }} #{{ $number }}</title>
    <style>
        @page { margin: 38pt 47pt 50pt; }
        body { margin: 0; font: 9.5pt/1.4 "DejaVu Sans", sans-serif; color: #2e3b51; word-wrap: break-word; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        td { padding: 4pt 8pt; }
        td:last-child { text-align: right; }
        .head td { padding: 0 0 12pt; border-bottom: 1pt solid #d9dfe8; }
        h1 { font-size: 19pt; margin: 0; }
        h2 { font-size: 12pt; margin: 13pt 0 3pt; page-break-after: avoid; }
        p { margin: 0 0 5pt; }
        .bar { background: #2e3b51; color: white; page-break-after: avoid; }
        .tint { background: #eff3f7; font-weight: bold; }
        .card { border: .7pt solid #d9dfe8; margin: 8pt 0; }
        .body { padding: 0 8pt 6pt; color: #536076; white-space: pre-line; }
        .item { border-top: .7pt solid #d9dfe8; }
        .item td:first-child, .bar td:first-child { width: 72%; }
        .totals { page-break-inside: avoid; width: 51%; margin-left: 49%; }
        .totals td:first-child { width: 56%; }
        .total { font-size: 11pt; }
        .signature { page-break-inside: avoid; padding-top: 3pt; }
        .signature table { width: 63%; margin: 36pt 0 8pt; }
        .signature td { border-top: .7pt solid #adb7c4; padding: 4pt 0; text-align: left; color: #536076; font-size: 8pt; }
        .signature td:first-child { width: 65%; }
        .signature td.gap { width: 5%; border-top: none; }
        .lines { white-space: pre-line; }
        @unless (isset($work))
            body { color: #111111; }
            .head td { border-bottom: 3pt solid #ffd21f; }
            .bar { background: #111111; font-weight: bold; }
            .card, .item { border-color: #d6d3d1; }
            .body, .signature td { color: #57534e; }
            .tint { background: #f5f5f4; }
            .total { background: #fff2be; }
            .total td { border-bottom: 1.5pt solid #ffd21f; }
            .signature td { border-top-color: #57534e; }
            .signature { border-top: 1pt solid #d6d3d1; margin-top: 12pt; }
        @endunless
    </style>
</head>
<body>
    <table class="head">
        <tr>
            <td><img src="{{ $logoSource }}" width="135" alt="Banana Painting"><br>{{ $location }}</td>
            <td><h1>{{ $title }} #{{ $number }}</h1>{{ $optionName }} @isset($work) · {{ __('Draft') }} @endisset</td>
        </tr>
    </table>
    <h2>{{ $customer }}</h2>
    <p>{{ $address }}</p>

    @isset($work)
        <div class="card">
            <table class="bar"><tr><td>{{ __('Labor') }}</td><td>{{ EstimateWorkOrder::quantity($work->hours) }} {{ __('hrs') }}</td></tr></table>
            @foreach ($work->products as $name => $gallons)
                <table class="item"><tr><td>{{ $name }}</td><td>{{ ceil($gallons) }} {{ __('gal') }}</td></tr></table>
            @endforeach
        </div>
        @if ($productDescription)
            <h2>{{ __('Products') }}</h2>
            <div class="lines">{{ EstimateText::html($productDescription, links: false) }}</div>
        @endif
        @if ($instructions)
            <h2>{{ __('Crew instructions') }}</h2>
            <div class="lines">{{ $instructions }}</div>
        @endif
        @foreach ($work->areas as $area)
            <div class="card">
                <table class="bar"><tr><td>{{ $area['title'] }}</td><td>{{ $area['dimensions'] }}</td></tr></table>
                @if (filled($area['description'] ?? null))
                    <div class="body">{{ EstimateText::html($area['description'], links: false) }}</div>
                @endif
                @foreach ($area['rows'] as $row)
                    <table class="item"><tr><td><strong>{{ $row['label'] }}</strong> {{ $row['rate'] }}</td><td>{{ EstimateWorkOrder::quantity($row['hours']) }} {{ __('hrs') }}</td></tr></table>
                    @php
                        $details = array_filter([
                            $row['detail'],
                            $row['coats'] !== null ? __('Coats: :number', ['number' => $row['coats']]) : null,
                            $row['prep'] ? __('Prep: :hours hrs', ['hours' => EstimateWorkOrder::quantity($row['prep'])]) : null,
                        ]);
                    @endphp
                    @if ($details)
                        <div class="body">{{ implode(' · ', $details) }}</div>
                    @endif
                    @foreach ($row['products'] as $product)
                        <div class="body">{{ $product['name'] }} · {{ EstimateWorkOrder::quantity($product['gallons']) }} {{ __('gal') }}</div>
                    @endforeach
                @endforeach
            </div>
        @endforeach
    @else
        @if ($description)
            <div class="lines">{{ EstimateText::html($description, links: false) }}</div>
        @endif
        @foreach ($scope as $key => $text)
            <h2>{{ __(Estimate::PRESENTATION_SCOPE[$key]) }}</h2>
            <div class="lines">{{ $text }}</div>
        @endforeach
        @foreach (['included' => __('Item'), 'added' => __('Added options'), 'optional' => __('Options')] as $key => $label)
            @if ($rows[$key])
                <div class="card">
                    @if ($key === 'optional')
                        <table class="tint"><tr><td>{{ $label }}</td><td>{{ __('Not included in your total.') }}</td></tr></table>
                    @else
                        <table class="bar"><tr><td>{{ $label }}</td><td>$</td></tr></table>
                    @endif
                    @foreach ($rows[$key] as $row)
                        <table class="item"><tr><td><strong>{{ $row['title'] }}</strong></td><td>{{ Money::format($row['cents'], true) }}</td></tr></table>
                        @if ($row['description'])
                            <div class="body">{{ EstimateText::html($row['description'], links: false) }}</div>
                        @endif
                    @endforeach
                </div>
            @endif
            @if ($key === 'added')
                <table class="totals">
                    <tr><td>{{ __('Subtotal') }}</td><td>{{ Money::format($priced->subtotalCents, true) }}</td></tr>
                    @foreach ($priced->discounts as $discount)
                        <tr><td>{{ $discount['discount']->name }}</td><td>−{{ Money::format($discount['cents'], true) }}</td></tr>
                    @endforeach
                    @if ($priced->taxCents)
                        <tr><td>{{ __('Tax') }}</td><td>{{ Money::format($priced->taxCents, true) }}</td></tr>
                    @endif
                    <tr class="tint total"><td>{{ __('Total') }}</td><td>{{ Money::format($priced->totalCents, true) }}</td></tr>
                    @if ($deposit)
                        <tr><td>{{ __('Deposit') }}</td><td>{{ Money::format($deposit, true) }}</td></tr>
                    @endif
                </table>
            @endif
        @endforeach

        @if ($terms)
            <h2>{{ $terms->title }}</h2>
            <div class="lines">{{ $terms->body }}</div>
        @endif
        <div class="signature">
            @foreach ([__('Estimator Signature'), __('Customer Signature')] as $label)
                <table><tr><td>{{ $label }}</td><td class="gap"></td><td>{{ __('Date') }}</td></tr></table>
            @endforeach
            {{ __('Estimate #:number for :customer', ['number' => $number, 'customer' => $customer]) }}<br>
            {{ __('Total value: :amount', ['amount' => Money::format($priced->totalCents, true)]) }}
        </div>
    @endisset
</body>
</html>
