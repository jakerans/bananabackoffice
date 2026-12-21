<?php

namespace App\Support\Projects;

use App\Models\Estimate;
use App\Models\EstimateOption;
use App\Models\Project;
use App\Support\Pricing\EstimatePricing;
use App\Support\Pricing\EstimateText;

/**
 * What a job's first work package starts from, read from the estimate
 * option the customer signed (docs/slice-39-production-from-estimate-plan.md;
 * decision 237): what the work is, how many hours the estimate priced, and
 * so how many working days it takes a crew.
 *
 * A start only: the Production Manager changes any of it before saving.
 */
final readonly class WorkFromEstimate
{
    /** The hours one person works in a day. */
    public const int HOURS_A_DAY = 8;

    /** The crew a job is planned for until someone says otherwise. */
    public const int USUAL_CREW = 2;

    /** @param  list<string>  $products */
    private function __construct(
        public string $name,
        public string $scope,
        public float $hours,
        public int $crew,
        public ?int $workingDays,
        public ?string $crewNote,
        public ?string $productDescription,
        public array $products,
    ) {}

    public static function reviewLabel(Project $project): string
    {
        $proposal = $project->proposal;
        $fromEstimate = $proposal->estimate_option_id !== null
            || ($proposal->getAttribute('agreement_exists') ?? $proposal->agreement !== null);

        return $fromEstimate ? __('Review scope from estimate') : __('Review job scope');
    }

    /**
     * Use the agreement as the source of the accepted work even on older jobs
     * whose estimate option is unavailable. Labor hours are planning figures.
     */
    public static function for(Project $project): ?self
    {
        $optionId = $project->proposal->estimate_option_id;
        $option = $optionId === null ? null : EstimateOption::query()->with('estimate')->find($optionId);

        $signed = $project->proposal->agreement?->details;
        if ($option === null && $signed === null) {
            return null;
        }

        $priced = $option === null ? null : app(EstimatePricing::class)->price($option->estimate, $option);
        $order = $priced === null ? null : EstimateWorkOrder::fromPricing($priced);
        $hours = $order->hours ?? 0.0;
        $estimate = $option->estimate ?? $project->proposal->estimate;
        $crewNote = self::crewNotes($estimate, $option);
        $products = [];
        foreach ($order->products ?? [] as $name => $gallons) {
            $products[] = __(':product · :amount gal', ['product' => $name, 'amount' => ceil($gallons)]);
        }

        return new self(
            $signed['option']['name'] ?? $option->name ?? $project->proposal->name,
            self::scope($project, $estimate, $crewNote),
            $hours,
            self::USUAL_CREW,
            $hours > 0 ? self::daysFor($hours, self::USUAL_CREW) : null,
            $crewNote,
            EstimateText::nullablePlain($estimate?->product_description),
            $products,
        );
    }

    public static function crewNotes(?Estimate $estimate, ?EstimateOption $option): ?string
    {
        $notes = [EstimateText::nullablePlain($estimate?->crew_note)];
        foreach ($option?->includedAreas() ?? [] as $area) {
            if (filled($area->crew_note)) {
                $notes[] = $area->name."\n".EstimateText::plain($area->crew_note);
            }
            foreach ($area->surfaces->filter->isIncluded() as $surface) {
                $instructions = $surface->crewInstructions();
                $hidden = $surface->visibility()['hide_from_customer'];
                if ($hidden || filled($instructions)) {
                    $label = $surface->rateSnapshot()->name;
                    $separate = $area->scope_status === 'included' && $surface->scope_status === 'added';
                    $notes[] = implode("\n", array_filter([
                        $area->name.' · '.$surface->withCoats($label),
                        $hidden ? EstimateText::nullablePlain($surface->viewDescription($separate)) : null,
                        EstimateText::nullablePlain($instructions),
                    ], filled(...)));
                }
            }
        }

        foreach ($option?->workOrderItems() ?? [] as $item) {
            if (filled($item->crew_note)) {
                $notes[] = $item->name."\n".EstimateText::plain($item->crew_note);
            }
        }

        return implode("\n", array_filter($notes, filled(...))) ?: null;
    }

    public static function crewScope(Project $project, ?Estimate $estimate = null): string
    {
        $estimate ??= $project->proposal->estimate;
        $option = $estimate?->options->firstWhere('id', $project->proposal->estimate_option_id);

        return self::scope($project, $estimate, self::crewNotes($estimate, $option));
    }

    private static function scope(Project $project, ?Estimate $estimate, ?string $crewNote): string
    {
        $signed = $project->proposal->agreement->details ?? [];
        $handoff = $project->handoff;
        $sales = $handoff === null ? [] : HandoffReview::salesNotes($handoff, $signed);
        $lines = [
            $signed === [] && $handoff === null ? HandoffDraft::for($project, workOrder: true)['includedScope'] : HandoffDraft::signedScope($signed, workOrder: true),
            $sales['included_scope'] ?? null,
        ];
        foreach ([
            __('Crew note') => [$crewNote],
            __('Products') => [EstimateText::nullablePlain($estimate?->product_description)],
            __('Preparation and protection') => [$signed['scope']['preparation'] ?? null, $sales['condition_prep'] ?? null],
            __('Excluded work') => [$signed['scope']['exclusions'] ?? null, $sales['exclusions'] ?? null],
        ] as $label => $answers) {
            $instructions = array_filter($answers, fn (?string $answer): bool => filled($answer) && mb_strtolower(rtrim(trim((string) $answer), '.')) !== 'none');
            if ($instructions !== []) {
                $lines[] = $label."\n".implode("\n", $instructions);
            }
        }

        return implode("\n", array_filter($lines, filled(...)));
    }

    /**
     * The working days the hours take a crew, never fewer than one.
     */
    public static function daysFor(float $hours, int $crew): int
    {
        return max(1, (int) ceil($hours / (self::HOURS_A_DAY * max(1, $crew))));
    }

    /**
     * "46 hours", without a trailing ".0".
     */
    public function hoursWords(): string
    {
        return rtrim(rtrim(number_format($this->hours, 1), '0'), '.');
    }
}
