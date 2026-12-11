<?php

namespace App\Support\Attachments;

use App\Models\Attachment;
use finfo;
use GdImage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Imagick;
use ImagickException;
use League\Flysystem\UnableToReadFile;

/** Crew-sized JPEG copies without the original's location and camera metadata. */
final class PhotoPreview
{
    private const int LONG_EDGE = 1000;

    private const int MAX_PIXELS = 50_000_000;

    /** The caller resolves an active attachment under its authorized parent first. */
    public static function base64(Attachment $photo): ?string
    {
        $key = self::cacheKey($photo);
        $cached = Cache::get($key);
        if (is_string($cached)) {
            return $cached;
        }
        $jpeg = self::render($photo);
        if ($jpeg === null) {
            return null;
        }
        $encoded = base64_encode($jpeg);
        if (strlen($encoded) <= 512 * 1024) {
            Cache::put($key, $encoded, now()->addMinutes(10));
        }

        return $encoded;
    }

    public static function forget(Attachment $photo): void
    {
        Cache::forget(self::cacheKey($photo));
    }

    private static function cacheKey(Attachment $photo): string
    {
        return 'crew-photo-v1:'.$photo->id.':'.hash('sha256', $photo->path);
    }

    private static function render(Attachment $photo): ?string
    {
        if ($photo->disk !== 'files' || $photo->size_bytes > Attachment::MAX_BYTES) {
            return null;
        }

        try {
            $stream = Storage::disk('files')->readStream($photo->path);
        } catch (UnableToReadFile $exception) {
            report($exception);

            return null;
        }

        if (! is_resource($stream)) {
            return null;
        }
        try {
            $bytes = stream_get_contents($stream, Attachment::MAX_BYTES + 1);
        } finally {
            fclose($stream);
        }
        if ($bytes === false || $bytes === '' || strlen($bytes) > Attachment::MAX_BYTES) {
            return null;
        }

        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (in_array($mime, ['image/heif', 'image/heic'], true)) {
            return self::heicPreview($bytes);
        }

        $size = @getimagesizefromstring($bytes);
        if (! in_array($mime, ['image/jpeg', 'image/png'], true) || ! $size || $size[0] * $size[1] > self::MAX_PIXELS) {
            return null;
        }

        $original = @imagecreatefromstring($bytes);
        if ($original === false) {
            return null;
        }
        $scale = min(1, self::LONG_EDGE / max($size[0], $size[1]));
        $width = max(1, (int) round($size[0] * $scale));
        $height = max(1, (int) round($size[1] * $scale));
        $preview = imagecreatetruecolor($width, $height);
        imagefill($preview, 0, 0, 0xFFFFFF);
        imagecopyresampled($preview, $original, 0, 0, 0, 0, $width, $height, $size[0], $size[1]);
        unset($original);

        if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
            $file = fopen('php://temp', 'w+b');
            if ($file !== false) {
                fwrite($file, $bytes);
                rewind($file);
                $metadata = @exif_read_data($file, 'IFD0');
                $orientation = is_array($metadata) ? (int) ($metadata['Orientation'] ?? 1) : 1;
                fclose($file);
                $preview = self::oriented($preview, $orientation);
            }
        }

        ob_start();
        try {
            return imagejpeg($preview, null, 82) ? (string) ob_get_contents() : null;
        } finally {
            ob_end_clean();
        }
    }

    private static function oriented(GdImage $image, int $orientation): GdImage
    {
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        }

        $angle = match ($orientation) {
            3, 4 => 180,
            5, 8 => 90,
            6, 7 => -90,
            default => 0,
        };

        return $angle === 0 ? $image : (imagerotate($image, $angle, 0xFFFFFF) ?: $image);
    }

    private static function heicPreview(string $bytes): ?string
    {
        if (! class_exists(Imagick::class)) {
            return null;
        }
        $file = tmpfile();
        if ($file === false) {
            return null;
        }
        try {
            $path = stream_get_meta_data($file)['uri'] ?? null;
            if (! is_string($path) || fwrite($file, $bytes) !== strlen($bytes) || ! fflush($file)) {
                return null;
            }
            $frame = 'heic:'.$path.'[0]';
            $image = new Imagick;
            $image->pingImage($frame);
            if ($image->getImageWidth() * $image->getImageHeight() > self::MAX_PIXELS) {
                return null;
            }
            $image->clear();
            $image->readImage($frame);
            $image->thumbnailImage(self::LONG_EDGE, self::LONG_EDGE, true);
            $image->stripImage();
            $image->setImageFormat('jpeg');
            $image->setImageCompressionQuality(82);

            return $image->getImageBlob();
        } catch (ImagickException) {
            return null;
        } finally {
            fclose($file);
        }
    }
}
