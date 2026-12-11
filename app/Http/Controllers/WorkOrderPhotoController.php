<?php

namespace App\Http\Controllers;

use App\Models\Attachment;
use App\Models\Project;
use App\Models\WorkPackage;
use App\Support\Attachments\PhotoPreview;
use Illuminate\Http\Response;

class WorkOrderPhotoController extends Controller
{
    public function __invoke(Project $project, WorkPackage $workPackage, Attachment $photo): Response
    {
        abort_unless($workPackage->currentAward()->exists() && array_key_exists($photo->kind, $workPackage->photoKinds()), 404);

        $base64 = PhotoPreview::base64($photo) ?? abort(422);
        $jpeg = base64_decode($base64, true);
        abort_if($jpeg === false, 422);

        return response($jpeg, 200, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
