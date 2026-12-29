@php
    $briefing = \App\Support\Attention\MorningBriefing::for(auth()->user());
    $assigned = collect($briefing['sections'])->firstWhere('title', 'Assigned to me');
    $compact = count($briefing['sections']) > 1;
    $icons = [
        'Assigned to me' => ['phone-arrow-down-left', 'phone', 'calendar-days', 'clock'],
        'Sales' => ['document-text', 'calendar-days', 'clipboard-document-check'],
        'Production' => ['clock', 'calculator', 'banknotes', 'gift'],
        'Your Locations' => ['exclamation-triangle', 'clipboard-document-list', 'bell', 'check-circle'],
    ];
    $colors = ['bg-red-100 text-red-700', 'bg-amber-100 text-amber-800', 'bg-violet-100 text-violet-700', 'bg-teal-100 text-teal-800'];
@endphp

<section class="flex min-w-0 flex-col rounded-xl border border-zinc-200 bg-card px-4 shadow-sm sm:px-5" aria-labelledby="briefing-heading" data-test="morning-briefing">
    <header class="flex min-h-14 flex-wrap items-center justify-between gap-2 border-b border-zinc-200 py-3">
        <h2 id="briefing-heading" class="font-nav text-base font-semibold tracking-tight text-ink">{{ __('Today’s priorities') }}</h2>
        @can(\App\Enums\Permission::ViewLeads)
            @if ($assigned)
                <a class="text-sm font-medium text-wall-teal hover:underline" href="{{ route('leads', ['view' => 'mine']) }}" wire:navigate>{{ __('My leads') }} ({{ array_sum(array_column($assigned['lines'], 'count')) }})</a>
            @else
                <a class="text-sm font-medium text-wall-teal hover:underline" href="{{ route('leads') }}" wire:navigate>{{ __('View leads') }}</a>
            @endif
        @else
            <a class="text-sm font-medium text-wall-teal hover:underline" href="#needs-attention">{{ __('View alerts') }}</a>
        @endcan
    </header>
    @foreach ($briefing['sections'] as $section)
        <section class="border-b border-zinc-200" data-test="briefing-{{ \Illuminate\Support\Str::slug($section['title']) }}">
            <h3 @class(['pt-2 text-xs font-medium text-zinc-600', 'sr-only' => ! $compact && $section['title'] !== 'Your Locations'])>{{ __($section['title']) }}</h3>
            <ul class="divide-y divide-zinc-200">
                @foreach ($section['lines'] as $line)
                    <li>
                        <a href="{{ $line['url'] }}" wire:navigate @class(['group flex items-center gap-3 text-sm text-ink hover:text-wall-teal', $compact ? 'min-h-10 py-1' : 'min-h-14 py-2'])>
                            <span class="grid size-8 shrink-0 place-items-center rounded-lg {{ $colors[$loop->index] }}">
                                <flux:icon :name="$icons[$section['title']][$loop->index]" class="size-4" />
                            </span>
                            <span class="min-w-4 text-center text-base font-semibold tabular-nums">{{ $line['count'] }}</span>
                            <span class="flex-1 group-hover:underline">{{ __($line['label']) }}</span>
                            <flux:icon.chevron-right class="size-4 shrink-0 text-zinc-500" />
                        </a>
                    </li>
                @endforeach
            </ul>
        </section>
    @endforeach
    <div class="my-auto py-3 text-sm text-zinc-600">
        <h3 class="font-medium text-ink">{{ __('Your briefing for :day', ['day' => $briefing['day']]) }}</h3>
        <p data-test="briefing-since">
            {{ trans_choice('{0} Nothing new for you since this morning|{1} One new item for you since this morning|[2,*] :count new items for you since this morning', $briefing['since']['new']) }}, {{ trans_choice('{0} none cleared.|{1} one cleared.|[2,*] :count cleared.', $briefing['since']['cleared']) }}
        </p>
    </div>
</section>
