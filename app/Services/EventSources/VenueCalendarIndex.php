<?php

namespace App\Services\EventSources;

use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use RuntimeException;
use Throwable;

/** Bounded, same-host event links from an official venue's calendar index. */
class VenueCalendarIndex
{
    public const MAX_DETAILS = 19;

    public function __construct(private SourceUrlPolicy $urls) {}

    /** Keep date-only closing bounds through the end of the venue's local day. */
    public function isCurrentAnnouncement(array $row, CarbonImmutable $now, string $defaultTimezone): bool
    {
        $raw = $row['end_date'] ?? null;
        if (! is_string($raw)) {
            return true; // The normalizer reports missing or malformed dates.
        }
        try {
            $timezone = $row['timezone'] ?? $defaultTimezone;
            $end = CarbonImmutable::parse($raw, $timezone);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $raw) === 1) {
                $end = $end->endOfDay();
            }

            return $end->gt($now);
        } catch (Throwable) {
            return true; // Let the normalizer review invalid date evidence.
        }
    }

    public function details(string $body, string $indexUrl, string $host): array
    {
        if (strlen($body) > EventSourceFetcher::MAX_BYTES) {
            throw new RuntimeException('The venue calendar index is too large.');
        }
        preg_match_all('~<a\b[^>]*\bhref\s*=\s*[\'"]([^\'"]+)[\'"]~is', $body, $matches);
        $links = [];
        foreach ($matches[1] as $href) {
            try {
                $decoded = html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $url = (string) UriResolver::resolve(new Uri($indexUrl), new Uri($decoded));
                $url = $this->urls->validate($url, [$host]);
                $path = (string) parse_url($url, PHP_URL_PATH);
                // Some official venue platforms place detail pages beneath an
                // explicit /detail/ segment (for example /events/detail/act).
                // Keep the path shape narrow and same-host.
                if ((! preg_match('~^/(?:[a-z]{2}/)?(?:events?|eventsandshows|events-and-shows|evenements?|eventi|calendar|whats-on|gigs?|programme|programm|program|programs|movies|special_events|shows?|agenda|comedy-show|coming-events|evenemang|spielplan|repertoar|repertuar|kalendarium|spektakle|wydarzenia|programmation|spectacles|pieces|programacion|cartelera|programacao|espetaculos|veranstaltungen|konzerte|termine|voorstellingen)/(?!detail/?$)(?:detail/)?[^/]+/?$~iD', $path)
                    && ! preg_match('~^/(?:event|event-details)/(?!detail/?$)[^/]+/?$~iD', $path)
                    // Suhai Music Hall's reviewed São Paulo programme uses
                    // the singular /evento/<slug>/ for its own shows.
                    // Do not grant that path shape to arbitrary publishers.
                    && ! ($host === 'suhaimusichall.com.br'
                        && rtrim((string) parse_url($indexUrl, PHP_URL_PATH), '/') === '/eventos'
                        && preg_match('~^/evento/[a-z0-9][a-z0-9-]{0,180}/?$~iD', $path))
                    && ! preg_match('~^/evenemang/[^/]+/[^/]+/?$~iD', $path)
                    // Some venue publishers put all productions under a
                    // shared /whats-on/productions/ path. The event page
                    // still has to state this verified venue and a future
                    // date before the source can be accepted.
                    && ! preg_match('~^/whats-on/productions/[^/]+/?$~iD', $path))
                    // Publisher templates may expose literal `data.link` or
                    // `data.full_url` hrefs. A fragment/query on the index
                    // itself is likewise not a distinct event detail.
                    || rtrim($path, '/') === rtrim((string) parse_url($indexUrl, PHP_URL_PATH), '/')
                    || preg_match('~/(?:data\.(?:link|full_url))/?$~iD', $path)
                    || str_ends_with(strtolower($path), '.ics')
                    // The Events Calendar uses these paths for date and view
                    // navigation. They are not individual announcements, and
                    // can fill the entire bounded detail budget before a real
                    // /event/<slug>/ link is reached.
                    || preg_match('~^/(?:events?|calendar)/(?:\d{4}-\d{2}-\d{2}|list|month|week|day|today)/?$~iD', $path)
                    // Navigation and sales pages can appear before every show
                    // in an official calendar. Do not spend the bounded detail
                    // probes on them or let them displace actual announcements.
                    || preg_match('~^/(?:events?|calendar)/(?:accessibility|about|faq|faqs|membership|memberships|season|season-tickets|subscription|subscriptions|groups|group-sales|rush-tickets|gift-cards|donate|support-us)/?$~iD', $path)
                    // Navigation links such as /shows/calendar/ are indexes,
                    // not event details. Their empty JSON-LD must not poison
                    // an otherwise valid refresh cycle.
                    || preg_match('~/(?:calendar|events?|evenements?|shows?|whats-on|index)/?$~iD', $path)) {
                    continue;
                }
                // Calendar download and tracking variants must not become
                // separate JSON-LD detail requests or waste the page budget.
                $url = $this->urls->validate('https://'.$host.$path, [$host]);
                if (isset($links[$url])) {
                    continue;
                }
                $links[$url] = true;
            } catch (Throwable) {
                continue;
            }
            if (count($links) >= self::MAX_DETAILS) {
                break;
            }
        }

        // Explicit detail URLs tend to be actual announcements. Generic
        // /events/<slug> links may also be navigation such as archive or
        // buying advice, so let confirmed detail shapes use the bounded
        // verifier probes first while preserving the site's order within
        // each group.
        $explicit = [];
        $other = [];
        foreach (array_keys($links) as $url) {
            if (str_contains((string) parse_url($url, PHP_URL_PATH), '/detail/')) {
                $explicit[] = $url;
            } else {
                $other[] = $url;
            }
        }

        return [...$explicit, ...$other];
    }
}
