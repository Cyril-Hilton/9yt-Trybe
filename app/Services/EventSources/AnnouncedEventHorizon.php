<?php

namespace App\Services\EventSources;

use Carbon\CarbonImmutable;

/** A ceiling for explicit dated announcements, never a recurrence-generation horizon. */
final class AnnouncedEventHorizon
{
    public static function days(): int
    {
        return min(1095, max(1, (int) config('event_sources.horizon_days', 1095)));
    }

    public static function limit(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC')->addDays(self::days())->endOfDay();
    }
}
