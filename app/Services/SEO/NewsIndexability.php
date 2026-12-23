<?php

namespace App\Services\SEO;

use App\Models\Article;
use App\Models\Event;

/** Keep derivative event previews out of search while allowing substantial original guides. */
final class NewsIndexability
{
    public function indexable(Article $article): bool
    {
        if ($article->source_event_id !== null || $article->event_preview_status !== null) {
            return false;
        }
        if ($article->category !== 'event-guide') {
            return true;
        }

        $content = (string) $article->content;
        if (str_word_count(strip_tags(preg_replace('~https?://\S+~', '', $content))) < 180) {
            return false;
        }
        preg_match_all('~https://(?:www\.)?9yttrybe\.com/events/([A-Za-z0-9-]+)~i', $content, $matches);
        $slugs = array_values(array_unique($matches[1] ?? []));
        if (count($slugs) < 3) {
            return false;
        }

        return Event::approved()->whereIn('slug', $slugs)->where('start_date', '>=', now())->count() >= 3;
    }
}
