<?php

namespace App\Services\SEO;

use App\Models\Event;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class CalendarSeoMaintenance
{
    public const HEALTH_KEY = 'seo:calendar:health';

    public function __construct(private EventSeoAutomation $seo, private IndexNowService $indexNow) {}

    /** Bounded gap repair only. EventObserver immediately maintains actual event edits. */
    public function run(int $limit = 500, bool $dryRun = false): array
    {
        $limit = max(1, min(5000, $limit));
        $report = ['checked_at' => now()->toIso8601String(), 'processed' => 0, 'updated' => 0, 'dry_run' => $dryRun, 'errors' => []];
        $events = $this->missing()->with('categories')->orderBy('id')->limit($limit)->get();
        foreach ($events as $event) {
            $report['processed']++;
            if ($dryRun) {
                continue;
            }
            try {
                $changed = DB::transaction(function () use ($event): bool {
                    $current = Event::whereKey($event->id)->lockForUpdate()->first();
                    if ($current && $this->seo->prepare($current)) {
                        $url = $current->public_url;
                        DB::afterCommit(fn () => $this->indexNow->queueUrls([$url]));

                        return true;
                    }

                    return false;
                });
                if ($changed) {
                    $report['updated']++;
                }
            } catch (Throwable $exception) {
                $report['errors'][] = ['event_id' => $event->id, 'reason' => mb_substr($exception->getMessage(), 0, 250)];
            }
        }
        $report += [
            'approved_events' => Event::approved()->count(),
            'upcoming_approved_events' => Event::approved()->upcoming()->count(),
            'missing_meta_titles' => Event::approved()->whereRaw("TRIM(COALESCE(meta_title, '')) = ''")->count(),
            'missing_meta_descriptions' => Event::approved()->whereRaw("TRIM(COALESCE(meta_description, '')) = ''")->count(),
            'missing_tags' => Event::approved()->where(fn ($query) => $query->whereNull('ai_tags')->orWhereJsonLength('ai_tags', 0))->count(),
            'missing_faqs' => Event::approved()->where(fn ($query) => $query->whereNull('ai_faqs')->orWhereJsonLength('ai_faqs', 0))->count(),
            'remaining_events_with_gaps' => $this->missing()->count(),
            'pending_indexnow_urls' => count((array) Cache::get('seo:indexnow:pending_urls', [])),
            'paid_api_requests' => 0,
        ];
        $report['status'] = $report['errors'] !== [] ? 'degraded' : ($report['remaining_events_with_gaps'] > 0 ? 'backlog' : 'healthy');
        if (! $dryRun) {
            Cache::forever(self::HEALTH_KEY, $report);
        }

        return $report;
    }

    private function missing(): Builder
    {
        return Event::approved()->where(function ($query) {
            $query->whereRaw("TRIM(COALESCE(meta_title, '')) = ''")
                ->orWhereRaw("TRIM(COALESCE(meta_description, '')) = ''")
                ->orWhereNull('ai_tags')->orWhereJsonLength('ai_tags', 0)
                ->orWhereNull('ai_faqs')->orWhereJsonLength('ai_faqs', 0);
        });
    }
}
