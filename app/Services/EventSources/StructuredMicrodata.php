<?php

namespace App\Services\EventSources;

use DOMDocument;
use DOMElement;
use DOMXPath;

/** Read explicit schema.org microdata without inferring dates or venues from prose. */
class StructuredMicrodata
{
    public function documents(string $html): array
    {
        if (! str_contains($html, 'itemscope') || ! preg_match('~schema\.org/~i', $html)) {
            return [];
        }
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            if (! $document->loadHTML($html, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR)) {
                return [];
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        $result = [];
        $scopes = (new DOMXPath($document))->query('//*[@itemscope and @itemtype]');
        foreach ($scopes as $scope) {
            if (! $scope instanceof DOMElement || count($result) >= 100) {
                break;
            }
            $type = $this->type($scope);
            if ($type === null || ! in_array($type, ['Event', 'MusicEvent', 'DanceEvent', 'SocialEvent', 'SportsEvent', 'Festival', 'ComedyEvent', 'TheaterEvent', 'ScreeningEvent', 'EducationEvent', 'BusinessEvent', 'ExhibitionEvent', 'FoodEvent', 'LiteraryEvent', 'VisualArtsEvent', 'Place', 'MusicVenue', 'NightClub', 'LocalBusiness', 'EntertainmentBusiness', 'PerformingArtsTheater', 'CivicStructure', 'StadiumOrArena'], true)) {
                continue;
            }
            // Nested Place/PostalAddress belongs to its parent Event. Avoid
            // treating it as a second, independent claim about the website.
            $parent = $scope->parentNode;
            while ($parent instanceof DOMElement && ! $parent->hasAttribute('itemscope')) {
                $parent = $parent->parentNode;
            }
            if ($parent instanceof DOMElement && $parent->hasAttribute('itemscope')) {
                continue;
            }
            $result[] = $this->item($scope, 0);
        }

        return $result;
    }

    private function item(DOMElement $scope, int $depth): array
    {
        $result = ['@type' => $this->type($scope)];
        if ($depth >= 5) {
            return $result;
        }
        $walk = function (DOMElement $node) use (&$walk, &$result, $depth): void {
            foreach ($node->childNodes as $child) {
                if (! $child instanceof DOMElement) {
                    continue;
                }
                $property = trim($child->getAttribute('itemprop'));
                if ($property !== '') {
                    $key = explode(' ', $property, 2)[0];
                    if (! preg_match('/^[A-Za-z][A-Za-z0-9]*$/D', $key)) {
                        continue;
                    }
                    $value = $child->hasAttribute('itemscope')
                        ? $this->item($child, $depth + 1)
                        : $this->value($child);
                    if ($value !== null && $value !== '') {
                        if (isset($result[$key])) {
                            $result[$key] = is_array($result[$key]) && array_is_list($result[$key])
                                ? [...$result[$key], $value] : [$result[$key], $value];
                        } else {
                            $result[$key] = $value;
                        }
                    }
                }
                if (! $child->hasAttribute('itemscope')) {
                    $walk($child);
                }
            }
        };
        $walk($scope);

        return $result;
    }

    private function type(DOMElement $scope): ?string
    {
        foreach (preg_split('/\s+/', trim($scope->getAttribute('itemtype'))) as $value) {
            if (preg_match('~^https?://schema\.org/([A-Za-z]+)$~iD', $value, $match)) {
                return $match[1];
            }
        }

        return null;
    }

    private function value(DOMElement $element): ?string
    {
        foreach (['content', 'datetime', 'href', 'src', 'value'] as $attribute) {
            if ($element->hasAttribute($attribute)) {
                return trim($element->getAttribute($attribute));
            }
        }

        return trim(preg_replace('/\s+/u', ' ', $element->textContent));
    }
}
