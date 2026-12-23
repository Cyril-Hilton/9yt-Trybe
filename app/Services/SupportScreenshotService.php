<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SupportScreenshotService
{
    public const MAX_BYTES = 3 * 1024 * 1024;

    public const MAX_PIXELS = 10000000;

    public function store(UploadedFile $file): string
    {
        if (! function_exists('imagecreatefromstring')) {
            $this->invalid('Screenshot uploads are temporarily unavailable. Please describe what happened in your message.');
        }
        if (! $file->isValid() || $file->getSize() > self::MAX_BYTES) {
            $this->invalid('Choose a screenshot smaller than 3 MB.');
        }
        $size = @getimagesize($file->getRealPath());
        $types = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_WEBP => 'webp'];
        if (! $size || ! isset($types[$size[2]]) || $size[0] < 1 || $size[1] < 1 || $size[0] * $size[1] > self::MAX_PIXELS) {
            $this->invalid('Use a PNG, JPG or WebP screenshot up to 10 megapixels. Crop a large screenshot before uploading.');
        }
        $image = @imagecreatefromstring(file_get_contents($file->getRealPath()));
        if (! $image) {
            $this->invalid('That image could not be read. Please save a new PNG or JPG screenshot.');
        }
        $canvas = imagecreatetruecolor($size[0], $size[1]);
        if (! $canvas) {
            imagedestroy($image);
            $this->invalid('That image is too large to process. Please crop it and try again.');
        }
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagecopy($canvas, $image, 0, 0, 0, 0, $size[0], $size[1]);
        imagedestroy($image);
        $stream = fopen('php://temp/maxmemory:3145728', 'w+b');
        $extension = $types[$size[2]];
        try {
            // Rebuild pixels on a fresh canvas: no EXIF, metadata, SVG or hidden payload is retained.
            $encoded = match ($extension) {
                'jpg' => imagejpeg($canvas, $stream, 88),
                'webp' => function_exists('imagewebp') ? imagewebp($canvas, $stream, 88) : false,
                default => imagepng($canvas, $stream, 9),
            };
            if (! $encoded || ftell($stream) > self::MAX_BYTES) {
                $this->invalid('Please crop or compress the screenshot to under 3 MB and try again.');
            }
            rewind($stream);
            $path = Str::uuid().'.'.$extension;
            $this->disk()->writeStream($path, $stream, ['visibility' => 'private']);

            return $path;
        } finally {
            fclose($stream);
            imagedestroy($canvas);
        }
    }

    public function absolutePath(string $path): string
    {
        abort_unless(preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}\.(?:png|jpg|webp)$/D', $path) && $this->disk()->exists($path), 404);

        return $this->disk()->path($path);
    }

    public function delete(?string $path): void
    {
        if ($path && preg_match('/^[a-f0-9-]{36}\.(?:png|jpg|webp)$/D', $path)) {
            $this->disk()->delete($path);
        }
    }

    private function disk()
    {
        return Storage::build([
            'driver' => 'local', 'root' => storage_path('app/private/support-screenshots'),
            'visibility' => 'private', 'directory_visibility' => 'private', 'throw' => true,
        ]);
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['screenshot' => $message]);
    }
}
