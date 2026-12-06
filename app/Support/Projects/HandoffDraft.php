<?php

namespace App\Support\Projects;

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

        $agreement = $project->proposal->agreement;
        $signed = $agreement?->details['scope'] ?? [];
        $included = $agreement === null ? self::scope($option) : self::signedScope($agreement->details, $option);

        return [
            'includedScope' => self::shortAnswer($included),
            'customerPriorities' => $discovery === null ? '' : self::priorities($discovery),
            'exclusions' => $signed['exclusions'] ?? '',
            'conditionPrep' => $signed['preparation'] ?? '',
        ];
    }

    /** @param array<string, mixed> $details The signed choice, rooms and counted items as shown to the homeowner. */
    public static function signedScope(array $details, ?EstimateOption $option = null): string
    {
        $lines = array_filter([$details['option']['name'] ?? null, $details['option']['description'] ?? null], filled(...));
        $areas = $option?->areas->reject(fn (EstimateArea $area): bool => $option->closets_out && $area->is_closet)->values();

        foreach ($details['areas'] ?? [] as $index => $name) {
            $area = $areas?->get($index);
            $lines[] = $area?->name === $name ? self::areaScope($area) : $name;
        }

        foreach ($details['line_items'] ?? [] as $item) {
            $lines[] = filled($item['description'] ?? null) ? $item['name'].': '.$item['description'] : $item['name'];
        }

        return implode("\n", $lines);
    }

    /**
     * "Bedroom: Walls (2 coats), Doors", one room to a line, then the line items.
     */
    private static function scope(?EstimateOption $option): string
    {
        if ($option === null) {
            return '';
        }

        $lines = $option->areas->reject(fn (EstimateArea $area): bool => $option->closets_out && $area->is_closet)->map(self::areaScope(...));
        $items = $option->lineItems->reject(fn (EstimateLineItem $item): bool => $option->closets_out && $item->is_closet);

        if ($items->isNotEmpty()) {
            $lines->push(__('Also: :items', ['items' => $items->map(fn (EstimateLineItem $item): string => $item->name)->implode('; ')]));
        }

        return $lines->implode("\n");
    }

    private static function areaScope(EstimateArea $area): string
    {
        $surfaces = $area->surfaces->map(function (EstimateSurface $surface): string {
            $rate = RateSnapshot::fromArray($surface->rate);
            $coats = $rate->coatsFor($surface->coats);

            return $rate->usesCoats ? __(':surface (:count :coats)', ['surface' => $rate->customerName(), 'count' => $coats, 'coats' => Str::plural('coat', $coats)]) : $rate->customerName();
        });

        return $surfaces->isEmpty() ? $area->name : $area->name.': '.$surfaces->implode(', ');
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
