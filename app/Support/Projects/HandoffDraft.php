<?php

namespace App\Support\Projects;

use App\Models\Estimate;
use App\Models\EstimateArea;
use App\Models\EstimateLineItem;
use App\Models\EstimateOption;
use App\Models\EstimateSurface;
use App\Models\LeadDiscovery;
use App\Models\Project;
use App\Models\ProjectHandoff;
use App\Support\Pricing\RateSnapshot;
use Illuminate\Support\Str;

/**
 * The handoff, started for the salesperson (docs/slice-34-sales-workspace-plan.md,
 * step 34b; decision 212, question 3): what is included, from the option the
 * customer chose, each room with its surfaces and coats and the written line
 * items; and what matters to the customer, from discovery. The salesperson
 * checks it and answers the rest; nothing is saved until they do.
 */
class HandoffDraft
{
    /**
     * The answers it can start, by question; empty where there is nothing to start from.
     *
     * @return array{includedScope: string, customerPriorities: string, exclusions: string, conditionPrep: string}
     */
    public static function for(Project $project): array
    {
        $optionId = $project->proposal->estimate_option_id;
        $option = $optionId === null ? null : EstimateOption::query()->with(['areas.surfaces', 'lineItems'])->find($optionId);
        $discovery = LeadDiscovery::query()->where('lead_id', $project->lead_id)->first();

        $signed = self::signedScope($project);
        $rooms = $option === null ? '' : self::scope($option);
        $withRecap = trim(($signed['recap'] ?? '')."\n".$rooms);

        return [
            'includedScope' => mb_strlen($withRecap) <= ProjectHandoff::ANSWER_LENGTH ? $withRecap : $rooms,
            'customerPriorities' => $discovery === null ? '' : self::priorities($discovery),
            'exclusions' => $signed['exclusions'] ?? '',
            'conditionPrep' => $signed['preparation'] ?? '',
        ];
    }

    /** @return array<string, string> The original promises in the signed agreement, including on an already edited handoff. */
    public static function signedScope(Project $project): array
    {
        $scope = $project->proposal->agreement?->details['scope'] ?? [];

        return array_intersect_key($scope, Estimate::PRESENTATION_SCOPE);
    }

    /**
     * "Bedroom: Walls (2 coats), Doors", one room to a line, then the line items.
     */
    private static function scope(EstimateOption $option): string
    {
        $lines = $option->areas->reject(fn (EstimateArea $area): bool => $option->closets_out && $area->is_closet)->map(function (EstimateArea $area): string {
            $surfaces = $area->surfaces->map(function (EstimateSurface $surface): string {
                $rate = RateSnapshot::fromArray($surface->rate);
                $coats = $rate->coatsFor($surface->coats);

                return $rate->usesCoats ? __(':surface (:count :coats)', ['surface' => $rate->customerName(), 'count' => $coats, 'coats' => Str::plural('coat', $coats)]) : $rate->customerName();
            });

            return $surfaces->isEmpty() ? $area->name : $area->name.': '.$surfaces->implode(', ');
        });

        $items = $option->lineItems->reject(fn (EstimateLineItem $item): bool => $option->closets_out && $item->is_closet);

        if ($items->isNotEmpty()) {
            $lines->push(__('Also: :items', ['items' => $items->map(fn (EstimateLineItem $item): string => $item->name)->implode('; ')]));
        }

        return self::shortAnswer($lines->implode("\n"));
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
