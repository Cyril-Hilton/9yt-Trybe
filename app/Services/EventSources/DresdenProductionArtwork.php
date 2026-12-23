<?php

namespace App\Services\EventSources;

use Carbon\CarbonImmutable;
use DOMDocument;
use DOMElement;
use DOMXPath;

/** Match an announced Dresden performance to its own official production gallery. */
class DresdenProductionArtwork
{
    private const ORIGIN = 'https://www.staatsschauspiel-dresden.de';

    public function __construct(private EventSourceFetcher $fetcher, private SourceUrlPolicy $urls) {}

    public function detailUrl(string $calendar, array $payload): ?string
    {
        if (! is_string($payload['title'] ?? null) || ! is_string($payload['start_date'] ?? null)
            || ($payload['timezone'] ?? null) !== 'Europe/Berlin') {
            return null;
        }
        $expected = CarbonImmutable::parse($payload['start_date'])->setTimezone('Europe/Berlin');
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            if (! $document->loadHTML($calendar, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR)) {
                return null;
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new DOMXPath($document);
        $matches = [];
        foreach ($xpath->query('//*[@itemscope and @itemtype="http://schema.org/Event"]') as $event) {
            if (! $event instanceof DOMElement) {
                continue;
            }
            $start = $xpath->query('.//meta[@itemprop="startDate"]', $event)->item(0);
            $title = $xpath->query('.//h3/a/span[@itemprop="name"]', $event)->item(0);
            $link = $xpath->query('.//h3/a[@href]', $event)->item(0);
            if (! $start instanceof DOMElement || ! $title || ! $link instanceof DOMElement
                || VerifiedVenueIdentity::name($title->textContent) !== VerifiedVenueIdentity::name($payload['title'])) {
                continue;
            }
            $wall = $start->getAttribute('content');
            if (! preg_match('/^20\d{2}-[01]\d-[0-3]\dT[0-2]\d:[0-5]\d:[0-5]\d$/D', $wall)
                || $wall !== $expected->format('Y-m-d\TH:i:s')) {
                continue;
            }
            $path = $link->getAttribute('href');
            if (preg_match('~^/spielplan/monatsplan/[a-z0-9-]+/[0-9]+/$~D', $path)) {
                $matches[self::ORIGIN.$path] = true;
            }
        }

        return count($matches) === 1 ? array_key_first($matches) : null;
    }

    public function productionImage(string $detail): ?string
    {
        if (! preg_match('~<div\b[^>]*class="fullsize productionGallery"[^>]*>.*?data-image-url="(/content-images/image720/[a-z0-9/_.-]+\.(?:jpe?g|png|webp))"~is', $detail, $match)) {
            return null;
        }

        return self::ORIGIN.$match[1];
    }

    public function recover(string $calendar, array $payload, array $definition, int $timeout): ?string
    {
        if (($definition['url'] ?? null) !== self::ORIGIN.'/spielplan/monatsplan/'
            && ! str_starts_with((string) ($definition['url'] ?? ''), self::ORIGIN.'/')) {
            return null;
        }
        $detail = $this->detailUrl($calendar, $payload);
        if ($detail === null) {
            return null;
        }
        $detail = $this->urls->validate($detail, $definition['allowed_hosts'] ?? []);
        $html = $this->fetcher->fetch([...$definition, 'url' => $detail, 'format' => 'jsonld', '_timeout' => min(6, max(1, $timeout))]);
        $image = $this->productionImage($html);

        return $image === null ? null : $this->urls->validate($image, $definition['artwork_hosts'] ?? []);
    }
}
