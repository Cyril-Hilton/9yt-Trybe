<?php

namespace Tests\Feature;

use App\Services\SEO\SearchConsoleClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

final class SearchConsoleMonitorTest extends TestCase
{
    private string $credentialFile;

    protected function setUp(): void
    {
        parent::setUp();
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        openssl_pkey_export($key, $private);
        $this->credentialFile = tempnam(sys_get_temp_dir(), 'trybe-gsc-');
        file_put_contents($this->credentialFile, json_encode([
            'type' => 'service_account', 'client_email' => 'readonly@test-project.iam.gserviceaccount.com',
            'private_key_id' => 'test-only', 'private_key' => $private,
            'token_uri' => 'https://oauth2.googleapis.com/token',
        ], JSON_THROW_ON_ERROR));
        chmod($this->credentialFile, 0600);
        config([
            'search_console.enabled' => true,
            'search_console.property' => 'sc-domain:9yttrybe.com',
            'search_console.service_account_file' => $this->credentialFile,
            'search_console.sample_paths' => ['/', '/events'],
        ]);
        Cache::forget('seo:gsc:last-audit');
    }

    protected function tearDown(): void
    {
        @unlink($this->credentialFile);
        parent::tearDown();
    }

    public function test_read_only_run_reports_dated_google_data_and_url_samples(): void
    {
        Http::preventStrayRequests();
        Http::fake(function ($request) {
            $url = $request->url();
            if ($url === 'https://oauth2.googleapis.com/token') return Http::response(['access_token' => 'test-token', 'expires_in' => 3600]);
            if (str_contains($url, '/searchAnalytics/query')) {
                if (isset($request['dimensions'])) return Http::response(['rows' => [
                    ['keys' => [now('America/Los_Angeles')->subDays(4)->toDateString()], 'clicks' => 2, 'impressions' => 30],
                    ['keys' => [now('America/Los_Angeles')->subDays(3)->toDateString()], 'clicks' => 3, 'impressions' => 40],
                ]]);
                return Http::response(['rows' => [['clicks' => 1, 'impressions' => 12]]]);
            }
            if (str_contains($url, '/sitemaps')) return Http::response(['sitemap' => [[
                'path' => 'https://9yttrybe.com/sitemap.xml', 'errors' => 0, 'warnings' => 0,
                'isPending' => false, 'lastDownloaded' => now()->toIso8601String(),
            ]]]);
            if (str_contains($url, 'urlInspection/index:inspect')) return Http::response(['inspectionResult' => [
                'indexStatusResult' => ['verdict' => 'PASS', 'coverageState' => 'Submitted and indexed'],
            ]]);
            if (str_contains($url, '/sites/')) return Http::response(['siteUrl' => 'sc-domain:9yttrybe.com', 'permissionLevel' => 'siteRestrictedUser']);
            return Http::response([], 404);
        });

        $this->artisan('seo:check-google')->assertSuccessful();
        $report = Cache::get('seo:gsc:last-audit');
        $this->assertSame('healthy', $report['status']);
        $this->assertSame(5, $report['web_clicks']);
        $this->assertSame(70, $report['web_impressions']);
        $this->assertSame(1, $report['branded_clicks']);
        $this->assertSame('reported queries containing 9yttrybe; other spellings and anonymized queries are excluded',
            $report['branded_query_scope']);
        $this->assertSame('PASS', $report['inspected_urls']['/']['verdict']);
        $this->assertCount(2, $report['inspected_urls']);
        $this->assertStringNotContainsString('test-token', json_encode($report));
        $this->assertStringNotContainsString($this->credentialFile, json_encode($report));
        Http::assertSentCount(7);
        Http::assertSent(function ($request) {
            if ($request->url() !== 'https://oauth2.googleapis.com/token'
                || $request['grant_type'] !== 'urn:ietf:params:oauth:grant-type:jwt-bearer') return false;
            $parts = explode('.', (string) $request['assertion']);
            if (count($parts) !== 3) return false;
            $claim = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
            return ($claim['scope'] ?? null) === 'https://www.googleapis.com/auth/webmasters.readonly';
        });
        Http::assertSent(fn ($request) => str_contains($request->url(), '/searchAnalytics/query')
            && $request->hasHeader('Authorization', 'Bearer test-token'));
    }

    public function test_external_url_is_rejected_before_any_api_request(): void
    {
        Http::preventStrayRequests();
        $this->expectException(RuntimeException::class);
        app(SearchConsoleClient::class)->inspect('https://example.com/private');
    }

    public function test_successful_empty_google_window_reports_zero_rather_than_missing_data(): void
    {
        Http::preventStrayRequests();
        Http::fake(function ($request) {
            $url = $request->url();
            if ($url === 'https://oauth2.googleapis.com/token') {
                return Http::response(['access_token' => 'test-token', 'expires_in' => 3600]);
            }
            if (str_contains($url, '/searchAnalytics/query')) {
                return Http::response([]);
            }
            if (str_contains($url, '/sitemaps')) {
                return Http::response(['sitemap' => [[
                    'path' => 'https://9yttrybe.com/sitemap.xml', 'errors' => 0,
                    'warnings' => 0, 'isPending' => false,
                ]]]);
            }
            if (str_contains($url, 'urlInspection/index:inspect')) {
                return Http::response(['inspectionResult' => [
                    'indexStatusResult' => ['verdict' => 'PASS'],
                ]]);
            }
            if (str_contains($url, '/sites/')) {
                return Http::response(['siteUrl' => 'sc-domain:9yttrybe.com',
                    'permissionLevel' => 'siteRestrictedUser']);
            }

            return Http::response([], 404);
        });

        $this->artisan('seo:check-google')->assertSuccessful();
        $report = Cache::get('seo:gsc:last-audit');
        $this->assertSame('healthy', $report['status']);
        $this->assertSame(0, $report['web_clicks']);
        $this->assertSame(0, $report['web_impressions']);
        $this->assertSame(0, $report['branded_clicks']);
        $this->assertSame(0, $report['branded_impressions']);
        $this->assertNull($report['latest_returned_date']);
    }

    public function test_disabled_connection_makes_no_api_requests(): void
    {
        config(['search_console.enabled' => false]);
        Http::preventStrayRequests();
        $this->artisan('seo:check-google')->assertSuccessful();
        $this->assertNull(Cache::get('seo:gsc:last-audit'));
        Http::assertNothingSent();
    }

    public function test_missing_credentials_cannot_be_reported_as_google_traffic(): void
    {
        config(['search_console.service_account_file' => '/nonexistent/private/search-console.json']);
        Http::preventStrayRequests();
        $this->artisan('seo:check-google')->assertFailed();
        $report = Cache::get('seo:gsc:last-audit');
        $this->assertSame('unavailable', $report['status']);
        $this->assertArrayNotHasKey('web_clicks', $report);
        Http::assertNothingSent();
    }
}
