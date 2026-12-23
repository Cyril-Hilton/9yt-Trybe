<?php

namespace App\Console\Commands;

use App\Models\Event;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class CheckPublicHealth extends Command
{
    protected $signature = 'health:check-public';

    protected $description = 'Check the public site and record HTTP status and response time.';

    public function handle(): int
    {
        $base = rtrim(config('services.public_health.url', 'https://9yttrybe.com'), '/');
        $paths = ['/', '/events', '/news', '/places', '/user/login', '/user/register', '/blog', '/shop', '/robots.txt', '/sitemap.xml'];
        $activeEvent = Event::where('status', 'approved')
            ->where('start_date', '>=', now()->subDay())
            ->orderBy('start_date')
            ->first();
        if ($activeEvent) {
            $paths[] = '/events/' . $activeEvent->slug;
        }
        $failed = 0;
        $results = [];
        $agent = app(\App\Services\Operations\OperationsAgent::class);

        foreach ($paths as $path) {
            $started = microtime(true);
            try {
                $response = Http::withHeaders(['User-Agent'=>'9YT-Trybe/health'])->timeout(12)->retry(2, 500)->withOptions(['allow_redirects' => true])->get($base . $path);
                $status = $response->status();
                $body = $response->body();
                $parking = str_contains($body, 'assets.abovedomains.com') || str_contains($body, 'This domain may be for sale');
                $ok = $status >= 200 && $status < 400 && !$parking;
            } catch (Throwable $exception) {
                $status = 0;
                $ok = false;
                $this->warn(get_class($exception) . ': ' . $exception->getMessage());
            }

            $durationMs = (int) round((microtime(true) - $started) * 1000);
            $result = ['path' => $path, 'status' => $status, 'duration_ms' => $durationMs, 'ok' => $ok];
            Log::channel('daily')->log($ok ? 'info' : 'error', 'Public health check', $result);
            $this->line(json_encode($result));
            $results[] = $result;
            if (!$ok) { $failed++; $agent->incident('public-health', 'A public page failed its availability check.', $result); }
            else $agent->resolve('public-health', $path);
        }

        \Illuminate\Support\Facades\Cache::put('operations:public-health', ['checked_at'=>gmdate('c'), 'failures'=>$failed, 'pages'=>$results], now()->addDays(2));
        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
