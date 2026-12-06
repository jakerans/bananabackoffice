@props(['handoff', 'salesNotes' => null])
@php
    $answers = [
        __('What is included') => $salesNotes === null ? $handoff->included_scope : $salesNotes['included_scope'],
        __('What is not included') => $salesNotes === null ? $handoff->exclusions : $salesNotes['exclusions'],
        __('Promised beyond the estimate') => $handoff->promises,
        __('When the customer expects the work') => $handoff->timing,
        __('Access') => $handoff->access,
        __('Colors') => __($handoff->colors_status->label()).($handoff->colors_details === null ? '' : ': '.$handoff->colors_details),
        __('Condition and prep') => $salesNotes === null ? $handoff->condition_prep : null,
        __('What matters most to the customer') => $handoff->customer_priorities,
        __('Anything else') => $handoff->other_notes,
    ];
@endphp

<dl class="grid gap-4 lg:grid-cols-2" data-test="project-handoff-answers">
    @foreach ($answers as $question => $answer)
        @if ($answer !== null)
            <div wire:key="handoff-answer-{{ $loop->index }}">
                <dt class="text-sm text-zinc-500">{{ $question }}</dt>
                <dd class="whitespace-pre-line text-ink">{{ $answer }}</dd>
            </div>
        @endif
    @endforeach
    @if ($handoff->company_cam_url !== null)
        <div>
            <dt class="text-sm text-zinc-500">{{ __('Company Cam') }}</dt>
            <dd><flux:link :href="$handoff->company_cam_url" target="_blank" rel="noopener noreferrer" data-test="project-handoff-company-cam">{{ __('Open this job in Company Cam') }}</flux:link></dd>
        </div>
    @endif
</dl>

<flux:text class="text-sm">
    {{ __('Completed by :name', ['name' => $handoff->completed_by_name ?? __('Unknown')]) }} &middot; <x-local-time :at="$handoff->completed_at" />@if ($handoff->updated_by_name !== null) &middot; {{ __('last changed by :name', ['name' => $handoff->updated_by_name]) }}@endif
</flux:text>
