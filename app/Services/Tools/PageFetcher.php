<?php

declare(strict_types=1);

namespace App\Services\Tools;

use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\HttpClientException;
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
     * GET a URL. Basic auth credentials are only sent to the original host, never to redirect targets.
     *
     * @param  array{0: string, 1: string}|null  $basicAuth
     * @param  key-of<self::USER_AGENTS>  $userAgent
     * @return array{status: int, content_type: string, body: string, url: string}|null null when the URL is not allowed or not reachable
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
     * @param  array{0: string, 1: string}|null  $basicAuth
     * @param  key-of<self::USER_AGENTS>  $userAgent
     * @return array{status: int, content_type: string, body: string, url: string}|null
     */
    private function send(string $method, string $url, ?array $basicAuth = null, string $userAgent = 'default'): ?array
    {
        $originalHost = mb_strtolower((string) parse_url($url, PHP_URL_HOST));

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $target = $this->resolvePublicTarget($url);

            if ($target === null) {
                return null;
            }

            $curlOptions = [];

            // Pin the connection to the IP we just validated (prevents DNS rebinding).
            if ($target['ip'] !== null) {
                $curlOptions[CURLOPT_RESOLVE] = [$target['host'] . ':' . $target['port'] . ':' . $target['ip']];
            }

            $request = Http::withUserAgent(self::USER_AGENTS[$userAgent])
                ->timeout(self::TIMEOUT_SECONDS)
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
                $url = self::absoluteUrl($url, $location);

                continue;
            }

            return [
                'status' => $response->status(),
                'content_type' => $response->header('Content-Type'),
                'body' => $method === 'HEAD' ? '' : $response->body(),
                'url' => $url,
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
