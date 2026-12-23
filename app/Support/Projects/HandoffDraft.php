<?php

namespace App\Support\Projects;

use App\Models\EstimateArea;
use App\Models\EstimateLineItem;
use App\Models\EstimateOption;
use App\Models\LeadDiscovery;
use App\Models\Project;
use App\Models\ProjectHandoff;
use Illuminate\Validation\ValidationException;

/**
 * The handoff, started for the salesperson (docs/slice-34-sales-workspace-plan.md,
 * step 34b; decision 212, question 3): what is included, from the option the
 * customer chose, each room with its surfaces and coats and the written line
 * items; and what matters to the customer, from discovery. The salesperson
 * checks it and answers the rest; nothing is saved until they do.
 */
class HandoffDraft
{
    /** A shared draft can change twice in the same second, including on another device. */
    public static function revision(Project $project): string
    {
        $answers = $project->handoff?->getAttributes() ?? $project->handoff_draft ?? [];
        ksort($answers);

        // A corrected sale can reuse the job and its draft for a different signed scope.
        return hash('sha256', json_encode([
            $project->id, $project->sold_at, $project->sold_cents, $project->proposal->estimate_option_id,
            $project->proposal->agreement?->id, $project->handoff?->id, $answers,
        ], JSON_THROW_ON_ERROR));
    }

    public static function checkRevision(Project $project, ?string $expected): void
    {
        if ($expected !== null && $expected !== self::revision($project)) {
            throw ValidationException::withMessages(['handoffChanged' => __('This handoff changed elsewhere. Your changes were not saved. Copy any notes you need, then reopen the handoff.')]);
        }
    }

    /**
     * The answers it can start, by question; empty where there is nothing to start from.
     *
     * @return array{includedScope: string, customerPriorities: string, exclusions: string, conditionPrep: string}
     */
    public static function for(Project $project, bool $workOrder = false): array
    {
        $optionId = $project->proposal->estimate_option_id;
        $option = $optionId === null ? null : EstimateOption::query()->with(['areas.surfaces', 'lineItems'])->find($optionId);
        $discovery = LeadDiscovery::query()->where('lead_id', $project->lead_id)->first();

        $agreement = $project->proposal->agreement;
        $signed = $agreement?->details['scope'] ?? [];
        $included = $agreement === null ? self::scope($option, $workOrder) : self::signedScope($agreement->details, $option, $workOrder);

        return [
            'includedScope' => self::shortAnswer($included),
            'customerPriorities' => $discovery === null ? '' : self::priorities($discovery),
            'exclusions' => $signed['exclusions'] ?? '',
            'conditionPrep' => $signed['preparation'] ?? '',
        ];
    }

    /** @param array<string, mixed> $details The signed choice, rooms and counted items as shown to the homeowner. */
    public static function signedScope(array $details, ?EstimateOption $option = null, bool $workOrder = false): string
    {
        $lines = array_filter([$details['option']['name'] ?? null, $details['option']['description'] ?? null], filled(...));
        $areas = isset($details['area_work']) ? null : $option?->includedAreas();

        foreach ($details['areas'] ?? [] as $index => $name) {
            $area = $areas?->get($index);
            $signed = $details['area_work'][$index] ?? ($area?->name === $name ? $area->includedWork() : $name);
            $lines[] = $workOrder ? ($details['crew_area_work'][$index] ?? $signed) : $signed;
        }

        foreach ($details['line_items'] ?? [] as $item) {
            if ($workOrder && ($item['hidden_on_work_order'] ?? false)) {
                continue;
            }
            $lines[] = filled($item['description'] ?? null) ? $item['name'].': '.$item['description'] : $item['name'];
        }

        return implode("\n", $lines);
    }

    /**
     * "Bedroom: Walls (2 coats), Doors", one room to a line, then the line items.
     */
    private static function scope(?EstimateOption $option, bool $workOrder): string
    {
        if ($option === null) {
            return '';
        }

        $lines = $option->includedAreas()->map(fn (EstimateArea $area): string => $area->includedWork());
        $items = $option->lineItems->filter(fn (EstimateLineItem $item): bool => $item->isIncluded()
            && ! ($option->closets_out && $item->is_closet) && ! ($workOrder && $item->hidden_on_work_order));

        if ($items->isNotEmpty()) {
            $lines->push(__('Also: :items', ['items' => $items->map(fn (EstimateLineItem $item): string => $item->name)->implode('; ')]));
        }

        return $lines->implode("\n");
    }

    /**
     * "Wants: ..." for each answer given.
     */
    private static function priorities(LeadDiscovery $discovery): string
    {
        $lines = [];

        foreach ($discovery->answered() as $column => $answer) {
            $lines[] = __(LeadDiscovery::ANSWERS[$column]).': '.$answer;
        }

        return self::shortAnswer(implode("\n", $lines));
    }

    private static function shortAnswer(string $answer): string
    {
        return mb_strlen($answer) <= ProjectHandoff::ANSWER_LENGTH ? $answer : mb_substr($answer, 0, ProjectHandoff::ANSWER_LENGTH - 1).'…';
    }
}
