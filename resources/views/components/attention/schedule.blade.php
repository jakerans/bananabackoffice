@props(['visits', 'crews', 'location'])

<section class="flex min-w-0 flex-col rounded-xl border border-zinc-200 bg-card px-4 shadow-sm sm:px-5" aria-labelledby="schedule-heading">
    <header class="flex min-h-14 flex-wrap items-center justify-between gap-2 border-b border-zinc-200 py-3">
        <h2 id="schedule-heading" class="font-nav text-base font-semibold tracking-tight text-ink">{{ __('Today’s schedule') }}</h2>
        @can(\App\Enums\Permission::SalesAccess)
            <a href="{{ route('sales.calendar') }}" wire:navigate class="flex items-center gap-1 text-sm font-medium text-wall-teal hover:underline">
                <flux:icon.calendar-days class="size-4" />
                {{ __('Calendar') }}
            </a>
        @elsecan(\App\Enums\Permission::ProductionAccess)
            <a href="{{ route('production.workspace', ['location' => $location?->id]) }}" wire:navigate class="text-sm font-medium text-wall-teal hover:underline">{{ __('View jobs') }}</a>
        @endcan
    </header>
    @if ($crews !== [] || $visits->isNotEmpty())
        <ul class="divide-y divide-zinc-200 text-sm text-ink">
            @foreach ($crews as $crew)
                <li>
                    <a href="{{ $crew['url'] }}" wire:navigate class="group flex items-center gap-3 py-4">
                        <span class="w-20 shrink-0 text-xs font-medium tabular-nums">{{ $crew['date'] }}</span>
                        <span class="flex min-w-0 flex-1 flex-col gap-0.5 border-l-3 border-teal-600 pl-3 wrap-anywhere">
                            <span class="font-semibold group-hover:text-wall-teal group-hover:underline">{{ __('Crew start') }} @if ($crew['crew']) · {{ $crew['crew'] }} @endif</span>
                            <span class="text-xs text-zinc-600">{{ $crew['customer'] }} · {{ $crew['package'] }} · {{ $crew['location'] }}</span>
                        </span>
                        <span class="grid size-7 shrink-0 place-items-center rounded-full bg-teal-100 text-xs font-semibold text-teal-800">
                            @if ($crew['crew'])
                                {{ Str::limit(Str::initials($crew['crew'], true), 2, '') }}
                            @else
                                <flux:icon.user-group class="size-4" />
                            @endif
                        </span>
                    </a>
                </li>
            @endforeach
            @foreach ($visits as $task)
                <li class="flex items-center gap-3 py-4">
                    <span class="w-20 shrink-0 text-xs font-medium tabular-nums" title="{{ $task['detail'] }}">
                        <span class="sr-only">{{ $task['detail'] }}</span>
                        <span aria-hidden="true">{{ $task['visit']['time'] }}</span>
                    </span>
                    <div class="flex min-w-0 flex-1 flex-col gap-0.5 border-l-3 border-violet-400 pl-3 wrap-anywhere">
                        <p class="font-semibold">{{ $task['visit']['label'] }}</p>
                        <p class="text-xs text-zinc-600">
                            <a href="{{ $task['customerUrl'] }}" wire:navigate class="hover:text-wall-teal hover:underline">{{ $task['customer'] }}</a>
                            · {{ $task['visit']['location'] }}
                        </p>
                        <x-attention.task-actions :task="$task" />
                    </div>
                    <span class="grid size-7 shrink-0 place-items-center rounded-full bg-violet-100 text-xs font-semibold text-violet-800" title="{{ auth()->user()->name }}">{{ auth()->user()->initials() }}</span>
                </li>
            @endforeach
        </ul>
    @else
        <div class="flex flex-1 flex-col items-center justify-center gap-2 py-8 text-center text-sm text-zinc-600">
            <flux:icon.calendar-days class="size-7 text-wall-teal" />
            {{ __('No visits or crew starts left on your schedule today.') }}
        </div>
    @endif
</section>
