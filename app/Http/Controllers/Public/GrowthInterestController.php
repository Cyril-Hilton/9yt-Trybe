<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Services\Operations\GrowthMetricStore;
use Illuminate\Http\Request;

final class GrowthInterestController extends Controller
{
    public function __invoke(Request $request, GrowthMetricStore $metrics)
    {
        $interest = $request->validate([
            'interest' => ['required', 'in:'.implode(',', GrowthMetricStore::INTERESTS)],
        ])['interest'];
        if (! $request->hasSession() || ! config('app.key')) {
            return response()->json(['recorded' => false], 503);
        }
        $digest = hash_hmac('sha256', $request->session()->getId(), (string) config('app.key'));
        $metrics->recordInterest(gmdate('Y-m-d'), $interest, $digest);

        return response()->noContent();
    }
}
