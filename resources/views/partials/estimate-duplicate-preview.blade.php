@php($address = $copySource->lead->property?->address ?? $copySource->lead->inquiry_address)

<dl class="grid gap-4 text-[13px]" data-test="duplicate-estimate-preview">
    <div>
        <dt>{{ __('Status') }}</dt>
        <dd class="mt-1 rounded border border-(--quote-border) px-3 py-2 text-base">{{ __('Draft') }}</dd>
    </div>
    <div>
        <dt>{{ __('Date') }}</dt>
        <dd class="mt-1 rounded border border-(--quote-border) px-3 py-2 text-base">{{ now(config('app.display_timezone'))->format('M j, Y') }}</dd>
    </div>
    <div>
        <dt>{{ __('Job Address') }}</dt>
        <dd class="mt-1 min-h-15 whitespace-pre-line rounded border border-(--quote-border) px-3 py-2 text-base">{{ $address ?: __('No Job Address') }}</dd>
    </div>
</dl>
