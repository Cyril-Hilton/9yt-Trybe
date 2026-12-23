<?php

namespace App\Models;

use App\Support\MediaUrl;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Article extends Model
{
    use HasFactory;

    protected $table = 'news_articles';

    protected $fillable = [
        'title',
        'slug',
        'type',
        'category',
        'description',
        'content',
        'image_path',
        'source_name',
        'source_url',
        'author',
        'meta_title',
        'meta_description',
        'is_published',
        'published_at',
        'source_event_id',
        'source_facts_hash',
        'source_render_hash',
        'source_event_facts',
        'event_preview_status',
        'country_code',
        'city',
    ];

    protected $casts = [
        'is_published' => 'boolean',
        'published_at' => 'datetime',
        'source_event_facts' => 'array',
    ];

    protected static function booted(): void
    {
        $invalidate = static function (): void {
            \Illuminate\Support\Facades\DB::afterCommit(static function (): void {
                \Illuminate\Support\Facades\Cache::forever('public:articles:revision', (string) \Illuminate\Support\Str::uuid());
                \Illuminate\Support\Facades\Cache::forget('news:owned:entertainment');
            });
        };
        static::saved(static function (Article $article) use ($invalidate): void {
            if ($article->wasRecentlyCreated || $article->wasChanged()) $invalidate();
        });
        static::deleted($invalidate);
    }

    public function getImageUrlAttribute()
    {
        if ($this->source_event_id && $this->image_path && str_starts_with($this->image_path, 'https://')) {
            $cached = app(\App\Services\EventSources\SourceArtworkCache::class)->cachedUrl($this->image_path);
            if ($cached) return $cached;
        }
        return MediaUrl::fromPath($this->image_path);
    }

    public function sourceEvent()
    {
        return $this->belongsTo(Event::class, 'source_event_id');
    }

    public function getPublicUrlAttribute(): string
    {
        return $this->type === 'news' ? route('news.show', $this->slug) : route('blog.show', $this->slug);
    }
}
