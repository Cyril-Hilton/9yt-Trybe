<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Services\Operations\GrowthMetricStore;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

final class ExternalEventBookingController extends Controller
{
    public function __invoke(Request $request, string $slug)
    {
        $event = Event::where('slug', $slug)->approved()->firstOrFail();
        abort_unless($event->is_external, 404);

        $url = trim((string) $event->external_ticket_url);
        $parts = $url !== '' ? parse_url($url) : null;
        $hasUrl = filter_var($url, FILTER_VALIDATE_URL)
            && is_array($parts)
            && strtolower($parts['scheme'] ?? '') === 'https'
            && ! empty($parts['host'])
            && str_contains($parts['host'], '.')
            && ! filter_var(trim($parts['host'], '[]'), FILTER_VALIDATE_IP)
            && ! preg_match('/(?:^|\\.)(?:localhost|local|internal|invalid|test)$/iD', $parts['host'])
            && ! isset($parts['user']) && ! isset($parts['pass']);
        abort_unless($hasUrl || $event->external_ussd_code || $event->external_reservation_phone, 404);

        if (! Auth::guard('web')->check()) {
            $return = route('events.show', $event->slug).'#booking';
            $request->session()->put('url.intended', $return);
            $this->record($request, 'external_booking_intent');

            $authRoute = $request->input('choice') === 'login' ? 'user.login' : 'user.register';

            return redirect()->route($authRoute, ['redirect' => $return]);
        }

        if (! $hasUrl) return redirect()->to(route('events.show', $event->slug).'#booking');

        $this->record($request, 'external_booking_outbound');

        return redirect()->away($url, 303);
    }

    private function record(Request $request, string $interest): void
    {
        if (! $request->hasSession() || ! config('app.key')) return;
        if (preg_match('/bot|crawler|spider|headless|lighthouse|9yt-trybe\/health/i', $request->userAgent() ?? '')) return;

        try {
            $digest = hash_hmac('sha256', $request->session()->getId(), (string) config('app.key'));
            app(GrowthMetricStore::class)->recordInterest(gmdate('Y-m-d'), $interest, $digest);
        } catch (\Throwable $e) {
            // Ticket access must work even if aggregate measurement is unavailable.
        }
    }
}
