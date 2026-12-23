@use('App\Support\Money')
@use('App\Support\Pricing\EstimateText')
<!doctype html>
<html lang="en">
<body style="margin:0;padding:20px 10px;background:#fff8e8;font:15px/1.5 Arial,sans-serif;color:#111111">
<div style="margin:0 auto 28px;text-align:center">
    <img src="{{ asset('images/banana-painting-horizontal.png') }}" alt="{{ __('Banana Painting') }}" width="200" style="max-width:80%;height:auto">
</div>
<div style="margin:0 auto;max-width:450px;background:#fffcf4;border:1px solid #e7e5e4;border-top:7px solid #ffd21f;border-bottom:7px solid #ffd21f;padding:32px 4%;border-radius:12px">
    <div style="white-space:pre-line">{{ EstimateText::html($introduction) }}</div>
    <p style="margin:32px 0;padding-bottom:30px;border-bottom:1px solid #e7e5e4"><a style="display:block;text-align:center;background:#ffd21f;padding:11px 16px;color:#111;text-decoration:none;border-radius:8px;font-weight:bold" href="{{ $link }}">{{ __('View Estimate') }}</a></p>
    <p style="color:#57534e;font-size:13px">{{ __('Use this private link to review your options and terms. It expires in 30 days or when the estimate changes. Please do not forward it.') }}</p>
    <div style="margin-top:24px;border-top:4px solid #ffd21f;padding:16px 0">
        <strong>{{ $company }}</strong>
        <h1 style="margin:4px 0;font-size:22px">{{ __('Estimate #:number', ['number' => $number]) }}</h1>
        {{ $client }}<br>{{ $property }}
        @if (filled($preparedBy))<br>{{ __('Prepared by') }} · {{ $preparedBy }}@endif
    </div>
    @if ($heading)<h2>{{ $heading }}</h2>@endif
    @if ($description)<div style="white-space:pre-line">{{ EstimateText::html($description) }}</div>@endif
    @foreach ($scope as $field => $value)
        <h3>{{ __(\App\Models\Estimate::PRESENTATION_SCOPE[$field]) }}</h3>
        <div style="white-space:pre-line">{{ EstimateText::html($value, false) }}</div>
    @endforeach
    @foreach (['included' => __('Item'), 'added' => __('Options Added'), 'optional' => __('Options')] as $status => $title)
        @if ($status === 'optional')
            <table style="margin:18px 0 24px auto;width:100%;max-width:380px" cellpadding="9">
                <tr><td>{{ __('Subtotal') }}</td><td align="right">{{ Money::format($priced->subtotalCents - $added, true) }}</td></tr>
                @if ($added)
                    <tr><td>{{ __('Options Added') }}</td><td align="right">{{ Money::format($added, true) }}</td></tr>
                @endif
                @foreach ($priced->discounts as $discount)
                    @if ($discount['cents'] > 0)
                        <tr><td>{{ $discount['discount']->name }}</td><td align="right">−{{ Money::format($discount['cents'], true) }}</td></tr>
                    @endif
                @endforeach
                @if ($priced->taxCents)
                    <tr><td>{{ __('Tax') }}</td><td align="right">{{ Money::format($priced->taxCents, true) }}</td></tr>
                @endif
                <tr style="background:#fff2be;font-size:18px;font-weight:bold"><td>{{ __('Total') }}</td><td align="right">{{ Money::format($priced->totalCents, true) }}</td></tr>
            </table>
        @endif
        @continue(empty($rows[$status]))
        <table width="100%" cellspacing="0" cellpadding="12" style="margin:16px 0;background:white;border:1px solid #e7e5e4;border-radius:8px">
            <tr style="{{ $status === 'included' ? 'background:#111111;color:white' : 'background:#f5f5f4' }}">
                <th align="left" colspan="2">{{ $title }}
                    @if ($status === 'optional')
                        <div style="font-weight:normal">{{ __('Not included in your total. Reply to request any of these options.') }}</div>
                    @endif
                </th>
            </tr>
            @foreach ($rows[$status] as $row)
                <tr>
                    <td><strong>{{ $row['title'] }}</strong><div style="white-space:pre-line">{{ EstimateText::html($row['description']) }}</div></td>
                    <td align="right" valign="top">{{ Money::format($row['cents'], true) }}</td>
                </tr>
            @endforeach
        </table>
    @endforeach
    @if ($sharedFiles->isNotEmpty())
        <h3>{{ __('Attachments') }}</h3>
        @foreach ($sharedFiles as $file)
            <p style="overflow-wrap:anywhere">
                <strong>{{ $file->displayName() }}</strong>
                @if (filled($file->estimate_title))<br>{{ $file->original_name }}@endif
                @if (filled($file->estimate_description))<br><span style="white-space:pre-line">{{ $file->estimate_description }}</span>@endif
            </p>
        @endforeach
    @endif
    <p>{{ __('This estimate is unsigned. Reply to your estimator with any questions or changes.') }}</p>
</div>
</body>
</html>
