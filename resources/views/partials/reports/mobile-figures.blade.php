{{-- Use the same headings, formatting and omissions as the desktop comparison. --}}
<article wire:key="{{ $rowKey }}" class="min-w-0 rounded-xl border border-zinc-200 bg-card px-4 pt-4 text-sm wrap-anywhere">
    <h3 class="font-nav text-base font-semibold text-ink">{{ $rowLabel }}</h3>
    <dl class="mt-3 grid grid-cols-2 gap-3 border-b border-zinc-200 pb-3 tabular-nums">
        @foreach (['sold', ...$highlights] as $key)
            <div wire:key="{{ $rowKey }}-{{ $key }}" @class(['col-span-2 flex items-baseline justify-between gap-3' => $loop->first])>
                <dt class="text-zinc-600">{{ $metrics[$key]['label'] }}</dt>
                <dd @class(['font-semibold text-ink', 'text-lg' => $loop->first])>{{ ($metrics[$key]['show'])($figures) }}</dd>
            </div>
        @endforeach
    </dl>
    <details>
        <summary class="cursor-pointer py-3 font-medium text-wall-teal">{{ __('More figures') }}<span class="sr-only"> · {{ $rowLabel }}</span></summary>
        <dl class="grid gap-2 pb-4 tabular-nums">
            @foreach (array_diff_key($metrics, array_flip(['sold', ...$highlights])) as $key => $metric)
                <div wire:key="{{ $rowKey }}-{{ $key }}" class="flex items-baseline justify-between gap-3">
                    <dt class="text-zinc-600">{{ $metric['label'] }}</dt>
                    <dd class="font-medium text-end text-ink">{{ ($metric['show'])($figures) }}</dd>
                </div>
            @endforeach
        </dl>
    </details>
</article>
