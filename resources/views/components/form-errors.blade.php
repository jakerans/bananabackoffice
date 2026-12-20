@props([
    'prefix',
    'attempt',
    'targets' => [],
])

{{-- Remount only on a new submission, so a blur or lookup never steals focus. --}}
@if ($errors->any())
    <section
        wire:key="{{ $prefix }}-errors-{{ $attempt }}"
        tabindex="-1"
        aria-labelledby="{{ $prefix }}-error-heading"
        data-test="form-errors"
        {{ $attributes->class('scroll-mt-24 rounded-xl border-2 border-red-700 bg-red-50 p-4 text-red-950 focus:outline-2 focus:outline-offset-2 focus:outline-ink') }}
        x-data
        x-init="$nextTick(() => {
            $el.focus({ preventScroll: true })
            $el.scrollIntoView({ block: 'start' })
        })"
    >
        <h2 id="{{ $prefix }}-error-heading" class="font-nav text-base font-bold">
            {{ __('Check these details before saving') }}
        </h2>
        <ul class="mt-2 list-disc space-y-1 ps-5 text-sm">
            @foreach (collect($errors->keys())->map(fn ($key) => explode('.', $key)[0])->unique() as $field)
                @php
                    $target = $targets[$field] ?? $prefix.'-'.$field;
                    $message = $errors->first($field) ?: $errors->first($field.'.*');
                @endphp
                <li wire:key="{{ $prefix }}-error-{{ $field }}">
                    <a
                        href="#{{ $target }}"
                        class="inline-block py-1 font-medium underline underline-offset-2"
                        x-on:click.prevent="
                            const group = document.getElementById($el.hash.slice(1))
                            if (!group) return
                            const options = [...group.querySelectorAll('input:not(:disabled)')].filter(input => input.getClientRects().length)
                            const field = options.find(input => input.checked) ?? options[0] ?? group
                            field.focus({ preventScroll: true })
                            group.scrollIntoView({ block: 'center' })
                        "
                    >{{ $message }}</a>
                </li>
            @endforeach
        </ul>
    </section>
@endif
