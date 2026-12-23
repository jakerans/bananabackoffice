<?php

namespace App\Actions\Projects;

use App\Models\Project;
use App\Models\ProjectHandoff;
use App\Models\User;
use App\Support\Projects\HandoffDraft;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Keep the handoff answers as they are typed, before the handoff is
 * complete (docs/slice-41-handoff-plan.md; decision 239): a salesperson
 * filling it in on a phone loses nothing to a lost signal or a closed tab.
 *
 * A draft is nobody's record yet: nothing is checked, nobody is told, and it
 * is not in the Project's history. It is gone once the handoff is complete,
 * which is when the answers are checked and kept for good.
 */
class SaveHandoffDraft
{
    /** The answers a draft keeps. */
    public const array ANSWERS = ['includedScope', 'exclusions', 'promises', 'timing', 'access', 'colorsStatus', 'colorsDetails', 'conditionPrep', 'customerPriorities', 'otherNotes', 'companyCamUrl'];

    /**
     * Return the saved revision, or null if the handoff is already complete.
     *
     * @param  array<string, mixed>  $answers
     *
     * @throws AuthorizationException
     */
    public function handle(Project $project, array $answers, User $actor, ?string $expectedRevision = null): ?string
    {
        return DB::transaction(function () use ($project, $answers, $actor, $expectedRevision): ?string {
            $project = Project::query()->lockForUpdate()->findOrFail($project->id);
            Gate::forUser($actor)->authorize('completeHandoff', $project);
            HandoffDraft::checkRevision($project, $expectedRevision);

            if ($project->handoff !== null) {
                return null;
            }

            $draft = [];

            foreach (self::ANSWERS as $question) {
                $draft[$question] = mb_substr(is_string($answers[$question] ?? null) ? $answers[$question] : '', 0, ProjectHandoff::ANSWER_LENGTH);
            }

            // Only touch the draft columns. Keep the project's own last change time.
            Project::query()->whereKey($project->id)->toBase()->update(['handoff_draft' => json_encode($draft, JSON_THROW_ON_ERROR), 'handoff_draft_saved_at' => now()]);
            $project->handoff_draft = $draft;

            return HandoffDraft::revision($project);
        });
    }
}
