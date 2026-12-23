@use('App\Support\Money')
@use('App\Support\Pricing\EstimateText')
{{ EstimateText::plain($introduction) }}

{{ __('View Estimate') }}
{!! $link !!}
{{ __('Use this private link to review your options and terms. It expires in 30 days or when the estimate changes. Please do not forward it.') }}

{{ $company }}
{{ __('Estimate #:number', ['number' => $number]) }}
{{ $client }}
{{ $property }}
@if (filled($preparedBy))
{{ __('Prepared by') }} · {{ $preparedBy }}
@endif

{{ $heading }}
{{ EstimateText::plain($description) }}
@foreach ($scope as $field => $value)
{{ __(\App\Models\Estimate::PRESENTATION_SCOPE[$field]) }}
{{ EstimateText::plain($value) }}
@endforeach
@foreach (['included' => __('Item'), 'added' => __('Options Added'), 'optional' => __('Options')] as $status => $title)
@if ($status === 'optional')
{{ __('Subtotal') }} {{ Money::format($priced->subtotalCents - $added, true) }}
@if ($added)
{{ __('Options Added') }} {{ Money::format($added, true) }}
@endif
@foreach ($priced->discounts as $discount)
@if ($discount['cents'] > 0)
{{ $discount['discount']->name }} −{{ Money::format($discount['cents'], true) }}
@endif
@endforeach
@if ($priced->taxCents)
{{ __('Tax') }} {{ Money::format($priced->taxCents, true) }}
@endif
{{ __('Total') }} {{ Money::format($priced->totalCents, true) }}

@endif
@continue(empty($rows[$status]))
{{ $title }}
@if ($status === 'optional')
{{ __('Not included in your total. Reply to request any of these options.') }}
@endif
@foreach ($rows[$status] as $row)
{{ $row['title'] }} {{ Money::format($row['cents'], true) }}
{{ EstimateText::plain($row['description']) }}
@endforeach

@endforeach

@if ($sharedFiles->isNotEmpty())
{{ __('Attachments') }}
@foreach ($sharedFiles as $file)
{{ $file->displayName() }}
@if (filled($file->estimate_title))
{{ $file->original_name }}
@endif
@if (filled($file->estimate_description))
{{ $file->estimate_description }}
@endif
@endforeach
@endif

{{ __('This estimate is unsigned. Reply to your estimator with any questions or changes.') }}
