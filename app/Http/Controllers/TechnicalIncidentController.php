<?php

namespace App\Http\Controllers;

use App\Services\Operations\TechnicalIncidentFeed;
use Illuminate\Http\Request;

class TechnicalIncidentController extends Controller
{
    public function __invoke(Request $request, TechnicalIncidentFeed $feed)
    {
        $feed->authenticate($request);

        return response()->json($feed->payload())->withHeaders([
            'Cache-Control' => 'private, no-store, max-age=0', 'Pragma' => 'no-cache', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
