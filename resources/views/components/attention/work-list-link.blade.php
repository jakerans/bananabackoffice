@props(['href', 'icon', 'label'])

<a href="{{ $href }}" wire:navigate
    class="group flex min-w-0 items-center gap-3 rounded-lg border border-zinc-200 bg-white p-3 text-sm text-ink transition-colors hover:border-wall-teal focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-wall-teal">
    <span class="rounded-lg bg-banana/20 p-2">
        <flux:icon :name="$icon" variant="mini" class="size-5" />
    </span>
    <span class="min-w-0 flex-1 wrap-anywhere">
        <span class="block font-semibold group-hover:underline">{{ $label }}</span>
        <span class="mt-0.5 block text-zinc-600">{{ $slot }}</span>
    </span>
    <flux:icon.chevron-right class="size-4 shrink-0 text-wall-teal" />
</a>
