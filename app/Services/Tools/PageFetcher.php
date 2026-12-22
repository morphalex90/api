<?php

declare(strict_types=1);

namespace App\Services\Tools;

use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use League\Uri\BaseUri;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Symfony\Component\HttpFoundation\IpUtils;
use Throwable;

/**
 * Fetches third-party URLs for the SEO scanner without letting callers reach internal
 * hosts (SSRF): only https, only public IP addresses, DNS pinned to the checked
 * address, every redirect hop re-checked, bounded time and response size.
 */
final class PageFetcher
{
    public const MAX_REDIRECTS = 3;

    public const MAX_BYTES = 2_000_000;

    public const TIMEOUT_SECONDS = 10;

    public const CONNECT_TIMEOUT_SECONDS = 5;

    /** Per request when checking many links/images at once. */
    public const POOL_TIMEOUT_SECONDS = 5;

    public const POOL_CONCURRENCY = 10;

    public const USER_AGENT = 'ToolsSeoScanner/1.0 (+https://tools.morpheus90.com)';

    /**
     * Identities the scanner can visit a page as. Sites may serve crawlers or mobile
     * devices different content, which is worth comparing for SEO.
     */
    public const USER_AGENTS = [
        'default' => self::USER_AGENT,
        'googlebot_smartphone' => 'Mozilla/5.0 (Linux; Android 6.0.1; Nexus 5X Build/MMB29P) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)',
        'googlebot_desktop' => 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; Googlebot/2.1; +http://www.google.com/bot.html) Chrome/131.0.0.0 Safari/537.36',
        'mobile' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1',
        'desktop' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
    ];

    /** Ranges not covered by IpUtils::PRIVATE_SUBNETS that must never be reached. */
    private const BLOCKED_SUBNETS = [
        '100.64.0.0/10',  // carrier-grade NAT
        '192.0.0.0/24',   // IETF protocol assignments
        '198.18.0.0/15',  // benchmarking
        '224.0.0.0/4',    // multicast
        '64:ff9b::/96',   // NAT64
        '2002::/16',      // 6to4 (can embed private IPv4)
        'ff00::/8',       // IPv6 multicast
    ];

    /**
     * Resolve a possibly relative reference against a base URL. Returns the reference
     * unchanged when it cannot be resolved.
     */
    public static function absoluteUrl(string $baseUrl, string $reference): string
    {
        if (mb_trim($reference) === '') {
            return '';
        }

        try {
            return BaseUri::from($baseUrl)->resolve(mb_trim($reference))->getUriString();
        } catch (Throwable) {
            return $reference;
        }
    }

    /**
     * GET a URL, following (and re-checking) redirects. Basic auth credentials are only
     * sent to the original host, never to redirect targets.
     *
     * @param  array{0: string, 1: string}|null  $basicAuth
     * @param  key-of<self::USER_AGENTS>  $userAgent
     * @return array{status: int, content_type: string, body: string, url: string, headers: array<string, string>, redirects: list<array{url: string, status: int}>, time_ms: int}|null null when the URL is not allowed or not reachable
     */
    public function get(string $url, ?array $basicAuth = null, string $userAgent = 'default'): ?array
    {
        return $this->send('GET', $url, $basicAuth, $userAgent);
    }

    /**
     * Whether the URL answers 200 with an image content type.
     */
    public function isImage(string $url): bool
    {
        $response = $this->send('HEAD', $url);

        return $response !== null
            && $response['status'] === 200
            && str_starts_with(mb_strtolower($response['content_type']), 'image/');
    }

    /**
     * Request many URLs concurrently, without following redirects (a redirect is reported
     * as its 3xx status). URLs that are not allowed or not reachable map to null.
     * HEAD requests refused by the server (405/501) are retried with GET.
     *
     * @param  list<string>  $urls
     * @param  'HEAD'|'GET'  $method
     * @param  key-of<self::USER_AGENTS>  $userAgent
     * @return array<string, array{status: int, content_type: string, content_length: int|null, location: string, body: string}|null>
     */
    public function many(array $urls, string $method = 'HEAD', string $userAgent = 'default'): array
    {
        $results = [];
        $targets = [];

        foreach (array_unique($urls) as $url) {
            $target = $this->resolvePublicTarget($url);
            $results[$url] = null;

            if ($target !== null) {
                $targets[$url] = $target;
            }
        }

        $retryWithGet = [];

        foreach ($this->pool($targets, $method, $userAgent) as $url => $response) {
            $results[$url] = $response;

            if ($method === 'HEAD' && $response !== null && in_array($response['status'], [405, 501], true)) {
                $retryWithGet[$url] = $targets[$url];
            }
        }

        foreach ($this->pool($retryWithGet, 'GET', $userAgent) as $url => $response) {
            $results[$url] = $response;
        }

        return $results;
    }

    /**
     * @param  array<string, array{host: string, port: int, ip: string|null}>  $targets
     * @param  key-of<self::USER_AGENTS>  $userAgent
     * @return array<string, array{status: int, content_type: string, content_length: int|null, location: string, body: string}|null>
     */
    private function pool(array $targets, string $method, string $userAgent): array
    {
        if ($targets === []) {
            return [];
        }

        $responses = Http::pool(function (Pool $pool) use ($targets, $method, $userAgent): void {
            foreach ($targets as $url => $target) {
                $this->configure($pool->as($url), $target, $userAgent, self::POOL_TIMEOUT_SECONDS)->send($method, $url);
            }
        }, self::POOL_CONCURRENCY);

        $results = [];

        foreach ($targets as $url => $target) {
            $response = $responses[$url] ?? null;

            $results[$url] = $response instanceof Response ? [
                'status' => $response->status(),
                'content_type' => $response->header('Content-Type'),
                'content_length' => $response->header('Content-Length') !== '' ? (int) $response->header('Content-Length') : null,
                'location' => $response->header('Location'),
                'body' => $method === 'HEAD' ? '' : $response->body(),
            ] : null;
        }

        return $results;
    }

    /**
     * Shared request settings: pinned DNS, https only, no automatic redirects, size limit.
     *
     * @param  array{host: string, port: int, ip: string|null}  $target
     * @param  key-of<self::USER_AGENTS>  $userAgent
     */
    private function configure(PendingRequest $request, array $target, string $userAgent, int $timeout): PendingRequest
    {
        $curlOptions = [];

        // Pin the connection to the IP we just validated (prevents DNS rebinding).
        if ($target['ip'] !== null) {
            $curlOptions[CURLOPT_RESOLVE] = [$target['host'] . ':' . $target['port'] . ':' . $target['ip']];
        }

        return $request->withUserAgent(self::USER_AGENTS[$userAgent])
            ->timeout($timeout)
            ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
            ->withoutRedirecting()
            ->withOptions([
                'protocols' => ['https'],
                'curl' => $curlOptions,
                // Throwing aborts the transfer: refuse oversized bodies, announced or not.
                'on_headers' => function (ResponseInterface $response): void {
                    if ((int) $response->getHeaderLine('Content-Length') > self::MAX_BYTES) {
                        throw new RuntimeException('Response too large.');
                    }
                },
                'progress' => function (int $downloadTotal, int $downloaded): void {
                    if ($downloaded > self::MAX_BYTES) {
                        throw new RuntimeException('Response too large.');
                    }
                },
            ]);
    }

    /**
     * @param  array{0: string, 1: string}|null  $basicAuth
     * @param  key-of<self::USER_AGENTS>  $userAgent
     * @return array{status: int, content_type: string, body: string, url: string, headers: array<string, string>, redirects: list<array{url: string, status: int}>, time_ms: int}|null
     */
    private function send(string $method, string $url, ?array $basicAuth = null, string $userAgent = 'default'): ?array
    {
        $originalHost = mb_strtolower((string) parse_url($url, PHP_URL_HOST));
        $redirects = [];
        $startedAt = hrtime(true);

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $target = $this->resolvePublicTarget($url);

            if ($target === null) {
                return null;
            }

            $request = $this->configure(Http::createPendingRequest(), $target, $userAgent, self::TIMEOUT_SECONDS);

            if ($basicAuth !== null && $target['host'] === $originalHost) {
                $request = $request->withBasicAuth($basicAuth[0], $basicAuth[1]);
            }

            try {
                $response = $request->send($method, $url);
            } catch (HttpClientException|TransferException) {
                return null;
            }

            $location = $response->header('Location');

            if ($response->redirect() && $location !== '') {
                $redirects[] = ['url' => $url, 'status' => $response->status()];
                $url = self::absoluteUrl($url, $location);

                continue;
            }

            return [
                'status' => $response->status(),
                'content_type' => $response->header('Content-Type'),
                'body' => $method === 'HEAD' ? '' : $response->body(),
                'url' => $url,
                'headers' => [
                    'x-robots-tag' => implode(', ', $response->toPsrResponse()->getHeader('X-Robots-Tag')),
                    'strict-transport-security' => $response->header('Strict-Transport-Security'),
                ],
                'redirects' => $redirects,
                'time_ms' => intdiv(hrtime(true) - $startedAt, 1_000_000),
            ];
        }

        return null;
    }

    /**
     * Validate scheme and host, resolve DNS and make sure every address is public.
     *
     * @return array{host: string, port: int, ip: string|null}|null ip is null when the host is an IP literal
     */
    private function resolvePublicTarget(string $url): ?array
    {
        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $scheme = mb_strtolower($parts['scheme']);

        if ($scheme !== 'https') {
            return null;
        }

        $host = mb_strtolower($parts['host']);
        $port = $parts['port'] ?? 443;
        $literalIp = mb_trim($host, '[]');

        if (filter_var($literalIp, FILTER_VALIDATE_IP) !== false) {
            return $this->isPublicIp($literalIp) ? ['host' => $host, 'port' => $port, 'ip' => null] : null;
        }

        $ips = $this->resolveHost($host);

        if ($ips === [] || array_any($ips, fn (string $ip): bool => ! $this->isPublicIp($ip))) {
            return null;
        }

        $ip = $ips[0];

        return ['host' => $host, 'port' => $port, 'ip' => str_contains($ip, ':') ? '[' . $ip . ']' : $ip];
    }

    /**
     * @return list<string>
     */
    private function resolveHost(string $host): array
    {
        $ipv4 = gethostbynamel($host);
        $ips = $ipv4 === false ? [] : $ipv4;

        $ipv6Records = @dns_get_record($host, DNS_AAAA);

        if (is_array($ipv6Records)) {
            foreach ($ipv6Records as $record) {
                if (isset($record['ipv6']) && is_string($record['ipv6'])) {
                    $ips[] = $record['ipv6'];
                }
            }
        }

        return array_values(array_unique($ips));
    }

    private function isPublicIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        return ! IpUtils::isPrivateIp($ip) && ! IpUtils::checkIp($ip, self::BLOCKED_SUBNETS);
    }
}
