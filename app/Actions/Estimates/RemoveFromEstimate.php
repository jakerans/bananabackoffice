<?php

namespace App\Actions\Estimates;

use App\Actions\Attachments\RemoveAttachment;
use App\Models\Estimate;
use App\Models\EstimateArea;
use App\Models\EstimateLineItem;
use App\Models\EstimateOption;
use App\Models\EstimateSurface;
use App\Models\User;
use App\Support\Attachments\EstimateMedia;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Take an option, an area (with its surfaces), a surface or a line item out
 * of an estimate while it is being built (docs/slice-31-estimating-plan.md,
 * step 31c). The estimate itself is never deleted, and it always keeps at
 * least one option.
 */
class RemoveFromEstimate
{
    public function __construct(private ChangeEstimate $changeEstimate, private RemoveAttachment $removeAttachment) {}

    /** @return Collection<int, EstimateSurface> */
    public static function sameWorkElsewhere(EstimateSurface $surface): Collection
    {
        if ($surface->production_rate_id === null) {
            return new Collection;
        }

        return EstimateSurface::query()
            ->whereKeyNot($surface->id)
            ->where('production_rate_id', $surface->production_rate_id)
            ->whereHas('area', fn ($query) => $query->where('estimate_option_id', $surface->area()->value('estimate_option_id')))
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  array{rate: int|null, others: array<int, int>}|null  $reviewedWork
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function handle(Estimate $estimate, EstimateOption|EstimateArea|EstimateSurface|EstimateLineItem $part, User $actor, ?array $reviewedWork = null, bool $everywhere = false): void
    {
        $this->changeEstimate->handle($estimate, $actor, function (Estimate $estimate) use ($part, $reviewedWork, $everywhere, $actor): void {
            $part->refresh();
            ChangeEstimate::ensureBelongs($estimate, $part);

            if ($part instanceof EstimateSurface && $reviewedWork !== null) {
                $others = $everywhere ? self::sameWorkElsewhere($part) : new Collection;
                if ($part->production_rate_id !== $reviewedWork['rate'] || ($everywhere && $others->modelKeys() !== $reviewedWork['others'])) {
                    throw ValidationException::withMessages(['option' => __('The work in these rooms changed. Cancel and review the rooms before removing it.')]);
                }

                // Every selected room is in the same option. Remove them
                // together under the estimate lock and recalculate once.
                foreach ($others as $other) {
                    $other->delete();
                }
            }

            if ($part instanceof EstimateOption && EstimateOption::query()->where('estimate_id', $estimate->id)->count() === 1) {
                throw ValidationException::withMessages(['option' => __('An estimate keeps at least one option.')]);
            }

            if ($part instanceof EstimateOption || $part instanceof EstimateArea) {
                $option = $part instanceof EstimateArea ? $part->option : $part;
                $targets = $part instanceof EstimateArea ? [$part] : [null, ...$part->areas];
                foreach ($targets as $target) {
                    foreach (EstimateMedia::editor($option, $target)->lockForUpdate()->get() as $file) {
                        $this->removeAttachment->handle($file, __('The attached work was removed from the estimate.'), 'update', $actor);
                    }
                }
            }

            $part->delete();
        });
    }
}
