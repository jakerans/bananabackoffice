@use('App\Support\Money')
@use('App\Support\Pricing\EstimateText')

@php
    $agreement = $estimate->proposal?->agreement;
    $timezone = config('app.display_timezone');
@endphp
<ol class="mt-4 ms-3.5 space-y-4 border-s border-slate-200 ps-6 text-sm wrap-anywhere">
    @if ($agreement && $agreement->estimate_id === $estimate->id && $agreement->lead_id === $estimate->lead_id)
        <li class="relative" data-test="activity-accepted">
            <flux:icon.check-circle class="absolute top-0 -left-10 size-8 rounded-full bg-teal-600 p-1.5 text-white" />
            <p class="font-medium">{{ __('Estimate was Accepted') }}</p>
            <a href="{{ route('leads.agreement', [$estimate->lead_id, $agreement]) }}" wire:navigate
                class="my-1 block rounded border border-slate-200 bg-slate-50 p-1 hover:border-blue-500" aria-label="{{ __('View signed agreement') }}">
                @if ($agreement->hasTypedSignature())
                    <span class="block break-words font-serif text-xl italic" data-test="typed-signature">{{ $agreement->signer_name }}</span>
                    <span class="text-xs text-slate-600">{{ __('Typed signature') }}</span>
                @else
                    <svg class="h-12 max-w-full" viewBox="0 0 {{ \App\Models\Agreement::SIGNATURE_WIDTH }} {{ \App\Models\Agreement::SIGNATURE_HEIGHT }}" aria-hidden="true">
                        <path d="{{ $agreement->signaturePath() }}" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" />
                    </svg>
                @endif
            </a>
            <div>{{ Money::format($agreement->total_cents, true) }}</div>
            <time class="text-xs text-slate-500">{{ $agreement->signed_at->timezone($timezone)->format('M j, Y g:i a') }}</time>
        </li>
    @endif
    @foreach ($this->emailHistory as $attempt)
        @if ($attempt->declined_at)
            <li wire:key="declined-{{ $attempt->id }}" class="relative" data-test="activity-declined">
                <flux:icon.x-circle class="absolute top-0 -left-10 size-8 rounded-full bg-red-50 p-1.5 text-red-600" />
                <p class="font-medium">{{ __('Estimate was Declined') }}</p>
                <time class="text-xs text-slate-500">{{ $attempt->declined_at->timezone($timezone)->format('M j, Y g:i a') }}</time>
            </li>
        @endif
        @if ($attempt->opened_at)
            <li wire:key="opened-{{ $attempt->id }}" class="relative">
                <flux:icon.eye class="absolute top-0 -left-10 size-8 rounded-full bg-slate-100 p-2 text-slate-600" />
                <p class="font-medium">{{ __('Estimate was Viewed') }}</p>
                <time class="text-xs text-slate-500" title="{{ __('First link request, including automated email checks') }}">{{ $attempt->opened_at->timezone($timezone)->format('M j, Y g:i a') }}</time>
            </li>
        @endif
        <li wire:key="delivery-{{ $attempt->id }}" class="relative">
            <span class="absolute top-0 -left-10 grid size-8 place-items-center rounded-full bg-teal-600 text-xs font-medium text-white">{{ $attempt->sender?->initials() ?? '–' }}</span>
            <p class="font-medium">{{ $attempt->status() }}</p>
            @if ($attempt->message && auth()->user()->can('manageProposals', $estimate->lead))
                <details class="my-1 rounded border border-slate-200 bg-slate-50" data-test="activity-message">
                    <summary class="cursor-pointer px-2 py-1 font-medium">{{ __('View Message') }}</summary>
                    <div class="space-y-2 border-t border-slate-200 bg-white p-2">
                        <p>{{ __('To') }} {{ $attempt->to_address }}</p>
                        <p class="font-medium">{{ $attempt->message['subject'] }}</p>
                        <div class="estimate-prose">{{ EstimateText::html($attempt->message['body']) }}</div>
                        @foreach ($attempt->message['files'] as $filename)
                            <p><flux:icon.paper-clip variant="micro" class="inline" /> {{ $filename }}</p>
                        @endforeach
                    </div>
                </details>
                <div>{{ Money::format($attempt->message['total'], true) }}</div>
            @elseif ($attempt->to_address)
                <p>{{ $attempt->to_address }}</p>
            @endif
            <time class="text-xs text-slate-500">{{ $attempt->created_at->timezone($timezone)->format('M j, Y g:i a') }}</time>
        </li>
    @endforeach
    @if ($estimate->proposal)
        <li>{{ __('Presented') }} <span class="text-slate-500">· {{ $status }}</span></li>
    @endif
    <li>{{ __('Last saved') }}<br><span class="text-slate-500">{{ $estimate->updated_at?->timezone($timezone)->format('M j, Y g:i a') }}</span></li>
    <li>{{ __('Created by :name', ['name' => $estimate->created_by_name]) }}<br><span class="text-slate-500">{{ $estimate->created_at?->timezone($timezone)->format('M j, Y') }}</span></li>
</ol>
