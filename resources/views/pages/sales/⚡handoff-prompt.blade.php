<?php

use App\Enums\Permission;
use App\Models\Project;
use App\Support\Sales\VisitContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Home shows the oldest outstanding handoff. The Customer page passes its selected job.
 */
return new class extends Component {
    #[Locked]
    public ?int $projectId = null;

    /**
     * @return Builder<Project>
     */
    private function waiting(): Builder
    {
        return Project::query()
            ->standing()
            ->whereDoesntHave('handoff')
            ->where('salesperson_id', Auth::id())
            ->when($this->projectId !== null, fn (Builder $query) => $query->whereKey($this->projectId))
            // Only where they may still open it: Location stays the boundary.
            ->whereIn('location_id', Auth::user()->locationsWhere(Permission::ViewProjects)->modelKeys());
    }

    #[Computed]
    public function count(): int
    {
        return $this->waiting()->count();
    }

    /**
     * The one to answer first: the one sold longest ago.
     */
    #[Computed]
    public function oldest(): ?Project
    {
        return $this->waiting()->orderBy('sold_at')->orderBy('id')->first();
    }
}; ?>

<div>
    @if ($job = $this->oldest)
        <div role="status" @class(['border-amber-300 bg-amber-100 px-4 py-2 text-sm text-ink', 'border-b lg:px-8' => $projectId === null, 'mt-3 rounded-lg border' => $projectId !== null]) data-test="handoff-prompt">
            <span class="font-semibold">
                @if ($projectId === null)
                    {{ trans_choice('{1} You have 1 sold job waiting for your handoff.|[2,*] You have :count sold jobs waiting for your handoff.', $this->count, ['count' => $this->count]) }}
                @else
                    {{ __('This job is waiting for your handoff.') }}
                @endif
            </span>
            @if ($visit = VisitContext::signedReportForHandoff($job, Auth::user()))
                {{ __('Finish the signing visit’s report before completing the handoff.') }}
                <a href="{{ route('leads.report', [$visit->lead_id, $visit]) }}" wire:navigate class="font-semibold underline" data-test="handoff-prompt-link">{{ __('Finish visit report') }}</a>
            @else
                {{ __('Production cannot take it until you answer the handoff questions.') }}
                <a href="{{ route('projects.handoff', $job) }}" wire:navigate class="font-semibold underline" data-test="handoff-prompt-link">{{ $projectId === null ? __('Complete it now') : __('Complete this handoff') }}</a>
            @endif
        </div>
    @endif
</div>
