<?php

namespace App\Services\EventSources;

use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** The inherited downloader pins public DNS and refuses redirects/non-raster bodies. */
class SocialFlyerArtwork extends SourceArtworkCache
{
    public function prepare(string $url, array $hosts, int $timeout): array
    {
        app(SourceUrlPolicy::class)->validate($url, $hosts);
        $body = $this->download($url, max(1, min(8, $timeout)));
        $webp = $this->optimize($body);
        $sha = hash('sha256', $body);
        $path = 'private/social-flyers/'.$sha.'.webp';
        if (! Storage::disk('local')->put($path, $webp, ['visibility' => 'private'])) {
            throw new RuntimeException('Flyer evidence could not be stored.');
        }

        return ['sha' => $sha, 'optimized_sha' => hash('sha256', $webp), 'path' => $path, 'webp' => $webp];
    }
}
