<?php

use App\Models\Appointment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * The prompt under the header (decision 126): the signed-in person's own
 * appointments that are over and that nobody has yet marked run or no-show.
 *
 * It is on every page until they are answered, because the habit wanted is to
 * close an appointment out straight after it. It names no customer; the link
 * opens the after-action report of the oldest one, which is the one to answer
 * first.
 */
return new class extends Component {
    /**
     * @return Builder<Appointment>
     */
    private function waiting(): Builder
    {
        return Appointment::query()->standing()->personalReportsDueAt(Auth::user(), now());
    }

    #[Computed]
    public function count(): int
    {
        return $this->waiting()->count();
    }

    /**
     * The one to answer first: the oldest.
     */
    #[Computed]
    public function oldest(): ?Appointment
    {
        return $this->waiting()->orderBy('starts_at')->orderBy('id')->first();
    }

    /**
     * An appointment on this page was just answered or changed: count again.
     */
    #[On('lead-appointment-changed')]
    public function appointmentChanged(): void
    {
        unset($this->count, $this->oldest);
    }
}; ?>

<div>
    @if ($this->count > 0 && $this->oldest !== null)
        <div role="status" class="border-b border-amber-300 bg-amber-100 px-4 py-2 text-sm text-ink lg:px-8" data-test="close-out-prompt">
            <span class="font-semibold">
                {{ trans_choice('{1} You have 1 appointment to close out.|[2,*] You have :count appointments to close out.', $this->count, ['count' => $this->count]) }}
            </span>
            {{ $this->count > 1 ? __('Submit overdue reports in visit order, oldest first.') : __('Record what happened at the visit.') }}
            <a href="{{ route('leads.report', [$this->oldest->lead_id, $this->oldest->id]) }}" wire:navigate class="font-semibold underline" data-test="close-out-prompt-link">{{ $this->count > 1 ? __('Open oldest visit report') : __('Open visit report') }}</a>
            @if ($this->count > 1)
                @can(\App\Enums\Permission::SalesAccess)
                    <a href="{{ route('sales.workspace').'#sales-overdue-reports' }}" wire:navigate class="ms-2 font-semibold underline">{{ __('View all sales visits') }}</a>
                @endcan
            @endif
        </div>
    @endif
</div>
