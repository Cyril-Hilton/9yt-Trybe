<?php

namespace App\Services\EventSources;

use DOMDocument;
use DOMXPath;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class SocialFlyerPage
{
    public function __construct(private SourceUrlPolicy $urls, private PublicHostResolver $resolver) {}

    public function read(string $url, array $hosts, array $imageHosts, int $timeout): array
    {
        $this->urls->validate($url, $hosts);
        $host = parse_url($url, PHP_URL_HOST);
        $address = $this->resolver->resolve($host)[0];
        $address = str_contains($address, ':') ? '['.$address.']' : $address;
        $response = Http::connectTimeout(min(3, $timeout))->timeout(max(1, $timeout))
            ->withHeaders(['Accept' => 'text/html', 'Accept-Encoding' => 'identity', 'User-Agent' => '9ytTrybe-OfficialFlyer/1.0'])
            ->withOptions(['allow_redirects' => false, 'proxy' => '', 'verify' => true, 'decode_content' => false,
                'curl' => [CURLOPT_RESOLVE => ["{$host}:443:{$address}"]],
                'on_headers' => function ($r) { if ((int) $r->getHeaderLine('Content-Length') > 2000000) throw new RuntimeException('Post too large.'); },
                'progress' => function ($size, $bytes) { if ($size > 2000000 || $bytes > 2000000) throw new RuntimeException('Post too large.'); },
            ])->get($url);
        if (! $response->successful() || strlen($response->body()) > 2000000
            || ! str_contains(strtolower($response->header('Content-Type') ?? ''), 'text/html')) {
            throw new RuntimeException('Public post unavailable; no authentication bypass attempted.');
        }
        $doc = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try { $doc->loadHTML($response->body(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING); }
        finally { libxml_clear_errors(); libxml_use_internal_errors($previous); }
        $xpath = new DOMXPath($doc);
        $images = $xpath->query('//meta[@property="og:image"]/@content');
        $image = $images->length === 1 ? trim($images->item(0)->nodeValue) : null;
        if ($image !== null) $this->urls->validate($image, $imageHosts);
        $times = $xpath->query('//meta[@property="article:published_time"]/@content');
        $published = $times->length === 1 ? trim($times->item(0)->nodeValue) : null;

        return ['image_url' => $image, 'published_at' => $published];
    }
}
