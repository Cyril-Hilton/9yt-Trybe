<?php

namespace App\Observers;

use App\Models\Article;
use App\Services\News\NewsService;
use App\Services\SEO\IndexNowService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class ArticleObserver
{
    public function created(Article $article): void
    {
        $this->queue($article);
    }

    public function updated(Article $article): void
    {
        if ($article->wasChanged(['is_published', 'published_at', 'slug', 'type', 'title', 'description', 'content', 'image_path', 'meta_title', 'meta_description', 'source_url', 'country_code', 'city'])) {
            $this->queue($article, true);
        }
    }

    public function deleted(Article $article): void
    {
        $this->queue($article);
    }

    private function queue(Article $article, bool $includeBefore = false): void
    {
        $urls = $this->publicUrl($article->getAttributes());
        if ($includeBefore) $urls = array_merge($urls, $this->publicUrl($article->getRawOriginal()));
        if ($urls) DB::afterCommit(fn () => app(IndexNowService::class)->queueUrls(array_values(array_unique($urls))));
    }

    private function publicUrl(array $attributes): array
    {
        if (empty($attributes['is_published']) || empty($attributes['slug']) || empty($attributes['published_at'])
            || CarbonImmutable::parse($attributes['published_at'])->isFuture()) return [];
        $type = $attributes['type'] ?? 'news';
        if (! in_array($type, ['blog', 'news'], true)) return [];
        if ($type === 'news') {
            // Automatically generated event previews repeat their event pages;
            // they remain readable but are not submitted as search landing pages.
            if (! empty($attributes['source_event_id']) || ! empty($attributes['event_preview_status'])) return [];
            $host = strtolower(parse_url($attributes['source_url'] ?? '', PHP_URL_HOST) ?: '');
            $owned = ! $host || in_array($host, ['9yttrybe.com', 'www.9yttrybe.com', strtolower(parse_url(config('app.url'), PHP_URL_HOST) ?: '')], true);
            if (! $owned || ! app(NewsService::class)->isEntertainmentArticle(['title' => $attributes['title'] ?? '', 'description' => $attributes['description'] ?? ''])) return [];
        }

        return [url('/'.$type.'/'.$attributes['slug'])];
    }
}
