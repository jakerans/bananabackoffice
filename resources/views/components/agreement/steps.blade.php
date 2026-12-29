@props(['step', 'deposit'])

<ol class="homeowner-steps print:hidden" aria-label="{{ __('Estimate progress') }}">
    @foreach ([__('Estimate'), __('Agreement'), $deposit ? __('Deposit') : __('Confirmation')] as $label)
        <li @if ($loop->iteration === $step) aria-current="step" @endif @class(['is-complete' => $loop->iteration < $step])>
            <span aria-hidden="true">
                @if ($loop->iteration < $step)
                    <flux:icon.check variant="micro" />
                @else
                    {{ $loop->iteration }}
                @endif
            </span>
            {{ $label }}
        </li>
    @endforeach
</ol>
