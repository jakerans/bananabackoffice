<?php

namespace App\Http\Controllers;

use App\Models\EstimateEmail;
use App\Support\Attachments\EstimateMedia;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CustomerEstimateFileController extends Controller
{
    /**
     * A signed route authenticates the link. Recheck the delivery and the
     * audience on every request, including a browser loading a thumbnail.
     */
    public function __invoke(EstimateEmail $delivery, int $file): StreamedResponse
    {
        $estimate = $delivery->reviewableEstimate();
        $attachment = EstimateMedia::customer($estimate->options->sole())->find($file) ?? abort(404);
        $disk = Storage::disk($attachment->disk);
        abort_unless($disk->exists($attachment->path), 404);

        $name = (string) preg_replace('/[^A-Za-z0-9._ -]/', '_', Str::ascii($attachment->original_name));

        return $disk->response($attachment->path, $name, [
            'Cache-Control' => 'private, no-store',
            'Content-Type' => $attachment->mime_type,
            'Content-Length' => (string) $attachment->size_bytes,
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive',
        ], $attachment->isImage() ? 'inline' : 'attachment');
    }
}
