@props(['project', 'expanded' => false])
@php($details = $project->proposal->agreement?->details)
@if ($details)
    <details @if ($expanded) open @endif class="rounded-lg border border-zinc-200 p-3" data-test="signed-scope-reference">
        <summary class="cursor-pointer font-medium text-ink">{{ __('Scope in the signed agreement') }}</summary>
        <dl class="mt-3 space-y-3 break-words">
            @isset($details['option']['name'])
                <div>
                    <dt class="font-medium">{{ __('Signed option') }}</dt>
                    <dd>{{ $details['option']['name'] }}@isset($details['total_cents']) · {{ \App\Support\Money::format($details['total_cents']) }}@endisset</dd>
                    @if (filled($details['option']['description'] ?? null))
                        <dd class="whitespace-pre-line">{{ $details['option']['description'] }}</dd>
                    @endif
                </div>
            @endisset
            @if (! empty($details['areas']))
                <div><dt class="font-medium">{{ __('Rooms and areas') }}</dt><dd>{{ implode(', ', $details['areas']) }}</dd></div>
            @endif
            @if (! empty($details['line_items']))
                <div>
                    <dt class="font-medium">{{ __('Included work') }}</dt>
                    <dd>
                        <ul class="list-disc space-y-1 ps-5">
                            @foreach ($details['line_items'] as $item)
                                <li>
                                    {{ $item['name'] }}
                                    @if (filled($item['description'] ?? null))
                                        <span class="block whitespace-pre-line">{{ $item['description'] }}</span>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    </dd>
                </div>
            @endif
            @foreach (\App\Models\Estimate::PRESENTATION_SCOPE as $field => $label)
                @isset($details['scope'][$field])
                    <div><dt class="font-medium">{{ $field === 'recap' ? __('Project overview shared by all options') : __($label) }}</dt><dd class="whitespace-pre-line">{{ $details['scope'][$field] }}</dd></div>
                @endisset
            @endforeach
        </dl>
    </details>
@elseif ($expanded)
    <flux:text>{{ __('This job has no signed agreement in Backoffice. Review the scope recorded by Sales below.') }}</flux:text>
@endif
