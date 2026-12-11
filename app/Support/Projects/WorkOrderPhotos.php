<?php

namespace App\Support\Projects;

use App\Models\WorkPackage;
use App\Support\Attachments\PhotoPreview;

final class WorkOrderPhotos
{
    /**
     * @return list<array{id: int, name: string, kind: string, source: ?string}>
     */
    public static function for(WorkPackage $package, bool $embed = false): array
    {
        $kinds = $package->photoKinds();
        $photos = [];

        foreach ($package->photos()->whereIn('kind', array_keys($kinds))->get() as $photo) {
            $source = route('projects.work-order.photo', [$package->project_id, $package, $photo]);
            if ($embed) {
                $base64 = PhotoPreview::base64($photo);
                $source = $base64 === null ? null : 'data:image/jpeg;base64,'.$base64;
            }
            $photos[] = [
                'id' => $photo->id,
                'name' => $photo->original_name,
                'kind' => $kinds[$photo->kind],
                'source' => $source,
            ];
        }

        return $photos;
    }
}
