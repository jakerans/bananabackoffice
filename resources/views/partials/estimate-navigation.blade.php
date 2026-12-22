<nav aria-label="{{ __('Main navigation') }}" class="estimate-nav flex flex-col gap-2" data-test="primary-navigation">
    @foreach ([
        ['Dashboard', 'squares-2x2', route('dashboard')],
        ['Estimates', 'clipboard-document-list', $directory],
        ['Sales visits', 'map', $shell->shortcutUrl('sales.workspace.today')],
        ['Contacts', 'users', $shell->shortcutUrl('shared.customers')],
        ['Leads', 'building-office', $shell->shortcutUrl('shared.leads')],
        ['Reports', 'chart-pie', $shell->shortcutUrl('sales.reports')],
        ['Calendar', 'calendar-days', $shell->shortcutUrl('sales.calendar')],
    ] as [$label, $icon, $href])
        @if ($href)
            <a href="{{ $href }}" wire:navigate @if ($label === 'Estimates') aria-current="location" @endif
                aria-label="{{ __($label) }}" title="{{ __($label) }}" class="flex min-h-[46px] items-center gap-5 rounded px-3 hover:bg-slate-100 aria-current:bg-slate-100">
                <flux:icon :name="$icon" variant="solid" class="size-5 shrink-0" />
                <span>{{ __($label) }}</span>
            </a>
        @endif
    @endforeach
</nav>
