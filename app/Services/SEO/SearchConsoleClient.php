<?php

namespace App\Services\SEO;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Read-only Search Console requests using a privately stored service account. */
final class SearchConsoleClient
{
    private const SCOPE = 'https://www.googleapis.com/auth/webmasters.readonly';
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    public function site(): array
    {
        return $this->get($this->baseUrl());
    }

    public function sitemaps(): array
    {
        return $this->get($this->baseUrl().'/sitemaps');
    }

    public function analytics(array $body): array
    {
        return $this->post($this->baseUrl().'/searchAnalytics/query', $body);
    }

    public function inspect(string $url): array
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https'
            || ! in_array(strtolower($parts['host'] ?? ''), ['9yttrybe.com', 'www.9yttrybe.com'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            throw new RuntimeException('Search Console URL inspection is limited to the owned site.');
        }

        return $this->post('https://searchconsole.googleapis.com/v1/urlInspection/index:inspect', [
            'inspectionUrl' => $url,
            'siteUrl' => $this->property(),
            'languageCode' => 'en-US',
        ]);
    }

    private function property(): string
    {
        $property = (string) config('search_console.property');
        if ($property !== 'sc-domain:9yttrybe.com') {
            throw new RuntimeException('Search Console property is not the expected domain.');
        }

        return $property;
    }

    private function baseUrl(): string
    {
        return 'https://www.googleapis.com/webmasters/v3/sites/'.rawurlencode($this->property());
    }

    private function get(string $url): array
    {
        return $this->response(Http::withToken($this->token())->acceptJson()
            ->connectTimeout(3)->timeout(8)->get($url));
    }

    private function post(string $url, array $body): array
    {
        return $this->response(Http::withToken($this->token())->acceptJson()
            ->connectTimeout(3)->timeout(8)->post($url, $body));
    }

    private function response(\Illuminate\Http\Client\Response $response): array
    {
        if (! $response->successful()) {
            throw new RuntimeException(match ($response->status()) {
                401, 403 => 'Search Console read access was denied.',
                429 => 'Search Console quota is temporarily exhausted.',
                default => 'Search Console request failed with HTTP '.$response->status().'.',
            });
        }
        $body = $response->json();
        if (! is_array($body)) {
            throw new RuntimeException('Search Console returned invalid JSON.');
        }

        return $body;
    }

    private function token(): string
    {
        $path = (string) config('search_console.service_account_file', '');
        $real = $path !== '' ? realpath($path) : false;
        $application = realpath(base_path());
        if ($real === false || ! is_file($real) || ! is_readable($real)
            || ($application !== false && str_starts_with($real, $application.DIRECTORY_SEPARATOR))
            || (fileperms($real) & 0077) !== 0) {
            throw new RuntimeException('Private Search Console access is not configured.');
        }
        $credentials = json_decode((string) file_get_contents($real), true);
        if (! is_array($credentials) || ($credentials['type'] ?? null) !== 'service_account'
            || ($credentials['token_uri'] ?? null) !== self::TOKEN_URL
            || ! preg_match('/^[^@\s]+@[^@\s]+\.gserviceaccount\.com$/D', (string) ($credentials['client_email'] ?? ''))
            || ! is_string($credentials['private_key'] ?? null)) {
            throw new RuntimeException('Private Search Console credentials are invalid.');
        }

        $cacheKey = 'seo:gsc:access-token:'.hash('sha256', $credentials['client_email'].'|'.($credentials['private_key_id'] ?? ''));
        $cached = Cache::get($cacheKey);
        if (is_string($cached) && $cached !== '') return $cached;

        $now = time();
        $header = $this->base64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
        $claim = $this->base64url(json_encode([
            'iss' => $credentials['client_email'], 'scope' => self::SCOPE,
            'aud' => self::TOKEN_URL, 'iat' => $now, 'exp' => $now + 3600,
        ], JSON_THROW_ON_ERROR));
        $unsigned = $header.'.'.$claim;
        if (! openssl_sign($unsigned, $signature, $credentials['private_key'], OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Search Console authentication could not be signed.');
        }
        $assertion = $unsigned.'.'.$this->base64url($signature);
        $response = Http::asForm()->acceptJson()->connectTimeout(3)->timeout(8)
            ->post(self::TOKEN_URL, ['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $assertion]);
        $token = $response->successful() ? $response->json('access_token') : null;
        $expires = $response->successful() ? (int) $response->json('expires_in', 0) : 0;
        if (! is_string($token) || $token === '' || $expires < 120) {
            throw new RuntimeException('Search Console read-only authentication failed.');
        }
        Cache::put($cacheKey, $token, min(3300, $expires - 90));

        return $token;
    }

    private function base64url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
