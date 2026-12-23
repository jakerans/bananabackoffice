@use('App\Support\Money')
@use('App\Support\Pricing\EstimateText')

@php
    $agreement = $estimate->proposal?->agreement;
    $timezone = config('app.display_timezone');
    $placement = ($expanded ?? false) ? 'panel' : 'sidebar';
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
    @elseif (! $agreement && $estimate->isSettled() && $estimate->proposal->result_at)
        <li class="relative" data-test="activity-staff-result">
            <span aria-hidden="true" class="absolute top-0 -left-10 grid size-8 place-items-center rounded-full bg-slate-700 text-xs font-medium text-white">{{ \Illuminate\Support\Str::substr(\Illuminate\Support\Str::initials((string) $estimate->proposal->result_by_name, true), 0, 2) }}</span>
            <p class="font-medium"><span class="me-1 inline-block size-2 rounded-full {{ $statusColor }}"></span>{{ __('Status changed to :status', ['status' => $status]) }}</p>
            <p class="text-xs text-slate-600">{{ __('Recorded by :name', ['name' => $estimate->proposal->result_by_name ?? __('Unknown')]) }}</p>
            @if (filled($estimate->proposal->result_note) && auth()->user()->can('manageProposals', $estimate->lead))
                <p class="my-1 rounded border border-slate-200 bg-slate-50 p-2 whitespace-pre-line">{{ $estimate->proposal->result_note }}</p>
            @endif
            @if ($estimate->proposal->sold_cents !== null)
                <div>{{ Money::format($estimate->proposal->sold_cents, true) }}</div>
            @endif
            <time class="text-xs text-slate-500">{{ $estimate->proposal->result_at->timezone($timezone)->format('M j, Y g:i a') }}</time>
        </li>
    @endif
    @foreach ($this->emailHistory as $attempt)
        @if ($attempt->declined_at)
            <li wire:key="{{ $placement }}-declined-{{ $attempt->id }}" class="relative" data-test="activity-declined">
                <flux:icon.x-circle class="absolute top-0 -left-10 size-8 rounded-full bg-red-50 p-1.5 text-red-600" />
                <p class="font-medium">{{ __('Estimate was Declined') }}</p>
                @if ($attempt->decline_reason !== null)
                    <p class="mt-1 text-sm whitespace-pre-line wrap-anywhere">{{ $attempt->decline_reason }}</p>
                @endif
                <time class="text-xs text-slate-500">{{ $attempt->declined_at->timezone($timezone)->format('M j, Y g:i a') }}</time>
            </li>
        @endif
        @if ($attempt->opened_at)
            <li wire:key="{{ $placement }}-opened-{{ $attempt->id }}" class="relative">
                <flux:icon.eye class="absolute top-0 -left-10 size-8 rounded-full bg-slate-100 p-2 text-slate-600" />
                <p class="font-medium">{{ __('Estimate was Viewed') }}</p>
                <time class="text-xs text-slate-500" title="{{ __('First link request, including automated email checks') }}">{{ $attempt->opened_at->timezone($timezone)->format('M j, Y g:i a') }}</time>
            </li>
        @endif
        <li wire:key="{{ $placement }}-delivery-{{ $attempt->id }}" class="relative">
            <span class="absolute top-0 -left-10 grid size-8 place-items-center rounded-full bg-teal-600 text-xs font-medium text-white">{{ $attempt->sender?->initials() ?? '–' }}</span>
            <p class="font-medium">{{ $attempt->status() }}</p>
            @if ($attempt->message && auth()->user()->can('manageProposals', $estimate->lead))
                <details class="my-1 rounded border border-slate-200 bg-slate-50" data-test="activity-message">
                    <summary class="cursor-pointer px-2 py-1 font-medium">{{ __('View Message') }}</summary>
                    <div class="space-y-2 border-t border-slate-200 bg-white p-2">
                        <p>{{ __('To') }} {{ $attempt->to_address }}</p>
                        <p class="font-medium">{{ $attempt->message['subject'] }}</p>
                        <div class="estimate-prose">{{ EstimateText::html($attempt->message['body']) }}</div>
                        @foreach ($attempt->message['files'] as $index => $filename)
                            @php($caption = $attempt->message['captions'][$index] ?? null)
                            <p>
                                <flux:icon.paper-clip variant="micro" class="inline" /> {{ $caption['title'] ?? $filename }}
                                @if (filled($caption['title'] ?? null))
                                    <span class="block text-xs text-slate-500">{{ $filename }}</span>
                                @endif
                                @if (filled($caption['description'] ?? null))
                                    <span class="block whitespace-pre-line">{{ $caption['description'] }}</span>
                                @endif
                            </p>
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
    @if ($estimate->updated_at?->gt($estimate->created_at))
        <li>
            <div class="font-medium">{{ __('Last saved') }}</div>
            <div class="text-slate-500" title="{{ __('Current estimate') }}">{{ Money::format($this->option->total_cents, true) }}</div>
            <time class="text-xs text-slate-500">{{ $estimate->updated_at->timezone($timezone)->format('M j, Y g:i a') }}</time>
        </li>
    @endif
    <li class="relative">
        <time class="mb-3 block -ms-6 bg-white text-xs text-slate-500">{{ $estimate->created_at?->timezone($timezone)->format('M j, Y') }}</time>
        <span class="absolute -left-10 grid size-8 place-items-center rounded-full bg-slate-700 text-xs font-medium text-white" title="{{ $estimate->created_by_name }}">{{ \Illuminate\Support\Str::substr(\Illuminate\Support\Str::initials((string) $estimate->created_by_name, true), 0, 2) }}</span>
        <p class="font-medium"><span class="me-1 inline-block size-2 rounded-full bg-zinc-400"></span>{{ __('Created') }}<span class="sr-only"> {{ __('by :name', ['name' => $estimate->created_by_name]) }}</span></p>
        @if ($estimate->created_at?->equalTo($estimate->updated_at))
            <div class="text-slate-500" title="{{ __('Current estimate') }}">{{ Money::format($this->option->total_cents, true) }}</div>
        @endif
        <time class="text-xs text-slate-500">{{ $estimate->created_at?->timezone($timezone)->format('h:ia') }}</time>
    </li>
</ol>
