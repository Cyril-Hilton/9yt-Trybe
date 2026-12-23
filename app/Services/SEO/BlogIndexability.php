<?php

namespace App\Services\SEO;

use App\Models\Article;
use App\Models\Event;

/** Keep thin or stale automatic roundups readable without advertising them as search landing pages. */
class BlogIndexability
{
    public function indexable(Article $article): bool
    {
        if ($article->category !== 'whats-on') {
            return true;
        }

        $content = (string) $article->content;
        preg_match_all('~https://(?:www\.)?9yttrybe\.com/events/([A-Za-z0-9-]+)~i', $content, $matches);
        $slugs = array_values(array_unique($matches[1] ?? []));
        if (count($slugs) < 3 || str_word_count(strip_tags(preg_replace('~https?://\S+~', '', $content))) < 80) {
            return false;
        }

        return Event::approved()->whereIn('slug', $slugs)->where('start_date', '>=', now())->count() >= 3;
    }
}
