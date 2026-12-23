<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Services\SEO\CityEventGuideCatalog;

final class CityEventGuideController extends Controller
{
    public function show(string $country, string $city, CityEventGuideCatalog $catalog)
    {
        abort_unless(preg_match('/^[A-Z]{2}$/D', $country) && preg_match('/^[a-z0-9][a-z0-9-]{0,90}$/D', $city), 404);
        $entry = $catalog->find($country, $city);
        abort_unless($entry !== null, 404);
        $events = Event::approved()->upcoming()
            ->where('country_code', $entry['country_code'])->where('city', $entry['city'])
            ->whereNotNull('slug')->where('slug', '!=', '')
            ->orderBy('start_date')->limit(30)->get();
        abort_unless($events->count() >= 3, 404);

        return view('public.places.city-events', ['entry' => $entry, 'events' => $events]);
    }
}
