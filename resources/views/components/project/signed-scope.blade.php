@props(['project'])
@php($signed = \App\Support\Projects\HandoffDraft::signedScope($project))
@if ($signed !== [])
    <details class="rounded-lg border border-zinc-200 p-3" data-test="signed-scope-reference">
        <summary class="cursor-pointer font-medium text-ink">{{ __('Scope in the signed agreement') }}</summary>
        <dl class="mt-3 space-y-2">
            @foreach (\App\Models\Estimate::PRESENTATION_SCOPE as $field => $label)
                @isset($signed[$field])
                    <div><dt class="font-medium">{{ __($label) }}</dt><dd class="whitespace-pre-line">{{ $signed[$field] }}</dd></div>
                @endisset
            @endforeach
        </dl>
    </details>
@endif
