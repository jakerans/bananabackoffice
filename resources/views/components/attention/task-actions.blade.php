@props(['task'])

<div {{ $attributes->class('flex min-w-0 flex-col items-start gap-1.5 text-sm font-medium text-wall-teal wrap-anywhere') }}>
    <a href="{{ $task['url'] }}" wire:navigate class="group inline-flex items-center gap-1 hover:underline">
        {{ $task['action'] }}
        <flux:icon.arrow-right class="size-4 shrink-0 transition-transform group-hover:translate-x-0.5" />
    </a>
    @isset($task['finishUrl'])
        <a href="{{ $task['finishUrl'] }}" wire:navigate class="hover:underline">{{ __('Mark crew work finished') }}</a>
    @endisset
    @foreach ($task['otherVisits'] ?? [] as $visit)
        <a href="{{ $visit['url'] }}" wire:navigate class="hover:underline">{{ $visit['action'] }} · {{ $visit['detail'] }}</a>
    @endforeach
    @foreach ($task['callbacks'] ?? [] as $callback)
        <a href="{{ $callback['url'] }}" wire:navigate class="hover:underline">{{ $callback['label'] }}</a>
    @endforeach
</div>
