<?php

namespace App\Support\Attachments;

use App\Models\Attachment;
use App\Models\Estimate;
use App\Models\EstimateArea;
use App\Models\EstimateLineItem;
use App\Models\EstimateOption;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;

/**
 * Attach to the durable estimate, even if a room or line is later deleted. Its
 * attachment kind records the scope key and the explicitly chosen audience.
 */
final class EstimateMedia
{
    public const int TITLE_LENGTH = 255;

    public const int DESCRIPTION_LENGTH = 2000;

    public const array AUDIENCES = [
        'private' => 'Staff only',
        'customer' => 'Estimate',
        'crew' => 'Work Order',
        'both' => 'Estimate and Work Order',
    ];

    /** Keep audiences tied to files even when the upload queue is reordered. */
    public static function uploadKey(UploadedFile $file): string
    {
        return 'upload-'.hash('sha256', $file->getFilename());
    }

    public static function kind(EstimateOption|EstimateArea|EstimateLineItem $part, string $audience): string
    {
        return ($part instanceof EstimateOption ? 'option:'.$part->id : $part->scopeKey()).':'.$audience;
    }

    public static function audience(Attachment $file): string
    {
        return last(explode(':', $file->kind));
    }

    /** @return Builder<Attachment> */
    private static function query(EstimateOption $option): Builder
    {
        return self::shown()->where('attachable_id', $option->estimate_id);
    }

    /** @return Builder<Attachment> */
    private static function shown(): Builder
    {
        return Attachment::query()->shown()
            ->where('attachable_type', (new Estimate)->getMorphClass())
            ->orderBy('id');
    }

    /** @return Builder<Attachment> */
    public static function editor(EstimateOption $option, EstimateArea|EstimateLineItem|null $part = null): Builder
    {
        return self::query($option)->whereIn('kind', array_map(
            fn (string $audience): string => self::kind($part ?? $option, $audience), array_keys(self::AUDIENCES)
        ));
    }

    /** @return Collection<int, Attachment> */
    public static function customer(EstimateOption $option): Collection
    {
        return self::visible($option, 'customer');
    }

    /** @return Collection<int, Attachment> */
    public static function crew(EstimateOption $option): Collection
    {
        return self::visible($option, 'crew');
    }

    /** @return Collection<int, Attachment> */
    private static function visible(EstimateOption $option, string $audience): Collection
    {
        $kinds = [self::kind($option, $audience), self::kind($option, 'both')];
        foreach ($option->areas as $area) {
            if ($area->scope_status === 'archived' || ($option->closets_out && $area->is_closet)
                || ($audience === 'crew' && ! $area->isIncluded())) {
                continue;
            }
            $kinds[] = self::kind($area, $audience);
            $kinds[] = self::kind($area, 'both');
        }
        $items = $audience === 'crew' ? $option->workOrderItems() : $option->lineItems;
        foreach ($items as $item) {
            if ($item->scope_status === 'archived' || ($option->closets_out && $item->is_closet)) {
                continue;
            }
            $kinds[] = self::kind($item, $audience);
            $kinds[] = self::kind($item, 'both');
        }

        return self::query($option)->whereIn('kind', $kinds)->get();
    }

    /** @return array<int, string> */
    public static function version(EstimateOption $option): array
    {
        return self::versions([$option->estimate_id])[$option->estimate_id] ?? [];
    }

    /**
     * Keep the versions of untouched files stable for existing invitations.
     * The directory only needs revision numbers, never the captions.
     *
     * @param  array<int, int>  $estimateIds
     * @return array<int, array<int, string>>
     */
    public static function versions(array $estimateIds): array
    {
        $files = self::shown()->whereIn('attachable_id', $estimateIds)
            ->get(['id', 'attachable_id', 'kind', 'estimate_caption_revision']);
        $versions = [];
        foreach ($files as $file) {
            $versions[$file->attachable_id][$file->id] = $file->estimate_caption_revision === 0
                ? $file->kind
                : $file->kind.':'.$file->estimate_caption_revision;
        }

        return $versions;
    }
}
