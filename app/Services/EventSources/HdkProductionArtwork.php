<?php

namespace App\Services\EventSources;

use DOMDocument;
use DOMElement;
use DOMXPath;

/** The Karlín programme uses one production page for many dated performances. */
class HdkProductionArtwork
{
    private const ORIGIN = 'https://www.hdk.cz';

    public function __construct(private SourceUrlPolicy $urls) {}

    public function recover(string $sourceUrl, string $html, array $payload, array $definition): ?string
    {
        if (! preg_match('~^https://www\.hdk\.cz/repertoar/[a-z0-9-]+/?$~D', $sourceUrl)
            || ! is_string($payload['title'] ?? null)
            || VerifiedVenueIdentity::name($payload['title']) === '') {
            return null;
        }
        $this->urls->validate($sourceUrl, $definition['allowed_hosts'] ?? []);

        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            // libxml's HTML parser otherwise treats the publisher's UTF-8
            // Czech headings as Latin-1, breaking exact title corroboration.
            if (! $document->loadHTML('<?xml encoding="UTF-8"?>'.$html, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR)) {
                return null;
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new DOMXPath($document);
        $main = $xpath->query('//main[contains(concat(" ", normalize-space(@class), " "), " page-performance ")]');
        if ($main->length !== 1) {
            return null;
        }
        $headings = $xpath->query('.//h1', $main->item(0));
        if ($headings->length !== 1 || ! $this->headlineMatches($headings->item(0)->textContent, $payload['title'])) {
            return null;
        }

        $images = [];
        foreach ($xpath->query('.//img[@src][@alt]', $main->item(0)) as $image) {
            if (! $image instanceof DOMElement
                || VerifiedVenueIdentity::name($image->getAttribute('alt')) !== VerifiedVenueIdentity::name($payload['title'])) {
                continue;
            }
            $path = $image->getAttribute('src');
            if (preg_match('~^/assets/components/phpthumbof/cache/[a-zA-Z0-9_.-]+\.(?:jpe?g|png|webp)$~D', $path)) {
                $images[self::ORIGIN.$path] = true;
            }
        }
        if (count($images) !== 1) {
            return null;
        }

        return $this->urls->validate(array_key_first($images), $definition['artwork_hosts'] ?? []);
    }

    private function headlineMatches(string $headline, string $title): bool
    {
        if (VerifiedVenueIdentity::name($headline) === VerifiedVenueIdentity::name($title)) {
            return true;
        }
        $headline = trim(preg_replace('/\s+/u', ' ', $headline) ?? '');
        $title = trim(preg_replace('/\s+/u', ' ', $title) ?? '');

        // Some HDK show headings add a tagline after the exact production
        // name. Only a clearly delimited suffix is safe; a numeric sequel or
        // another show's title must not be inferred as the same production.
        return preg_match('/^'.preg_quote($title, '/').'(?:\s+[–—-]\s+|:\s+)\S/iu', $headline) === 1;
    }
}
