@props(['project'])
@php
    $signed = $project->proposal->agreement?->details ?? [];
    $handoff = $project->handoff;
    $salesNotes = $handoff === null ? [] : \App\Support\Projects\HandoffReview::salesNotes($handoff, $signed);

    $sources = [
        'signed' => [
            'heading' => __('Signed agreement'), 'empty' => __('No signed scope recorded.'),
            'fields' => [
                __('Included work') => \App\Support\Projects\HandoffDraft::signedScope($signed),
                __('Excluded work') => $signed['scope']['exclusions'] ?? null,
                __('Preparation and protection') => $signed['scope']['preparation'] ?? null,
                __('Project overview shared by all options') => $signed['scope']['recap'] ?? null,
            ],
        ],
        'sales' => [
            'heading' => __('Sales handoff'), 'empty' => __('No Sales handoff notes recorded.'),
            'fields' => [
                __('Included work') => $salesNotes['included_scope'] ?? null,
                __('Excluded work') => $salesNotes['exclusions'] ?? null,
                __('Crew prep') => $salesNotes['condition_prep'] ?? null,
                __('Access') => $handoff?->access,
                __('Customer priorities') => $handoff?->customer_priorities,
                __('Colors') => $handoff === null ? null : trim(__($handoff->colors_status->label())."\n".$handoff->colors_details),
                __('Other notes') => $handoff?->other_notes,
            ],
        ],
    ];
@endphp

<details class="w-full rounded-lg border border-zinc-200 p-4 text-sm text-ink" data-test="welcome-call-brief" @if ($project->welcome_call_on === null) open @endif>
    <summary class="cursor-pointer font-semibold">{{ $project->welcome_call_on === null ? __('Welcome call brief') : __('Review welcome call details') }}</summary>

    @if (filled($handoff?->promises) || filled($handoff?->timing))
        <dl class="mt-3 grid gap-3 sm:grid-cols-2">
            @if (filled($handoff?->promises))
                <div>
                    <dt class="font-medium">{{ __('Sales promises') }}</dt>
                    <dd class="whitespace-pre-line break-words">{{ $handoff->promises }}</dd>
                </div>
            @endif
            @if (filled($handoff?->timing))
                <div>
                    <dt class="font-medium">{{ __('Sales timing notes') }}</dt>
                    <dd class="whitespace-pre-line break-words">{{ $handoff->timing }}</dd>
                </div>
            @endif
        </dl>
    @endif

    @if ($slot->isNotEmpty())
        <div class="mt-3">{{ $slot }}</div>
    @endif

    <dl class="mt-3">
        <div>
            <dt class="font-medium">{{ __('Production’s rough start window') }}</dt>
            <dd>
                @if ($project->timeframe_earliest !== null && $project->timeframe_latest !== null)
                    {{ __('Estimated start between :from and :to.', ['from' => $project->timeframe_earliest->format('M j, Y'), 'to' => $project->timeframe_latest->format('M j, Y')]) }}
                    @if (filled($project->timeframe_note))
                        <span class="block whitespace-pre-line break-words">{{ $project->timeframe_note }}</span>
                    @endif
                    <span class="block">{{ __('Confirm with the customer that the earliest and latest start dates still work.') }}</span>
                @else
                    {{ __('No rough start window recorded.') }}
                    <span class="block">{{ __('What’s the earliest day we could start, and the latest day that would work for you?') }}</span>
                @endif
            </dd>
        </div>
    </dl>

    <div @class(['mt-3 grid gap-3 border-t border-zinc-200 pt-3', 'sm:grid-cols-2' => $signed !== []])>
        @if ($signed === [])
            <p class="text-zinc-600">{{ __('No signed scope recorded.') }}</p>
        @endif
        @foreach ($sources as $key => $source)
            @continue($key === 'signed' && $signed === [])
            <section wire:key="welcome-scope-{{ $project->id }}-{{ $key }}">
                <flux:heading level="3">{{ $source['heading'] }}</flux:heading>
                @if ($fields = array_filter($source['fields'], filled(...)))
                    <dl @class(['mt-2 grid gap-2', 'sm:grid-cols-2 sm:gap-x-4' => $signed === []])>
                        @foreach ($fields as $label => $text)
                            <div wire:key="welcome-{{ $project->id }}-{{ $key }}-{{ $label }}">
                                <dt class="text-zinc-600">{{ $label }}</dt>
                                <dd class="whitespace-pre-line break-words">{{ $text }}</dd>
                            </div>
                        @endforeach
                    </dl>
                @else
                    <p class="mt-2 text-zinc-600">{{ $source['empty'] }}</p>
                @endif
            </section>
        @endforeach
    </div>
</details>
