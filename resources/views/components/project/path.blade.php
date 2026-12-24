@props(['path'])

<details class="rounded-xl border border-zinc-200 bg-card p-4" data-test="project-path">
    <summary class="cursor-pointer text-sm font-semibold text-wall-teal">
        {{ __('Job milestones') }} · {{ __(':done of :all steps done through financial close.', ['done' => $path->done(), 'all' => $path->needed()]) }}
    </summary>
    <ol class="mt-4 grid gap-2 text-sm sm:grid-cols-2">
        @foreach ($path->steps as $step)
            <li class="flex items-center gap-2" data-test="project-path-step" data-step="{{ $step['key'] }}" data-done="{{ $step['done'] ? 'yes' : 'no' }}">
                @if ($step['done'])
                    <flux:icon.check-circle variant="micro" class="text-emerald-700" />
                    <span class="sr-only">{{ __('Done') }}</span>
                @else
                    <span aria-hidden="true" class="size-4 rounded-full border-2 border-zinc-300"></span>
                    <span class="sr-only">{{ __('Pending') }}</span>
                @endif
                {{ $step['label'] }}@if (! $step['needed'] && ! $step['done']) {{ __('(any time)') }}@endif
            </li>
        @endforeach
    </ol>
</details>
