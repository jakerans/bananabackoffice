<?php

namespace App\Support\Subcontractors;

use App\Models\User;
use App\Models\WorkPackage;
use App\Support\Projects\ProjectQueueReturn;
use Illuminate\Http\Request;

final class CrewAssignmentReturn
{
    /** @return array<string, int|string> */
    public static function parameters(Request $request, ?int $locationId, User $viewer): array
    {
        $packageId = $request->integer('crew_package');
        if ($locationId === null || $packageId <= 0) {
            return [];
        }

        $context = [
            'location' => $locationId,
            'crew_package' => $packageId,
            ...ProjectQueueReturn::parameters($request->query(), $viewer),
        ];
        if ($request->query('via') === 'journey') {
            $context['via'] = 'journey';
        }

        return $context;
    }

    /** @param array<string, int|string> $context
     * @return array{url: string, label: string, context: array<string, int|string>}|null
     */
    public static function link(array $context, User $viewer): ?array
    {
        if ($context === []) {
            return null;
        }

        $package = WorkPackage::query()->with('project.location')->find($context['crew_package']);
        if ($package === null || $package->project->location_id !== $context['location'] || ! $viewer->can('managePayouts', $package->project)) {
            return null;
        }

        $project = $package->project;
        $params = ['project' => $project->id, 'assign_crew' => $package->id, ...ProjectQueueReturn::parameters($context, $viewer)];
        if (($context['via'] ?? null) === 'journey') {
            if (! $viewer->can('viewOnJourney', [$project, $project->account_id])) {
                return null;
            }
            $url = route('customers.journey', ['account' => $project->account_id, ...$params, 'stage' => 'production']);
        } else {
            $url = route('projects.show', $params);
        }

        return [
            'url' => $url.'#work-package-'.$package->id,
            'label' => __('Return to crew assignment for :job', ['job' => $project->title]),
            'context' => $context,
        ];
    }
}
