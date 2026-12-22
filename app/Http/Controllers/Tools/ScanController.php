<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tools;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tools\StoreScanRequest;
use App\Models\Tools\Scan;
use App\Services\Tools\PageFetcher;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * SEO scanner. Every step endpoint returns plain data only (never HTML):
 * the front-end is responsible for rendering and escaping.
 */
final class ScanController extends Controller
{
    private const CACHE_MINUTES = 10;

    /** Limits outgoing requests made while checking og:image / twitter:image. */
    private const MAX_IMAGE_CHECKS = 5;

    public function __construct(private readonly PageFetcher $fetcher) {}

    /**
     * Fetch the page once and create the scan.
     */
    public function store(StoreScanRequest $request): JsonResponse
    {
        $url = $request->string('url')->toString();
        $basicAuth = $request->basicAuth();
        $userAgent = $request->userAgent();
        $response = $this->fetcher->get($url, $basicAuth, $userAgent);

        if ($response === null || $response['status'] !== 200) {
            return response()->json(['message' => 'Page is not reachable'], 404);
        }

        $uuid = (string) Str::uuid();

        Scan::create([
            'url' => $url,
            'uuid' => $uuid,
            'ip_address' => $request->ip(),
            'user_agent' => $userAgent,
        ]);

        // Prime the cache so the step endpoints do not refetch the page.
        // Credentials are only kept encrypted, and only as long as the cached page.
        Cache::put($this->cacheKey($uuid), [
            'html' => $response['body'],
            'url' => $response['url'],
            'user_agent' => $userAgent,
            'auth' => $basicAuth === null ? null : Crypt::encrypt($basicAuth),
        ], now()->addMinutes(self::CACHE_MINUTES));

        return response()->json(['uuid' => $uuid]);
    }

    public function show(string $scan_uuid): JsonResponse
    {
        $scan = Scan::where('uuid', $scan_uuid)->select('url', 'user_agent', 'created_at')->first();

        if ($scan === null) {
            return response()->json(['message' => 'Scan not found'], 404);
        }

        return response()->json(['scan' => $scan]);
    }

    public function stepLinks(string $scan_uuid): JsonResponse
    {
        $page = $this->getPage($scan_uuid);
        $output = [];

        if ($page !== null) {
            foreach ($page['dom']->getElementsByTagName('a') as $link) {
                $titleAttribute = $link->getAttribute('title');
                $text = mb_trim($link->textContent);
                $image = '';

                if ($text === '') {
                    $img = $link->getElementsByTagName('img')->item(0);
                    if ($img !== null) {
                        $image = PageFetcher::absoluteUrl($page['url'], $img->getAttribute('src'));
                    }
                }

                $output[] = [
                    'error_class' => $titleAttribute === '' ? 'notitle' : '',
                    'title' => $titleAttribute === '' ? 'Missing title tag' : '',
                    'title_attribute' => $titleAttribute,
                    'href' => PageFetcher::absoluteUrl($page['url'], $link->getAttribute('href')),
                    'internal_text' => $text,
                    'image' => $image,
                    'target' => $link->getAttribute('target'),
                    'rel' => $link->getAttribute('rel'),
                    'class' => $link->getAttribute('class'),
                    'id' => $link->getAttribute('id'),
                ];
            }
        }

        return response()->json(['count' => count($output), 'response' => $output]);
    }

    public function stepImages(string $scan_uuid): JsonResponse
    {
        $page = $this->getPage($scan_uuid);
        $output = [];

        if ($page !== null) {
            foreach ($page['dom']->getElementsByTagName('img') as $img) {
                $missingAlt = $img->getAttribute('alt') === '';

                $output[] = [
                    'error_class' => $missingAlt ? 'noalt' : '',
                    'error_title' => $missingAlt ? 'Missing alt tag' : '',
                    'image' => PageFetcher::absoluteUrl($page['url'], $img->getAttribute('src')),
                    'data_src' => $img->getAttribute('data-src'),
                    'alt' => $img->getAttribute('alt'),
                    'title' => $img->getAttribute('title'),
                    'height' => $img->getAttribute('height'),
                    'width' => $img->getAttribute('width'),
                    'class' => $img->getAttribute('class'),
                    'id' => $img->getAttribute('id'),
                ];
            }
        }

        return response()->json(['count' => count($output), 'response' => $output]);
    }

    public function stepHeadings(string $scan_uuid): JsonResponse
    {
        $page = $this->getPage($scan_uuid);
        $output = [];

        if ($page !== null) {
            $xpath = new DOMXPath($page['dom']);

            // Document order, not grouped by level, so the outline reads top to bottom.
            foreach ($xpath->query('//h1|//h2|//h3|//h4|//h5|//h6') ?: [] as $heading) {
                if (! $heading instanceof DOMElement) {
                    continue;
                }

                $output[] = [
                    'type' => mb_strtoupper($heading->nodeName),
                    'text' => mb_trim($heading->textContent),
                    'class' => $heading->getAttribute('class'),
                    'id' => $heading->getAttribute('id'),
                ];
            }
        }

        return response()->json(['count' => count($output), 'response' => $output]);
    }

    public function stepMeta(string $scan_uuid): JsonResponse
    {
        $page = $this->getPage($scan_uuid);
        $output = [];

        if ($page !== null) {
            $imageChecks = 0;
            $baseUrl = $this->baseUrl($page['url']);

            foreach ($page['dom']->getElementsByTagName('meta') as $meta) {
                $type = $this->metaType($meta);

                if ($type === null) {
                    continue;
                }

                $label = $type === 'charset' ? '' : $meta->getAttribute($type);
                $content = $type === 'charset' ? $meta->getAttribute('charset') : $meta->getAttribute('content');
                $color = '';

                if ($label === 'theme-color') {
                    $color = $content;
                } elseif ($label === 'og:url' || $label === 'twitter:url') {
                    $color = $content === $page['url'] || $content === $baseUrl . '/' ? 'green' : 'red';
                } elseif (($label === 'og:image' || $label === 'twitter:image') && $imageChecks < self::MAX_IMAGE_CHECKS) {
                    $imageChecks++;
                    $color = $this->fetcher->isImage(PageFetcher::absoluteUrl($page['url'], $content)) ? 'green' : 'red';
                }

                $output[] = [
                    'type' => $type,
                    'label' => $label,
                    'content' => $content,
                    'color' => $color,
                ];
            }
        }

        return response()->json(['count' => count($output), 'response' => $output]);
    }

    public function stepRobots(string $scan_uuid): JsonResponse
    {
        $page = $this->getPage($scan_uuid);

        if ($page === null) {
            return response()->json(['response' => ['found' => false, 'status' => null, 'content' => '']]);
        }

        $response = $this->fetcher->get($this->baseUrl($page['url']) . '/robots.txt', $page['auth'], $page['user_agent']);
        $found = $response !== null && $response['status'] === 200;

        return response()->json(['response' => [
            'found' => $found,
            'status' => $response['status'] ?? null,
            'content' => $found ? $response['body'] : '',
        ]]);
    }

    public function stepSitemap(string $scan_uuid): JsonResponse
    {
        $page = $this->getPage($scan_uuid);

        if ($page === null) {
            return response()->json(['response' => ['found' => false, 'status' => null, 'valid' => false, 'content' => '']]);
        }

        $response = $this->fetcher->get($this->baseUrl($page['url']) . '/sitemap.xml', $page['auth'], $page['user_agent']);

        if ($response === null || $response['status'] !== 200) {
            return response()->json(['response' => [
                'found' => false,
                'status' => $response['status'] ?? null,
                'valid' => false,
                'content' => '',
            ]]);
        }

        // libxml does not load external entities by default (no XXE); never pass LIBXML_NOENT here.
        $document = new DOMDocument;
        $document->preserveWhiteSpace = false;
        $document->formatOutput = true;
        $parsed = @$document->loadXML($response['body'], LIBXML_NONET);
        $content = $parsed === true ? $document->saveXML() : false;

        return response()->json(['response' => [
            'found' => true,
            'status' => $response['status'],
            'valid' => $content !== false,
            'content' => $content !== false ? $content : $response['body'],
        ]]);
    }

    public function stepOthers(string $scan_uuid): JsonResponse
    {
        $page = $this->getPage($scan_uuid);
        $output = [];

        if ($page !== null) {
            foreach ($page['dom']->getElementsByTagName('link') as $link) {
                $rel = mb_strtolower($link->getAttribute('rel'));

                if ($rel === 'canonical') {
                    $canonical = PageFetcher::absoluteUrl($page['url'], $link->getAttribute('href'));

                    $output[] = [
                        'type' => 'Canonical',
                        'value' => $canonical,
                        'color' => $canonical === $page['url'] || $canonical === $page['url'] . '/' ? 'green' : 'red',
                    ];
                }

                if ($rel === 'alternate' && $link->getAttribute('hreflang') !== '') {
                    $output[] = [
                        'type' => 'Hreflang (' . $link->getAttribute('hreflang') . ')',
                        'value' => PageFetcher::absoluteUrl($page['url'], $link->getAttribute('href')),
                        'color' => '',
                    ];
                }
            }
        }

        return response()->json(['count' => count($output), 'response' => $output]);
    }

    public function stepStructuredData(string $scan_uuid): JsonResponse
    {
        $page = $this->getPage($scan_uuid);
        $output = [];

        if ($page !== null) {
            // JSON-LD: <script type="application/ld+json">
            foreach ($page['dom']->getElementsByTagName('script') as $script) {
                if (mb_strtolower($script->getAttribute('type')) !== 'application/ld+json') {
                    continue;
                }

                $raw = mb_trim($script->textContent);
                if ($raw === '') {
                    continue;
                }

                $decoded = json_decode($raw, true);
                $valid = json_last_error() === JSON_ERROR_NONE;

                $output[] = [
                    'type' => 'JSON-LD',
                    'schema' => $valid ? $this->extractSchemaTypes($decoded) : [],
                    'valid' => $valid,
                    'value' => $valid ? $decoded : $raw,
                ];
            }

            // Microdata: elements declaring an itemscope with an itemtype
            $xpath = new DOMXPath($page['dom']);
            foreach ($xpath->query('//*[@itemscope][@itemtype]') ?: [] as $node) {
                if (! $node instanceof DOMElement) {
                    continue;
                }

                $properties = [];
                foreach ($xpath->query('.//*[@itemprop]', $node) ?: [] as $prop) {
                    if ($prop instanceof DOMElement) {
                        $properties[$prop->getAttribute('itemprop')] = $this->microdataValue($prop);
                    }
                }

                $output[] = [
                    'type' => 'Microdata',
                    'schema' => $node->getAttribute('itemtype') !== '' ? [$node->getAttribute('itemtype')] : [],
                    'valid' => true,
                    'value' => $properties,
                ];
            }
        }

        return response()->json(['count' => count($output), 'response' => $output]);
    }

    /**
     * Which attribute identifies a meta tag, or null for tags with none of them.
     */
    private function metaType(DOMElement $meta): ?string
    {
        foreach (['property', 'name', 'itemprop', 'http-equiv', 'charset'] as $attribute) {
            if ($meta->getAttribute($attribute) !== '') {
                return $attribute;
            }
        }

        return null;
    }

    /**
     * Pull the schema.org `@type`(s) out of a decoded JSON-LD payload,
     * accounting for `@graph` wrappers and lists of items.
     *
     * @return list<string>
     */
    private function extractSchemaTypes(mixed $decoded): array
    {
        if (! is_array($decoded)) {
            return [];
        }

        $items = $decoded['@graph'] ?? $decoded;

        if (! is_array($items)) {
            return [];
        }

        if (! array_is_list($items)) {
            $items = [$items];
        }

        $types = [];
        foreach ($items as $item) {
            if (is_array($item) && isset($item['@type'])) {
                $types = array_merge($types, array_filter((array) $item['@type'], is_string(...)));
            }
        }

        return array_values(array_unique($types));
    }

    /**
     * Resolve the value of a microdata `itemprop` element, following the
     * HTML microdata rules for where the value lives per tag.
     */
    private function microdataValue(DOMElement $node): string
    {
        return match (mb_strtolower($node->nodeName)) {
            'meta' => $node->getAttribute('content'),
            'img', 'audio', 'video', 'embed', 'iframe', 'source', 'track' => $node->getAttribute('src'),
            'a', 'area', 'link' => $node->getAttribute('href'),
            'object' => $node->getAttribute('data'),
            'data', 'meter' => $node->getAttribute('value'),
            'time' => $node->getAttribute('datetime') !== '' ? $node->getAttribute('datetime') : mb_trim($node->textContent),
            default => mb_trim($node->textContent),
        };
    }

    /**
     * Load the scan's page (from cache, or fetched again once it expired) and parse it.
     *
     * @return array{dom: DOMDocument, url: string, user_agent: key-of<PageFetcher::USER_AGENTS>, auth: array{0: string, 1: string}|null}|null
     */
    private function getPage(string $scan_uuid): ?array
    {
        $cacheKey = $this->cacheKey($scan_uuid);

        /** @var array{html: string, url: string, user_agent: key-of<PageFetcher::USER_AGENTS>, auth: string|null}|null $cached */
        $cached = Cache::get($cacheKey);

        if ($cached === null) {
            $scan = Scan::where('uuid', $scan_uuid)->select('url', 'user_agent')->first();

            if ($scan === null) {
                return null;
            }

            $userAgent = array_key_exists((string) $scan->user_agent, PageFetcher::USER_AGENTS) ? (string) $scan->user_agent : 'default';
            $response = $this->fetcher->get($scan->url, null, $userAgent);

            if ($response === null || $response['status'] !== 200) {
                return null;
            }

            $cached = ['html' => $response['body'], 'url' => $response['url'], 'user_agent' => $userAgent, 'auth' => null];
            Cache::put($cacheKey, $cached, now()->addMinutes(self::CACHE_MINUTES));
        }

        $dom = new DOMDocument;
        @$dom->loadHTML(mb_encode_numericentity($cached['html'], [0x80, 0x10FFFF, 0, ~0], 'UTF-8'), LIBXML_NONET);

        /** @var array{0: string, 1: string}|null $auth */
        $auth = $cached['auth'] === null ? null : Crypt::decrypt($cached['auth']);

        return ['dom' => $dom, 'url' => $cached['url'], 'user_agent' => $cached['user_agent'], 'auth' => $auth];
    }

    private function baseUrl(string $url): string
    {
        $parts = parse_url($url);
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';

        return ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . $port;
    }

    /**
     * Versioned: bump whenever the cached payload shape changes.
     */
    private function cacheKey(string $scan_uuid): string
    {
        return 'tools:scan:' . $scan_uuid . ':page:v3';
    }
}
