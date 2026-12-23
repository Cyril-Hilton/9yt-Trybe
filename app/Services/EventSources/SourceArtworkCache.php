<?php

namespace App\Services\EventSources;

use App\Models\Event;
use App\Support\MediaUrl;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/** Prepare imported flyers in background; rendering never downloads remote artwork. */
class SourceArtworkCache
{
    public const MAX_BYTES = 8_000_000;

    public const MAX_PIXELS = 30_000_000;

    public const MAX_DIMENSION = 1600;

    public const REFRESH_SECONDS = 86400;

    public function __construct(private SourceUrlPolicy $urls, private PublicHostResolver $resolver) {}

    public static function relativePath(string $remoteUrl): string
    {
        return 'events/source-artwork/'.hash('sha256', $remoteUrl).'.webp';
    }

    public function cachedPath(string $remoteUrl): ?string
    {
        $path = self::relativePath($remoteUrl);

        return Storage::disk('public')->exists($path) ? $path : null;
    }

    /** Local filesystem metadata only: rendering makes no HTTP or database calls. */
    public function cachedUrl(string $remoteUrl): ?string
    {
        $path = self::relativePath($remoteUrl);
        $absolute = Storage::disk('public')->path($path);
        clearstatcache(true, $absolute);
        $stat = @stat($absolute);
        if (! is_array($stat) || ! is_file($absolute)) {
            return null;
        }
        // Replacement is atomic, so even a same-second/same-size change has a
        // different inode. Identical optimized bytes are never replaced below.
        $version = substr(hash('sha256', implode(':', [$stat['mtime'], $stat['size'], $stat['ino'], $stat['ctime']])), 0, 24);
        $url = MediaUrl::fromPath($path);

        return $url.(str_contains($url, '?') ? '&' : '?').'v='.$version;
    }

    public function isDue(string $remoteUrl): bool
    {
        $state = Cache::get($this->stateKey($remoteUrl), []);

        if ((int) ($state['next_attempt_at'] ?? 0) <= now()->timestamp) {
            return true;
        }

        return ! empty($state['last_success_at']) && empty($state['failures']) && $this->cachedPath($remoteUrl) === null;
    }

    /** Source-owned imported events only; keep the original URL in the database. */
    public function refresh(Event $event, int $timeoutSeconds = 8): array
    {
        $url = (string) $event->banner_image;
        if (! $this->isDue($url)) {
            return ['status' => $this->cachedPath($url) ? 'fresh' : 'backoff'];
        }
        $state = Cache::get($this->stateKey($url), []);
        try {
            $record = $event->sourceRecord;
            $source = $record?->source;
            $definition = $source ? app(ConfiguredEventSources::class)->definition($source->key) : null;
            if ($event->status !== 'approved' || ! $event->is_external || ! $record || ! $source || ! $source->canAutoPublish()
                || ! is_array($definition) || empty($definition['enabled']) || empty($definition['official'])
                || ($record->payload['artwork_url'] ?? null) !== $url) {
                throw new RuntimeException('Artwork must belong to an approved, verified import source.');
            }
            $url = $this->urls->validate($url, $definition['artwork_hosts'] ?? []);
            $variantUrl = null;
            try {
                $body = $this->download($url, min(15, max(1, $timeoutSeconds)));
            } catch (Throwable $exception) {
                if (! str_contains($exception->getMessage(), 'Artwork exceeds the download limit.')) {
                    throw $exception;
                }
                // Some official pages expose a smaller, high-resolution
                // rendition of the exact same flyer. Use one only when that
                // URL is present on the verified event page and passes the
                // source's existing host and secure-download checks.
                [$body, $variantUrl] = $this->downloadOfficialVariant(
                    $url, (string) $record->source_url, $definition, $timeoutSeconds
                );
            }
            $webp = $this->optimize($body);
            $disk = Storage::disk('public');
            $path = self::relativePath($url);
            $same = $disk->exists($path) && hash_equals(hash('sha256', $webp), hash('sha256', $disk->get($path)));
            if (! $same) {
                $temporary = $path.'.'.bin2hex(random_bytes(8)).'.tmp';
                try {
                    if (! $disk->put($temporary, $webp, ['visibility' => 'public']) || ! $disk->move($temporary, $path)) {
                        throw new RuntimeException('Optimized artwork could not be stored.');
                    }
                } finally {
                    if ($disk->exists($temporary)) {
                        $disk->delete($temporary);
                    }
                }
            }
            Cache::put($this->stateKey($url), [
                'next_attempt_at' => now()->timestamp + self::REFRESH_SECONDS,
                'last_success_at' => now()->timestamp,
                'failures' => 0,
                'source_bytes' => strlen($body),
                'cached_bytes' => strlen($webp),
                'source_variant_url' => $variantUrl,
            ], now()->addDays(30));

            return ['status' => $same ? 'fresh' : 'cached', 'path' => $path, 'unchanged' => $same,
                'source_bytes' => strlen($body), 'cached_bytes' => strlen($webp), 'source_variant_url' => $variantUrl];
        } catch (Throwable $exception) {
            $failures = min(8, (int) ($state['failures'] ?? 0) + 1);
            Cache::put($this->stateKey($url), [
                ...$state,
                'next_attempt_at' => now()->timestamp + min(86400, 900 * (2 ** ($failures - 1))),
                'failures' => $failures,
            ], now()->addDays(30));

            // Keep previously verified local artwork when the upstream provider is unavailable.
            return ['status' => 'failed', 'retained' => $this->cachedPath($url) !== null, 'reason' => $this->safeReason($exception)];
        }
    }

    /** The official detail page must explicitly publish the alternative URL. */
    private function downloadOfficialVariant(string $original, string $sourceUrl, array $definition, int $timeoutSeconds): array
    {
        $sourceUrl = $this->urls->validate($sourceUrl, $definition['allowed_hosts'] ?? []);
        $page = app(EventSourceFetcher::class)->fetch([
            'url' => $sourceUrl, 'allowed_hosts' => $definition['allowed_hosts'] ?? [],
            '_timeout' => min(6, max(1, $timeoutSeconds)),
        ]);
        $parts = parse_url($original);
        $path = $parts['path'] ?? '';
        $extension = pathinfo($path, PATHINFO_EXTENSION);
        if (! empty($parts['query']) || ! in_array(strtolower($extension), ['jpg', 'jpeg', 'png', 'webp'], true)) {
            throw new RuntimeException('Artwork exceeds the download limit.');
        }
        $stem = substr($original, 0, strlen($original) - strlen($extension) - 1);
        foreach (['-1440x810', '-800x450'] as $size) {
            $variant = $stem.$size.'.'.$extension;
            if (! str_contains($page, $variant)) {
                continue;
            }
            $variant = $this->urls->validate($variant, $definition['artwork_hosts'] ?? []);
            if (parse_url($variant, PHP_URL_HOST) !== parse_url($original, PHP_URL_HOST)) {
                continue;
            }
            try {
                return [$this->download($variant, min(15, max(1, $timeoutSeconds))), $variant];
            } catch (Throwable) {
                // A smaller official rendition may still exceed the limit or
                // disappear. Keep the normal failure/backoff behavior.
            }
        }

        throw new RuntimeException('Artwork exceeds the download limit.');
    }

    protected function download(string $url, int $timeoutSeconds): string
    {
        $host = parse_url($url, PHP_URL_HOST);
        $addresses = $this->resolver->resolve($host);
        if (! defined('CURLOPT_RESOLVE')) {
            throw new RuntimeException('Secure artwork fetching requires cURL.');
        }
        $address = $addresses[0];
        $address = str_contains($address, ':') ? "[{$address}]" : $address;
        $response = Http::connectTimeout(min(3, $timeoutSeconds))->timeout($timeoutSeconds)
            ->withHeaders(['Accept' => 'image/webp,image/jpeg,image/png', 'Accept-Encoding' => 'identity', 'User-Agent' => '9ytTrybe-OfficialArtwork/1.0'])
            ->withOptions([
                'allow_redirects' => false,
                'proxy' => '',
                'verify' => true,
                'decode_content' => false,
                'curl' => [CURLOPT_RESOLVE => ["{$host}:443:{$address}"]],
                'on_headers' => function ($response) {
                    if ((int) $response->getHeaderLine('Content-Length') > self::MAX_BYTES) {
                        throw new RuntimeException('Artwork exceeds the download limit.');
                    }
                },
                'progress' => function ($downloadSize, $downloaded) {
                    if ($downloaded > self::MAX_BYTES || $downloadSize > self::MAX_BYTES) {
                        throw new RuntimeException('Artwork exceeds the download limit.');
                    }
                },
            ])->get($url);
        if (! $response->successful()) {
            throw new RuntimeException('Artwork source returned an unsuccessful response.');
        }
        $mime = strtolower(trim(explode(';', $response->header('Content-Type') ?? '')[0]));
        // Some official CDNs label valid JPEG data as octet-stream. Magic bytes are checked below.
        if (! in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'application/octet-stream', 'binary/octet-stream'], true)) {
            throw new RuntimeException('Artwork must be a JPEG, PNG or WebP raster image.');
        }
        $body = $response->body();
        if ($body === '' || strlen($body) > self::MAX_BYTES) {
            throw new RuntimeException('Artwork is empty or exceeds the download limit.');
        }

        return $body;
    }

    protected function optimize(string $body): string
    {
        if (! function_exists('imagecreatefromstring') || ! function_exists('imagewebp')) {
            throw new RuntimeException('WebP image optimization is unavailable.');
        }
        $info = @getimagesizefromstring($body);
        if (! $info || ! in_array($info[2] ?? null, [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            throw new RuntimeException('Artwork must be a JPEG, PNG or WebP raster image.');
        }
        [$width, $height] = $info;
        if ($width < 1 || $height < 1 || $width > 20000 || $height > 20000 || $width * $height > self::MAX_PIXELS) {
            throw new RuntimeException('Artwork dimensions exceed the safe decoding limit.');
        }
        $memoryLimit = $this->memoryLimitBytes();
        if ($memoryLimit > 0 && $width * $height * 8 + 20_000_000 > $memoryLimit - memory_get_usage(true)) {
            throw new RuntimeException('Artwork exceeds the available image processing memory.');
        }
        $source = @imagecreatefromstring($body);
        if ($source === false) {
            throw new RuntimeException('Artwork contains invalid image data.');
        }
        $canvas = null;
        try {
            $ratio = min(1, self::MAX_DIMENSION / max($width, $height));
            $targetWidth = max(1, (int) round($width * $ratio));
            $targetHeight = max(1, (int) round($height * $ratio));
            $canvas = imagecreatetruecolor($targetWidth, $targetHeight);
            if ($canvas === false) {
                throw new RuntimeException('The artwork image could not be resized.');
            }
            imagealphablending($canvas, false);
            imagesavealpha($canvas, true);
            imagefilledrectangle($canvas, 0, 0, $targetWidth, $targetHeight, imagecolorallocatealpha($canvas, 0, 0, 0, 127));
            if (! imagecopyresampled($canvas, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height)) {
                throw new RuntimeException('The artwork image could not be resized.');
            }
            ob_start();
            try {
                if (! imagewebp($canvas, null, 88)) {
                    throw new RuntimeException('The artwork image could not be encoded.');
                }
                $output = ob_get_contents();
            } finally {
                ob_end_clean();
            }
            if (! is_string($output) || $output === '') {
                throw new RuntimeException('The optimized artwork was empty.');
            }

            return $output;
        } finally {
            if ($canvas) {
                imagedestroy($canvas);
            }
            imagedestroy($source);
        }
    }

    private function memoryLimitBytes(): int
    {
        $value = trim((string) ini_get('memory_limit'));
        if ($value === '-1' || $value === '') {
            return -1;
        }
        $suffix = strtolower(substr($value, -1));

        return (int) $value * (match ($suffix) {
            'g' => 1024 ** 3, 'm' => 1024 ** 2, 'k' => 1024, default => 1
        });
    }

    private function stateKey(string $remoteUrl): string
    {
        return 'event-source-artwork:'.hash('sha256', $remoteUrl);
    }

    private function safeReason(Throwable $exception): string
    {
        // Never place provider response bodies, signed query strings, or secrets in command output.
        return $exception instanceof RuntimeException && ! str_contains($exception->getMessage(), 'http')
            ? mb_substr($exception->getMessage(), 0, 180)
            : 'Artwork could not be refreshed; the previous cached image has been retained when available.';
    }
}
