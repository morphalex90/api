<?php

declare(strict_types=1);

namespace App\Services\Tools;

use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * Runs every SEO check on a page once and returns the results as plain data
 * (never HTML: the front-end renders and escapes it). Results are stored with
 * the scan, so viewing a scan never contacts the scanned site again.
 */
final class ScanRunner
{
    /** Limits outgoing requests made while checking og:image / twitter:image. */
    public const MAX_IMAGE_CHECKS = 5;

    /** Longest list stored per check; the count still reports the real total. */
    public const MAX_ITEMS = 2000;

    /** Longest robots.txt / sitemap.xml content stored, in bytes. */
    public const MAX_FILE_BYTES = 500_000;

    public function __construct(private readonly PageFetcher $fetcher) {}

    /**
     * @param  array{0: string, 1: string}|null  $basicAuth  used for these requests only, never stored
     * @param  key-of<PageFetcher::USER_AGENTS>  $userAgent
     * @return array<string, mixed>|null null when the page is not reachable
     */
    public function run(string $url, ?array $basicAuth = null, string $userAgent = 'default'): ?array
    {
        $response = $this->fetcher->get($url, $basicAuth, $userAgent);

        if ($response === null || $response['status'] !== 200) {
            return null;
        }

        $pageUrl = $response['url'];
        $baseUrl = $this->baseUrl($pageUrl);

        $dom = new DOMDocument;
        @$dom->loadHTML(mb_encode_numericentity($response['body'], [0x80, 0x10FFFF, 0, ~0], 'UTF-8'), LIBXML_NONET);

        return [
            'links' => $this->listResult($this->links($dom, $pageUrl)),
            'images' => $this->listResult($this->images($dom, $pageUrl)),
            'headings' => $this->listResult($this->headings($dom)),
            'meta' => $this->listResult($this->meta($dom, $pageUrl)),
            'robots' => $this->robots($baseUrl, $basicAuth, $userAgent),
            'sitemap' => $this->sitemap($baseUrl, $basicAuth, $userAgent),
            'others' => $this->listResult($this->others($dom, $pageUrl)),
            'structured_data' => $this->listResult($this->structuredData($dom)),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array{count: int, response: list<array<string, mixed>>}
     */
    private function listResult(array $items): array
    {
        return ['count' => count($items), 'response' => array_slice($items, 0, self::MAX_ITEMS)];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function links(DOMDocument $dom, string $pageUrl): array
    {
        $output = [];

        foreach ($dom->getElementsByTagName('a') as $link) {
            $titleAttribute = $link->getAttribute('title');
            $text = mb_trim($link->textContent);
            $image = '';

            if ($text === '') {
                $img = $link->getElementsByTagName('img')->item(0);
                if ($img !== null) {
                    $image = PageFetcher::absoluteUrl($pageUrl, $img->getAttribute('src'));
                }
            }

            $output[] = [
                'title' => $titleAttribute === '' ? 'Missing title tag' : '',
                'title_attribute' => $titleAttribute,
                'href' => PageFetcher::absoluteUrl($pageUrl, $link->getAttribute('href')),
                'internal_text' => $text,
                'image' => $image,
                'target' => $link->getAttribute('target'),
                'rel' => $link->getAttribute('rel'),
                'class' => $link->getAttribute('class'),
                'id' => $link->getAttribute('id'),
            ];
        }

        return $output;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function images(DOMDocument $dom, string $pageUrl): array
    {
        $output = [];

        foreach ($dom->getElementsByTagName('img') as $img) {
            $output[] = [
                'error_title' => $img->getAttribute('alt') === '' ? 'Missing alt tag' : '',
                'image' => PageFetcher::absoluteUrl($pageUrl, $img->getAttribute('src')),
                'data_src' => $img->getAttribute('data-src'),
                'alt' => $img->getAttribute('alt'),
                'title' => $img->getAttribute('title'),
                'height' => $img->getAttribute('height'),
                'width' => $img->getAttribute('width'),
                'class' => $img->getAttribute('class'),
                'id' => $img->getAttribute('id'),
            ];
        }

        return $output;
    }

    /**
     * Headings in document order, not grouped by level, so the outline reads top to bottom.
     *
     * @return list<array<string, mixed>>
     */
    private function headings(DOMDocument $dom): array
    {
        $output = [];

        foreach ((new DOMXPath($dom))->query('//h1|//h2|//h3|//h4|//h5|//h6') ?: [] as $heading) {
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

        return $output;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function meta(DOMDocument $dom, string $pageUrl): array
    {
        $output = [];
        $imageChecks = 0;
        $baseUrl = $this->baseUrl($pageUrl);

        foreach ($dom->getElementsByTagName('meta') as $meta) {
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
                $color = $content === $pageUrl || $content === $baseUrl . '/' ? 'green' : 'red';
            } elseif (($label === 'og:image' || $label === 'twitter:image') && $imageChecks < self::MAX_IMAGE_CHECKS) {
                $imageChecks++;
                $color = $this->fetcher->isImage(PageFetcher::absoluteUrl($pageUrl, $content)) ? 'green' : 'red';
            }

            $output[] = [
                'type' => $type,
                'label' => $label,
                'content' => $content,
                'color' => $color,
            ];
        }

        return $output;
    }

    /**
     * @param  array{0: string, 1: string}|null  $basicAuth
     * @param  key-of<PageFetcher::USER_AGENTS>  $userAgent
     * @return array{found: bool, status: int|null, content: string, truncated: bool}
     */
    private function robots(string $baseUrl, ?array $basicAuth, string $userAgent): array
    {
        $response = $this->fetcher->get($baseUrl . '/robots.txt', $basicAuth, $userAgent);
        $found = $response !== null && $response['status'] === 200;
        $content = $found ? $response['body'] : '';

        return [
            'found' => $found,
            'status' => $response['status'] ?? null,
            'content' => mb_strcut($content, 0, self::MAX_FILE_BYTES, 'UTF-8'),
            'truncated' => mb_strlen($content, '8bit') > self::MAX_FILE_BYTES,
        ];
    }

    /**
     * @param  array{0: string, 1: string}|null  $basicAuth
     * @param  key-of<PageFetcher::USER_AGENTS>  $userAgent
     * @return array{found: bool, status: int|null, valid: bool, content: string, truncated: bool}
     */
    private function sitemap(string $baseUrl, ?array $basicAuth, string $userAgent): array
    {
        $response = $this->fetcher->get($baseUrl . '/sitemap.xml', $basicAuth, $userAgent);

        if ($response === null || $response['status'] !== 200) {
            return ['found' => false, 'status' => $response['status'] ?? null, 'valid' => false, 'content' => '', 'truncated' => false];
        }

        // libxml does not load external entities by default (no XXE); never pass LIBXML_NOENT here.
        $document = new DOMDocument;
        $document->preserveWhiteSpace = false;
        $document->formatOutput = true;
        $parsed = @$document->loadXML($response['body'], LIBXML_NONET);
        $formatted = $parsed === true ? $document->saveXML() : false;
        $content = $formatted !== false ? $formatted : $response['body'];

        return [
            'found' => true,
            'status' => $response['status'],
            'valid' => $formatted !== false,
            'content' => mb_strcut($content, 0, self::MAX_FILE_BYTES, 'UTF-8'),
            'truncated' => mb_strlen($content, '8bit') > self::MAX_FILE_BYTES,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function others(DOMDocument $dom, string $pageUrl): array
    {
        $output = [];

        foreach ($dom->getElementsByTagName('link') as $link) {
            $rel = mb_strtolower($link->getAttribute('rel'));

            if ($rel === 'canonical') {
                $canonical = PageFetcher::absoluteUrl($pageUrl, $link->getAttribute('href'));

                $output[] = [
                    'type' => 'Canonical',
                    'value' => $canonical,
                    'color' => $canonical === $pageUrl || $canonical === $pageUrl . '/' ? 'green' : 'red',
                ];
            }

            if ($rel === 'alternate' && $link->getAttribute('hreflang') !== '') {
                $output[] = [
                    'type' => 'Hreflang (' . $link->getAttribute('hreflang') . ')',
                    'value' => PageFetcher::absoluteUrl($pageUrl, $link->getAttribute('href')),
                    'color' => '',
                ];
            }
        }

        return $output;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function structuredData(DOMDocument $dom): array
    {
        $output = [];

        // JSON-LD: <script type="application/ld+json">
        foreach ($dom->getElementsByTagName('script') as $script) {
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
        $xpath = new DOMXPath($dom);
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

        return $output;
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

    private function baseUrl(string $url): string
    {
        $parts = parse_url($url);
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';

        return ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . $port;
    }
}
