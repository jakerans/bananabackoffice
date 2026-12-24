@props(['center', 'shell'])

<ul aria-label="{{ $center->label }}" @class([
    'ms-5 my-1 space-y-0.5 border-s border-zinc-300 ps-2',
    '[&_a[aria-current=page]]:shadow-[inset_3px_0_var(--color-banana)]' => $center->id === 'sales',
])>
    @foreach ($center->children as $section)
        @continue(! $shell->user()->canAny($section->permissions))
        @php
            $landing = $shell->landingFor($section);
            $active = $shell->isWithin($section);
        @endphp
        @continue($landing === null)

        <li>
            @if (! $section->isReachable())
                @if ($section->id === 'marketing.call_center')
                    <p class="px-2.5 pt-2 text-xs font-semibold text-zinc-600">{{ $section->label }}</p>
                @endif
                <x-shell.section-nav :$section :$shell :nested="false" />
            @else
                <a @if ($section->id === 'sales.estimates') data-estimates-link title="{{ $section->label }}" @endif
                    href="{{ $section->id === 'sales.estimates' ? $shell->estimateDirectoryUrl() : route($landing->route) }}" wire:navigate
                    @if ($active && $section->children === []) aria-current="page" @endif
                    @class([
                        'flex min-h-11 items-center rounded-md px-2.5 py-1.5 text-sm hover:bg-zinc-100 focus-visible:outline-2 focus-visible:outline-wall-teal lg:min-h-9',
                        'bg-wall-teal/10 font-bold text-ink' => $active,
                        'font-medium text-zinc-700' => ! $active,
                    ])>
                    @if ($section->id === 'sales.estimates')
                        <flux:icon.clipboard-document-list class="hidden size-5" variant="mini" />
                    @endif
                    {{ $section->label }}
                </a>
                @if ($active && $section->children !== [])
                    <x-shell.section-nav :$section :$shell />
                @endif
            @endif
        </li>
    @endforeach
</ul>
