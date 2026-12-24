<?php

namespace App\Livewire\Concerns;

use App\Models\Project;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

trait OpensCustomerJob
{
    #[Locked]
    public int $projectId;

    #[Locked]
    public ?int $journeyAccountId = null;

    protected function openCustomerJob(Project $project, ?int $journeyAccountId): void
    {
        $this->projectId = $project->id;
        $this->journeyAccountId = $journeyAccountId;
        $this->authorizeCustomerJob($project);
    }

    #[Computed]
    public function project(): Project
    {
        $project = Project::query()->with('location')->findOrFail($this->projectId);
        $this->authorizeCustomerJob($project);

        return $project;
    }

    private function authorizeCustomerJob(Project $project): void
    {
        $this->authorize(self::JOB_ABILITY, $project);
        if ($this->journeyAccountId !== null) {
            $this->authorize('viewOnJourney', [$project, $this->journeyAccountId]);
        }
    }
}
