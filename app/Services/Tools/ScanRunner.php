<?php

declare(strict_types=1);

namespace App\Services\Tools;

use App\Services\Tools\Scan\RobotsTxt;
use App\Services\Tools\Scan\StructuredDataValidator;
use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * Runs every SEO check on a page once and returns the results as plain data
 * (never HTML: the front-end renders and escapes it). Results are stored with
 * the scan, so viewing a scan never contacts the scanned site again.
 *
 * Checks that need extra requests (links, image sizes, hreflang, child sitemaps,
 * user agent comparison) only run while the scan is within its time budget.
 */
final class ScanRunner
{
    /** Limits outgoing requests made while checking og:image / twitter:image. */
    public const MAX_IMAGE_CHECKS = 5;

    /** Longest list stored per check; the count still reports the real total. */
    public const MAX_ITEMS = 2000;

    /** Longest robots.txt / sitemap.xml content stored, in bytes. */
    public const MAX_FILE_BYTES = 500_000;

    public const MAX_LINK_CHECKS = 50;

    public const MAX_IMAGE_SIZE_CHECKS = 30;

    public const MAX_HREFLANG_CHECKS = 10;

    public const MAX_CHILD_SITEMAPS = 5;

    /** Optional checks are skipped once the scan has run this long. */
    public const OPTIONAL_CHECKS_BUDGET_SECONDS = 45;

    public const LARGE_IMAGE_BYTES = 300_000;

    public const SLOW_RESPONSE_MS = 2000;

    public const TITLE_LENGTH = [30, 60];

    public const DESCRIPTION_LENGTH = [70, 160];

    private const SOCIAL_TAGS = ['og:title', 'og:description', 'og:image', 'og:url', 'og:type', 'og:site_name', 'twitter:card', 'twitter:title', 'twitter:description', 'twitter:image'];

    private const REQUIRED_SOCIAL_TAGS = ['og:title', 'og:description', 'og:image', 'og:url', 'twitter:card'];

    private float $startedAt = 0.0;

    public function __construct(
        private readonly PageFetcher $fetcher,
        private readonly StructuredDataValidator $validator,
    ) {}

    /**
     * @param  array{0: string, 1: string}|null  $basicAuth  used for these requests only, never stored
     * @param  key-of<PageFetcher::USER_AGENTS>  $userAgent
     * @return array<string, mixed>|null null when the page is not reachable
     */
    public function run(string $url, ?array $basicAuth = null, string $userAgent = 'default'): ?array
    {
        $this->startedAt = microtime(true);

        $response = $this->fetcher->get($url, $basicAuth, $userAgent);

        if ($response === null || $response['status'] !== 200) {
            return null;
        }

        $pageUrl = $response['url'];
        $baseUrl = $this->baseUrl($pageUrl);
        $dom = $this->parseHtml($response['body']);

        [$robots, $robotsTxt] = $this->robots($baseUrl, $pageUrl, $basicAuth, $userAgent);
        $page = $this->page($dom, $response);
        $links = $this->links($dom, $pageUrl, $userAgent);
        $images = $this->images($dom, $pageUrl, $userAgent);
        $headings = $this->headings($dom);
        $meta = $this->meta($dom, $pageUrl);
        $others = $this->others($dom, $pageUrl, $userAgent);

        $results = [
            'page' => $page,
            'indexability' => $this->indexability($page, $robots, $pageUrl),
            'social' => $this->social($meta, $page, $pageUrl),
            'comparison' => $this->comparison($pageUrl, $basicAuth, $userAgent, $page, $headings, count($links)),
            'links' => $this->listResult($links),
            'images' => $this->listResult($images),
            'headings' => $this->listResult($headings),
            'meta' => $this->listResult($meta),
            'robots' => $robots,
            'sitemap' => $this->sitemap($baseUrl, $pageUrl, $robotsTxt, $basicAuth, $userAgent),
            'others' => $this->listResult($others),
            'structured_data' => $this->listResult($this->structuredData($dom)),
        ];

        $results['checks'] = $this->checks($results, $links, $images, $headings, $others);

        return $results;
    }

    /**
     * Whether optional checks that need extra requests may still run.
     */
    private function hasTime(): bool
    {
        return microtime(true) - $this->startedAt < self::OPTIONAL_CHECKS_BUDGET_SECONDS;
    }

    private function parseHtml(string $html): DOMDocument
    {
        $dom = new DOMDocument;
        @$dom->loadHTML(mb_encode_numericentity($html, [0x80, 0x10FFFF, 0, ~0], 'UTF-8'), LIBXML_NONET);

        return $dom;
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
     * General facts about the page: response, title, description and technical tags.
     *
     * @param  array{status: int, content_type: string, body: string, url: string, headers: array<string, string>, redirects: list<array{url: string, status: int}>, time_ms: int}  $response
     * @return array<string, mixed>
     */
    private function page(DOMDocument $dom, array $response): array
    {
        $xpath = new DOMXPath($dom);
        $title = mb_trim((string) $xpath->evaluate('string((//head/title | //title)[1])'));
        $description = $this->metaContent($dom, 'description');
        $charset = '';

        foreach ($dom->getElementsByTagName('meta') as $meta) {
            if ($meta->getAttribute('charset') !== '') {
                $charset = $meta->getAttribute('charset');
            } elseif (mb_strtolower($meta->getAttribute('http-equiv')) === 'content-type' && preg_match('/charset=([\w-]+)/i', $meta->getAttribute('content'), $match) === 1) {
                $charset = $match[1];
            }
        }

        if ($charset === '' && preg_match('/charset=([\w-]+)/i', $response['content_type'], $match) === 1) {
            $charset = $match[1];
        }

        $canonical = '';
        foreach ($dom->getElementsByTagName('link') as $link) {
            if (mb_strtolower($link->getAttribute('rel')) === 'canonical') {
                $canonical = PageFetcher::absoluteUrl($response['url'], $link->getAttribute('href'));
                break;
            }
        }

        return [
            'url' => $response['url'],
            'status' => $response['status'],
            'redirects' => $response['redirects'],
            'time_ms' => $response['time_ms'],
            'size_bytes' => mb_strlen($response['body'], '8bit'),
            'title' => $title,
            'title_length' => mb_strlen($title),
            'description' => $description,
            'description_length' => mb_strlen($description),
            'lang' => $dom->documentElement instanceof DOMElement ? $dom->documentElement->getAttribute('lang') : '',
            'viewport' => $this->metaContent($dom, 'viewport'),
            'charset' => $charset,
            'canonical' => $canonical,
            'meta_robots' => mb_trim($this->metaContent($dom, 'robots') . ', ' . $this->metaContent($dom, 'googlebot'), ', '),
            'x_robots_tag' => $response['headers']['x-robots-tag'],
            'hsts' => $response['headers']['strict-transport-security'] !== '',
            'mixed_content' => $this->mixedContent($xpath),
            'word_count' => $this->wordCount($xpath),
        ];
    }

    private function metaContent(DOMDocument $dom, string $name): string
    {
        foreach ($dom->getElementsByTagName('meta') as $meta) {
            if (mb_strtolower($meta->getAttribute('name')) === $name) {
                return mb_trim($meta->getAttribute('content'));
            }
        }

        return '';
    }

    /**
     * Resources loaded over plain http on an https page (browsers block or warn about them).
     *
     * @return list<string>
     */
    private function mixedContent(DOMXPath $xpath): array
    {
        $urls = [];
        $query = '//img/@src | //script/@src | //iframe/@src | //source/@src | //video/@src | //audio/@src | //link[contains(translate(@rel, "STYLESHEET", "stylesheet"), "stylesheet")]/@href';

        foreach ($xpath->query($query) ?: [] as $attribute) {
            $value = mb_trim((string) $attribute->nodeValue);

            if (str_starts_with(mb_strtolower($value), 'http://')) {
                $urls[] = $value;
            }
        }

        return array_slice(array_values(array_unique($urls)), 0, 20);
    }

    private function wordCount(DOMXPath $xpath): int
    {
        $text = '';
        foreach ($xpath->query('//body//text()[not(ancestor::script) and not(ancestor::style) and not(ancestor::noscript) and not(ancestor::template)]') ?: [] as $node) {
            $text .= ' ' . $node->nodeValue;
        }

        $words = preg_split('/[\s\p{P}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY);

        return is_array($words) ? count($words) : 0;
    }

    /**
     * @param  key-of<PageFetcher::USER_AGENTS>  $userAgent
     * @return list<array<string, mixed>>
     */
    private function links(DOMDocument $dom, string $pageUrl, string $userAgent): array
    {
        $output = [];
        $host = mb_strtolower((string) parse_url($pageUrl, PHP_URL_HOST));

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

            $href = PageFetcher::absoluteUrl($pageUrl, $link->getAttribute('href'));

            $output[] = [
                'title' => $titleAttribute === '' ? 'Missing title tag' : '',
                'title_attribute' => $titleAttribute,
                'href' => $href,
                'internal' => mb_strtolower((string) parse_url($href, PHP_URL_HOST)) === $host,
                'internal_text' => $text,
                'image' => $image,
                'target' => $link->getAttribute('target'),
                'rel' => $link->getAttribute('rel'),
                'class' => $link->getAttribute('class'),
                'id' => $link->getAttribute('id'),
                'status' => null,
                'check' => 'not_checked',
            ];
        }

        // Check links within the same site (external sites are not contacted).
        $toCheck = [];
        foreach ($output as $row) {
            $target = $this->withoutFragment($row['href']);
            if ($row['internal'] && str_starts_with($target, 'https://') && count($toCheck) < self::MAX_LINK_CHECKS) {
                $toCheck[$target] = true;
            }
        }

        if ($toCheck === [] || ! $this->hasTime()) {
            return $output;
        }

        $checked = $this->fetcher->many(array_keys($toCheck), 'HEAD', $userAgent);

        foreach ($output as $i => $row) {
            $target = $this->withoutFragment($row['href']);

            if (array_key_exists($target, $checked)) {
                $status = $checked[$target]['status'] ?? null;
                $output[$i]['status'] = $status;
                $output[$i]['check'] = match (true) {
                    $status === null => 'unreachable',
                    $status >= 200 && $status < 300 => 'ok',
                    $status >= 300 && $status < 400 => 'redirect',
                    default => 'broken',
                };
            }
        }

        return $output;
    }

    /**
     * @param  key-of<PageFetcher::USER_AGENTS>  $userAgent
     * @return list<array<string, mixed>>
     */
    private function images(DOMDocument $dom, string $pageUrl, string $userAgent): array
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
                'missing_dimensions' => $img->getAttribute('width') === '' || $img->getAttribute('height') === '',
                'class' => $img->getAttribute('class'),
                'id' => $img->getAttribute('id'),
                'size_bytes' => null,
                'content_type' => '',
                'large' => false,
                'legacy_format' => false,
            ];
        }

        $toCheck = [];
        foreach ($output as $row) {
            if (str_starts_with($row['image'], 'https://') && count($toCheck) < self::MAX_IMAGE_SIZE_CHECKS) {
                $toCheck[$row['image']] = true;
            }
        }

        if ($toCheck === [] || ! $this->hasTime()) {
            return $output;
        }

        $checked = $this->fetcher->many(array_keys($toCheck), 'HEAD', $userAgent);

        foreach ($output as $i => $row) {
            $response = $checked[$row['image']] ?? null;

            if ($response === null || $response['status'] !== 200) {
                continue;
            }

            $contentType = mb_strtolower(mb_trim(explode(';', $response['content_type'])[0]));
            $output[$i]['size_bytes'] = $response['content_length'];
            $output[$i]['content_type'] = $contentType;
            $output[$i]['large'] = ($response['content_length'] ?? 0) > self::LARGE_IMAGE_BYTES;
            $output[$i]['legacy_format'] = in_array($contentType, ['image/jpeg', 'image/png', 'image/gif', 'image/bmp'], true);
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
            } elseif (($label === 'og:image' || $label === 'twitter:image') && $imageChecks < self::MAX_IMAGE_CHECKS && $this->hasTime()) {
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
     * @return array{0: array<string, mixed>, 1: RobotsTxt|null}
     */
    private function robots(string $baseUrl, string $pageUrl, ?array $basicAuth, string $userAgent): array
    {
        $response = $this->fetcher->get($baseUrl . '/robots.txt', $basicAuth, $userAgent);
        $found = $response !== null && $response['status'] === 200;
        $content = $found ? $response['body'] : '';
        $robotsTxt = $found ? RobotsTxt::parse($content) : null;

        $path = (string) parse_url($pageUrl, PHP_URL_PATH);
        $query = parse_url($pageUrl, PHP_URL_QUERY);
        $path = ($path === '' ? '/' : $path) . (is_string($query) ? '?' . $query : '');

        return [[
            'found' => $found,
            'status' => $response['status'] ?? null,
            'content' => mb_strcut($content, 0, self::MAX_FILE_BYTES, 'UTF-8'),
            'truncated' => mb_strlen($content, '8bit') > self::MAX_FILE_BYTES,
            'sitemaps' => $robotsTxt->sitemaps ?? [],
            'googlebot_allowed' => $robotsTxt?->isAllowed('googlebot', $path) ?? true,
        ], $robotsTxt];
    }

    /**
     * Sitemap from the robots.txt "Sitemap:" lines (or /sitemap.xml), following one level
     * of sitemap index, and whether the scanned page is listed.
     *
     * @param  array{0: string, 1: string}|null  $basicAuth
     * @param  key-of<PageFetcher::USER_AGENTS>  $userAgent
     * @return array<string, mixed>
     */
    private function sitemap(string $baseUrl, string $pageUrl, ?RobotsTxt $robotsTxt, ?array $basicAuth, string $userAgent): array
    {
        $candidates = array_values(array_filter($robotsTxt->sitemaps ?? [], fn (string $url): bool => str_starts_with(mb_strtolower($url), 'https://')));
        $candidates = $candidates === [] ? [$baseUrl . '/sitemap.xml'] : array_slice($candidates, 0, 3);

        $response = null;
        $source = $candidates[0];

        foreach ($candidates as $candidate) {
            $response = $this->fetcher->get($candidate, $basicAuth, $userAgent);
            $source = $candidate;

            if ($response !== null && $response['status'] === 200) {
                break;
            }
        }

        if ($response === null || $response['status'] !== 200) {
            return ['found' => false, 'status' => $response['status'] ?? null, 'source' => $source, 'valid' => false, 'content' => '', 'truncated' => false, 'is_index' => false, 'url_count' => 0, 'listed' => null];
        }

        // libxml does not load external entities by default (no XXE); never pass LIBXML_NOENT here.
        $document = new DOMDocument;
        $document->preserveWhiteSpace = false;
        $document->formatOutput = true;
        $parsed = @$document->loadXML($response['body'], LIBXML_NONET) === true;
        $formatted = $parsed ? $document->saveXML() : false;
        $content = $formatted !== false ? $formatted : $response['body'];

        $isIndex = $parsed && $document->documentElement?->localName === 'sitemapindex';
        $locs = $parsed ? $this->sitemapLocs($document) : [];
        $pageLocs = $isIndex ? [] : $locs;

        if ($isIndex && $this->hasTime()) {
            $children = array_values(array_filter($locs, fn (string $url): bool => str_starts_with(mb_strtolower($url), 'https://')));

            foreach ($this->fetcher->many(array_slice($children, 0, self::MAX_CHILD_SITEMAPS), 'GET', $userAgent) as $child) {
                $childDocument = new DOMDocument;

                if ($child !== null && $child['status'] === 200 && @$childDocument->loadXML($child['body'], LIBXML_NONET) === true) {
                    $pageLocs = array_merge($pageLocs, $this->sitemapLocs($childDocument));
                }
            }
        }

        $normalizedPage = $this->normalizeUrl($pageUrl);
        $listed = array_any($pageLocs, fn (string $loc): bool => $this->normalizeUrl($loc) === $normalizedPage);

        return [
            'found' => true,
            'status' => $response['status'],
            'source' => $source,
            'valid' => $formatted !== false,
            'content' => mb_strcut($content, 0, self::MAX_FILE_BYTES, 'UTF-8'),
            'truncated' => mb_strlen($content, '8bit') > self::MAX_FILE_BYTES,
            'is_index' => $isIndex,
            'url_count' => count($pageLocs),
            // Unknown when an index could not be followed within the time budget.
            'listed' => $listed || ! $isIndex || $pageLocs !== [] ? $listed : null,
        ];
    }

    /**
     * @return list<string>
     */
    private function sitemapLocs(DOMDocument $document): array
    {
        $locs = [];
        foreach ($document->getElementsByTagName('loc') as $loc) {
            $locs[] = mb_trim($loc->textContent);
        }

        return $locs;
    }

    /**
     * Canonical and hreflang links, with hreflang validation (codes, self link,
     * x-default, and whether alternates link back to this page).
     *
     * @param  key-of<PageFetcher::USER_AGENTS>  $userAgent
     * @return list<array<string, mixed>>
     */
    private function others(DOMDocument $dom, string $pageUrl, string $userAgent): array
    {
        $output = [];

        foreach ($dom->getElementsByTagName('link') as $link) {
            $rel = mb_strtolower($link->getAttribute('rel'));

            if ($rel === 'canonical') {
                $canonical = PageFetcher::absoluteUrl($pageUrl, $link->getAttribute('href'));

                $output[] = [
                    'type' => 'Canonical',
                    'code' => '',
                    'value' => $canonical,
                    'color' => $this->normalizeUrl($canonical) === $this->normalizeUrl($pageUrl) ? 'green' : 'red',
                    'issues' => [],
                ];
            }

            if ($rel === 'alternate' && $link->getAttribute('hreflang') !== '') {
                $code = $link->getAttribute('hreflang');

                $output[] = [
                    'type' => 'Hreflang (' . $code . ')',
                    'code' => $code,
                    'value' => PageFetcher::absoluteUrl($pageUrl, $link->getAttribute('href')),
                    'color' => '',
                    'issues' => preg_match('/^(x-default|[a-z]{2,3}(-[a-z]{4})?(-([a-z]{2}|\d{3}))?)$/i', $code) === 1 ? [] : ['Invalid language code'],
                ];
            }
        }

        $normalizedPage = $this->normalizeUrl($pageUrl);
        $alternates = [];
        foreach ($output as $row) {
            if ($row['code'] !== '' && $this->normalizeUrl($row['value']) !== $normalizedPage && str_starts_with($row['value'], 'https://')) {
                $alternates[$row['value']] = true;
            }
        }

        if ($alternates === [] || ! $this->hasTime()) {
            return $output;
        }

        $pages = $this->fetcher->many(array_slice(array_keys($alternates), 0, self::MAX_HREFLANG_CHECKS), 'GET', $userAgent);

        foreach ($output as $i => $row) {
            if ($row['code'] === '' || ! array_key_exists($row['value'], $pages)) {
                continue;
            }

            $alternate = $pages[$row['value']];

            if ($alternate === null) {
                $output[$i]['issues'][] = 'Could not be reached';
            } elseif ($alternate['status'] !== 200) {
                $output[$i]['issues'][] = 'Answers with status ' . $alternate['status'];
            } elseif (! $this->linksBack($alternate['body'], $row['value'], $normalizedPage)) {
                $output[$i]['issues'][] = 'Does not link back to this page with hreflang';
            }
        }

        return $output;
    }

    private function linksBack(string $html, string $alternateUrl, string $normalizedPage): bool
    {
        foreach ($this->parseHtml($html)->getElementsByTagName('link') as $link) {
            if (mb_strtolower($link->getAttribute('rel')) === 'alternate' && $link->getAttribute('hreflang') !== ''
                && $this->normalizeUrl(PageFetcher::absoluteUrl($alternateUrl, $link->getAttribute('href'))) === $normalizedPage) {
                return true;
            }
        }

        return false;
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
                'problems' => $valid ? $this->validator->validateJsonLd($decoded) : [],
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

            $itemType = $node->getAttribute('itemtype');

            $output[] = [
                'type' => 'Microdata',
                'schema' => $itemType !== '' ? [$itemType] : [],
                'valid' => true,
                'problems' => $this->validator->validateMicrodata($itemType, array_map(strval(...), array_keys($properties))),
                'value' => $properties,
            ];
        }

        return $output;
    }

    /**
     * @param  array<string, mixed>  $page
     * @param  array<string, mixed>  $robots
     * @return array{indexable: bool, reasons: list<string>, canonical_elsewhere: bool}
     */
    private function indexability(array $page, array $robots, string $pageUrl): array
    {
        $reasons = [];

        if (preg_match('/\bnoindex\b|\bnone\b/i', (string) $page['meta_robots']) === 1) {
            $reasons[] = 'The robots meta tag contains noindex.';
        }

        if (preg_match('/\bnoindex\b|\bnone\b/i', (string) $page['x_robots_tag']) === 1) {
            $reasons[] = 'The X-Robots-Tag header contains noindex.';
        }

        if ($robots['googlebot_allowed'] === false) {
            $reasons[] = 'robots.txt blocks Googlebot from this page.';
        }

        return [
            'indexable' => $reasons === [],
            'reasons' => $reasons,
            'canonical_elsewhere' => $page['canonical'] !== '' && $this->normalizeUrl((string) $page['canonical']) !== $this->normalizeUrl($pageUrl),
        ];
    }

    /**
     * Open Graph / Twitter tags and the preview a social network would show.
     *
     * @param  list<array<string, mixed>>  $meta
     * @param  array<string, mixed>  $page
     * @return array<string, mixed>
     */
    private function social(array $meta, array $page, string $pageUrl): array
    {
        $tags = [];
        foreach ($meta as $row) {
            $label = mb_strtolower((string) $row['label']);
            if (in_array($label, self::SOCIAL_TAGS, true) && ! isset($tags[$label])) {
                $tags[$label] = (string) $row['content'];
            }
        }

        $image = $tags['og:image'] ?? $tags['twitter:image'] ?? '';

        return [
            'tags' => $tags,
            'missing' => array_values(array_diff(self::REQUIRED_SOCIAL_TAGS, array_keys($tags))),
            'preview' => [
                'title' => $tags['og:title'] ?? $page['title'],
                'description' => $tags['og:description'] ?? $page['description'],
                'image' => $image !== '' ? PageFetcher::absoluteUrl($pageUrl, $image) : '',
                'site' => (string) parse_url($pageUrl, PHP_URL_HOST),
            ],
        ];
    }

    /**
     * Fetch the page again as a different visitor (Googlebot vs a browser) and list what
     * differs. Large differences can mean the site shows search engines other content.
     *
     * @param  array{0: string, 1: string}|null  $basicAuth
     * @param  key-of<PageFetcher::USER_AGENTS>  $userAgent
     * @param  array<string, mixed>  $page
     * @param  list<array<string, mixed>>  $headings
     * @return array<string, mixed>
     */
    private function comparison(string $pageUrl, ?array $basicAuth, string $userAgent, array $page, array $headings, int $linkCount): array
    {
        $other = match ($userAgent) {
            'googlebot_smartphone' => 'mobile',
            'googlebot_desktop' => 'desktop',
            default => 'googlebot_smartphone',
        };

        if (! $this->hasTime()) {
            return ['compared_as' => $other, 'status' => 'skipped', 'differences' => []];
        }

        $response = $this->fetcher->get($pageUrl, $basicAuth, $other);

        if ($response === null) {
            return ['compared_as' => $other, 'status' => 'failed', 'differences' => []];
        }

        $otherDom = $this->parseHtml($response['body']);
        $otherPage = $this->page($otherDom, $response);
        $otherHeadings = $this->headings($otherDom);

        $firstH1 = fn (array $list): string => (string) (array_values(array_filter($list, fn (array $h): bool => $h['type'] === 'H1'))[0]['text'] ?? '');

        $fields = [
            'status' => ['Status code', $page['status'], $otherPage['status']],
            'title' => ['Title', $page['title'], $otherPage['title']],
            'description' => ['Meta description', $page['description'], $otherPage['description']],
            'canonical' => ['Canonical', $page['canonical'], $otherPage['canonical']],
            'meta_robots' => ['Robots meta tag', $page['meta_robots'], $otherPage['meta_robots']],
            'h1' => ['First H1', $firstH1($headings), $firstH1($otherHeadings)],
            'links' => ['Number of links', $linkCount, $otherDom->getElementsByTagName('a')->length],
        ];

        $differences = [];
        foreach ($fields as $field => [$label, $scanned, $compared]) {
            if ($scanned !== $compared) {
                $differences[] = ['field' => $field, 'label' => $label, 'scanned' => $scanned, 'other' => $compared];
            }
        }

        $words = (int) $page['word_count'];
        $otherWords = (int) $otherPage['word_count'];
        if (abs($words - $otherWords) > max(50, (int) ($words * 0.1))) {
            $differences[] = ['field' => 'word_count', 'label' => 'Number of words', 'scanned' => $words, 'other' => $otherWords];
        }

        return ['compared_as' => $other, 'status' => 'compared', 'differences' => $differences];
    }

    /**
     * Overview of every check as pass / warn / fail / info, shown first in the front-end.
     *
     * @param  array<string, mixed>  $results
     * @param  list<array<string, mixed>>  $links
     * @param  list<array<string, mixed>>  $images
     * @param  list<array<string, mixed>>  $headings
     * @param  list<array<string, mixed>>  $others
     * @return list<array{area: string, status: string, message: string}>
     */
    private function checks(array $results, array $links, array $images, array $headings, array $others): array
    {
        /** @var array<string, mixed> $page */
        $page = $results['page'];
        /** @var array{indexable: bool, reasons: list<string>, canonical_elsewhere: bool} $indexability */
        $indexability = $results['indexability'];
        /** @var array<string, mixed> $robots */
        $robots = $results['robots'];
        /** @var array<string, mixed> $sitemap */
        $sitemap = $results['sitemap'];
        /** @var array{missing: list<string>} $social */
        $social = $results['social'];
        /** @var array{status: string, compared_as: string, differences: list<array<string, mixed>>} $comparison */
        $comparison = $results['comparison'];
        /** @var array{response: list<array<string, mixed>>} $structured */
        $structured = $results['structured_data'];

        $checks = [];
        $add = function (string $area, string $status, string $message) use (&$checks): void {
            $checks[] = ['area' => $area, 'status' => $status, 'message' => $message];
        };

        // Indexing
        foreach ($indexability['reasons'] as $reason) {
            $add('Indexing', 'fail', $reason . ' Search engines will not show this page.');
        }
        if ($indexability['indexable']) {
            $add('Indexing', 'pass', 'Search engines are allowed to index this page.');
        }
        if ($page['canonical'] === '') {
            $add('Indexing', 'warn', 'No canonical link: add one to tell search engines the main address of this page.');
        } elseif ($indexability['canonical_elsewhere']) {
            $add('Indexing', 'warn', 'The canonical link points to another address, so search engines may index that one instead.');
        } else {
            $add('Indexing', 'pass', 'The canonical link points to this page.');
        }

        // Response
        $redirects = count((array) $page['redirects']);
        $add('Response', $redirects === 0 ? 'pass' : 'warn', $redirects === 0 ? 'The page loads without redirects.' : "The address redirects {$redirects} time(s) before the page loads. Link to the final address instead.");
        $add('Response', $page['time_ms'] > self::SLOW_RESPONSE_MS ? 'warn' : 'pass', 'The server answered in ' . $page['time_ms'] . ' ms' . ($page['time_ms'] > self::SLOW_RESPONSE_MS ? ', which is slow.' : '.'));

        // Content
        $add('Content', ...$this->lengthCheck('title', (string) $page['title'], (int) $page['title_length'], self::TITLE_LENGTH));
        $add('Content', ...$this->lengthCheck('meta description', (string) $page['description'], (int) $page['description_length'], self::DESCRIPTION_LENGTH));

        $levels = array_map(fn (array $h): int => (int) mb_substr((string) $h['type'], 1), $headings);
        $h1Count = count(array_filter($levels, fn (int $level): bool => $level === 1));
        $add('Content', match (true) {
            $h1Count === 0 => 'fail',
            $h1Count > 1 => 'warn',
            default => 'pass',
        }, match (true) {
            $h1Count === 0 => 'There is no H1 heading. Every page should have one main heading.',
            $h1Count > 1 => "There are {$h1Count} H1 headings. Usually a page should have only one.",
            default => 'The page has one H1 heading.',
        });

        $previous = 0;
        foreach ($levels as $level) {
            if ($previous > 0 && $level > $previous + 1) {
                $add('Content', 'warn', "A heading level is skipped (H{$previous} is followed by H{$level}).");
                break;
            }
            $previous = $level;
        }

        if ((int) $page['word_count'] < 300) {
            $add('Content', 'info', 'The page has ' . $page['word_count'] . ' words. Pages with little text can be harder to rank.');
        }

        // Links
        $broken = count(array_filter($links, fn (array $l): bool => in_array($l['check'], ['broken', 'unreachable'], true)));
        $redirecting = count(array_filter($links, fn (array $l): bool => $l['check'] === 'redirect'));
        $checkedLinks = count(array_filter($links, fn (array $l): bool => $l['check'] !== 'not_checked'));
        if ($checkedLinks > 0) {
            $add('Links', $broken > 0 ? 'fail' : 'pass', $broken > 0 ? "{$broken} link(s) to this site are broken." : 'No broken links to this site were found.');
        }
        if ($redirecting > 0) {
            $add('Links', 'warn', "{$redirecting} link(s) to this site point to an address that redirects.");
        }

        // Images
        $missingAlt = count(array_filter($images, fn (array $i): bool => $i['alt'] === ''));
        $missingSize = count(array_filter($images, fn (array $i): bool => $i['missing_dimensions']));
        $large = count(array_filter($images, fn (array $i): bool => $i['large']));
        $legacy = count(array_filter($images, fn (array $i): bool => $i['legacy_format']));
        if ($images !== []) {
            $add('Images', $missingAlt > 0 ? 'warn' : 'pass', $missingAlt > 0 ? "{$missingAlt} image(s) have no alternative text." : 'All images have alternative text.');
            $add('Images', $missingSize > 0 ? 'warn' : 'pass', $missingSize > 0 ? "{$missingSize} image(s) have no width or height, which can make the page jump while loading." : 'All images have a width and height.');
        }
        if ($large > 0) {
            $add('Images', 'warn', "{$large} image(s) are larger than " . intdiv(self::LARGE_IMAGE_BYTES, 1000) . ' KB.');
        }
        if ($legacy > 0) {
            $add('Images', 'info', "{$legacy} image(s) use JPEG, PNG or GIF. WebP or AVIF files are usually smaller.");
        }

        // Technical
        $add('Technical', $page['lang'] !== '' ? 'pass' : 'warn', $page['lang'] !== '' ? 'The page language is set (' . $page['lang'] . ').' : 'The page does not set its language (lang attribute on <html>).');
        $add('Technical', $page['viewport'] !== '' ? 'pass' : 'fail', $page['viewport'] !== '' ? 'The page has a viewport meta tag for mobile devices.' : 'There is no viewport meta tag, so the page may not work well on phones.');
        $add('Technical', $page['charset'] !== '' ? 'pass' : 'warn', $page['charset'] !== '' ? 'The character encoding is set (' . $page['charset'] . ').' : 'The character encoding is not set.');
        $add('Technical', $page['hsts'] ? 'pass' : 'warn', $page['hsts'] ? 'The site forces secure connections (HSTS).' : 'The site does not send an HSTS header to force secure connections.');
        $mixed = count((array) $page['mixed_content']);
        if ($mixed > 0) {
            $add('Technical', 'fail', "{$mixed} file(s) are loaded over insecure http on this https page.");
        }

        // Crawling
        $add('Crawling', $robots['found'] ? 'pass' : 'warn', $robots['found'] ? 'robots.txt was found.' : 'robots.txt was not found.');
        if (! $sitemap['found']) {
            $add('Crawling', 'warn', 'No sitemap was found.');
        } else {
            $add('Crawling', 'pass', 'A sitemap was found with ' . $sitemap['url_count'] . ' address(es).');
            if ($sitemap['listed'] === false) {
                $add('Crawling', 'warn', 'This page is not listed in the sitemap.');
            }
        }
        if ($robots['found'] && $robots['sitemaps'] === []) {
            $add('Crawling', 'info', 'robots.txt does not point to the sitemap (Sitemap: line).');
        }

        // Languages
        $hreflang = array_values(array_filter($others, fn (array $row): bool => $row['code'] !== ''));
        if ($hreflang !== []) {
            $issues = array_sum(array_map(fn (array $row): int => count($row['issues']), $hreflang));
            $hasDefault = array_any($hreflang, fn (array $row): bool => mb_strtolower((string) $row['code']) === 'x-default');
            $hasSelf = array_any($hreflang, fn (array $row): bool => $this->normalizeUrl((string) $row['value']) === $this->normalizeUrl((string) $page['url']));
            $add('Languages', $issues > 0 ? 'warn' : 'pass', $issues > 0 ? "{$issues} problem(s) were found in the hreflang links." : 'The hreflang links look correct.');
            if (! $hasSelf) {
                $add('Languages', 'warn', 'The hreflang links do not include this page itself.');
            }
            if (! $hasDefault) {
                $add('Languages', 'info', 'There is no x-default hreflang link for visitors in other languages.');
            }
        }

        // Social
        $add('Social', $social['missing'] === [] ? 'pass' : 'warn', $social['missing'] === [] ? 'All main social sharing tags are present.' : 'Missing social sharing tags: ' . implode(', ', $social['missing']) . '.');

        // Structured data
        $items = $structured['response'];
        if ($items === []) {
            $add('Structured data', 'info', 'The page has no structured data.');
        } else {
            $invalid = count(array_filter($items, fn (array $i): bool => ! $i['valid']));
            $problems = array_sum(array_map(fn (array $i): int => count($i['problems']), $items));
            if ($invalid > 0) {
                $add('Structured data', 'fail', "{$invalid} JSON-LD block(s) are not valid JSON.");
            }
            $add('Structured data', $problems > 0 ? 'warn' : 'pass', $problems > 0 ? "{$problems} required propert(ies) are missing for rich results." : 'No required properties are missing.');
        }

        // Comparison
        if ($comparison['status'] === 'compared') {
            $differences = count($comparison['differences']);
            $add('Visitors', $differences > 0 ? 'warn' : 'pass', $differences > 0
                ? "The page looks different when visited by another visitor type ({$differences} difference(s)). Search engines may see other content than people."
                : 'The page looks the same to search engines and to browsers.');
        }

        $order = ['fail' => 0, 'warn' => 1, 'info' => 2, 'pass' => 3];
        usort($checks, fn (array $a, array $b): int => $order[$a['status']] <=> $order[$b['status']]);

        return $checks;
    }

    /**
     * @param  array{0: int, 1: int}  $range
     * @return array{0: string, 1: string}
     */
    private function lengthCheck(string $name, string $value, int $length, array $range): array
    {
        return match (true) {
            $value === '' => ['fail', 'The page has no ' . $name . '.'],
            $length < $range[0] => ['warn', "The {$name} is short ({$length} characters). Aim for {$range[0]} to {$range[1]}."],
            $length > $range[1] => ['warn', "The {$name} is long ({$length} characters) and may be cut off in search results. Aim for {$range[0]} to {$range[1]}."],
            default => ['pass', "The {$name} has a good length ({$length} characters)."],
        };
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

    private function withoutFragment(string $url): string
    {
        return explode('#', $url, 2)[0];
    }

    /**
     * For comparing addresses: no fragment, lowercase scheme and host, no trailing slash.
     */
    private function normalizeUrl(string $url): string
    {
        $url = $this->withoutFragment(mb_trim($url));
        $parts = parse_url($url);

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return $url;
        }

        $path = mb_rtrim($parts['path'] ?? '', '/');
        $query = isset($parts['query']) ? '?' . $parts['query'] : '';
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';

        return mb_strtolower($parts['scheme'] . '://' . $parts['host']) . $port . $path . $query;
    }

    private function baseUrl(string $url): string
    {
        $parts = parse_url($url);
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';

        return ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . $port;
    }
}
