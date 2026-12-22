<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

const SITE = 'https://93.184.216.34';

beforeEach(function () {
    config([
        'cors.groups.tools' => ['https://tools.test'],
        'cors.allowed_origins' => ['https://tools.test'],
    ]);
    $this->withHeaders(['Origin' => 'https://tools.test']);
    Http::preventStrayRequests();
});

/**
 * Scan SITE/page with the given fakes (anything else answers 404) and return the results.
 *
 * @param  array<string, mixed>  $fakes
 * @return array<string, mixed>
 */
function scanResults(string $html, array $fakes = []): array
{
    Http::fake(array_merge([SITE . '/page' => Http::response($html, 200)], $fakes, ['*' => Http::response('', 404)]));

    $uuid = test()->postJson('/api/v1/tools/scans', ['url' => SITE . '/page'])->assertOk()->json('uuid');

    return test()->getJson("/api/v1/tools/scans/{$uuid}")->assertOk()->json('results');
}

/**
 * @param  array<string, mixed>  $results
 */
function checkMessages(array $results, string $status): array
{
    return collect($results['checks'])->where('status', $status)->pluck('message')->all();
}

test('reports page basics and their checks', function () {
    $results = scanResults(<<<'HTML'
        <html><head>
            <title>Short</title>
            <meta name="robots" content="noindex, follow">
            <link rel="canonical" href="https://93.184.216.34/other">
            <script src="http://cdn.example/app.js"></script>
        </head><body><h2>A</h2><h4>B</h4></body></html>
        HTML);

    expect($results['page'])
        ->title->toBe('Short')
        ->title_length->toBe(5)
        ->description->toBe('')
        ->lang->toBe('')
        ->viewport->toBe('')
        ->mixed_content->toBe(['http://cdn.example/app.js'])
        ->and($results['indexability'])
        ->indexable->toBeFalse()
        ->canonical_elsewhere->toBeTrue();

    $fails = checkMessages($results, 'fail');
    expect($fails)->toContain('The page has no meta description.')
        ->toContain('There is no H1 heading. Every page should have one main heading.')
        ->toContain('There is no viewport meta tag, so the page may not work well on phones.')
        ->toContain('1 file(s) are loaded over insecure http on this https page.')
        ->toContain('The robots meta tag contains noindex. Search engines will not show this page.');

    expect(checkMessages($results, 'warn'))
        ->toContain('The title is short (5 characters). Aim for 30 to 60.')
        ->toContain('A heading level is skipped (H2 is followed by H4).')
        ->toContain('The canonical link points to another address, so search engines may index that one instead.');

    // Failures are listed first
    expect($results['checks'][0]['status'])->toBe('fail');
});

test('detects noindex in the X-Robots-Tag header and robots.txt blocking', function () {
    Http::fake([
        SITE . '/page' => Http::response('<html><title>Hi</title></html>', 200, ['X-Robots-Tag' => 'noindex']),
        SITE . '/robots.txt' => Http::response("User-agent: Googlebot\nDisallow: /page\n", 200),
        '*' => Http::response('', 404),
    ]);

    $uuid = $this->postJson('/api/v1/tools/scans', ['url' => SITE . '/page'])->json('uuid');
    $results = $this->getJson("/api/v1/tools/scans/{$uuid}")->json('results');

    expect($results['page']['x_robots_tag'])->toBe('noindex')
        ->and($results['robots']['googlebot_allowed'])->toBeFalse()
        ->and($results['indexability']['reasons'])->toBe([
            'The X-Robots-Tag header contains noindex.',
            'robots.txt blocks Googlebot from this page.',
        ]);
});

test('reports redirects before the page', function () {
    $results = scanResults('<html></html>', [
        SITE . '/start' => Http::response('', 301, ['Location' => '/page']),
    ]);

    expect($results['page']['redirects'])->toBe([]);

    Http::fake([
        SITE . '/start' => Http::response('', 301, ['Location' => '/page']),
        SITE . '/page' => Http::response('<html></html>', 200),
        '*' => Http::response('', 404),
    ]);
    $uuid = $this->postJson('/api/v1/tools/scans', ['url' => SITE . '/start'])->json('uuid');

    $this->getJson("/api/v1/tools/scans/{$uuid}")
        ->assertJsonPath('results.page.url', SITE . '/page')
        ->assertJsonPath('results.page.redirects', [['url' => SITE . '/start', 'status' => 301]]);
});

test('checks links to the same site, not to other sites', function () {
    $results = scanResults(<<<'HTML'
        <html><body>
            <a href="/ok">OK</a>
            <a href="/moved#top">Moved</a>
            <a href="/missing">Missing</a>
            <a href="https://other.example/">Other site</a>
        </body></html>
        HTML, [
        SITE . '/ok' => Http::response('', 200),
        SITE . '/moved' => Http::response('', 301, ['Location' => '/ok']),
    ]);

    expect(collect($results['links']['response'])->pluck('check')->all())
        ->toBe(['ok', 'redirect', 'broken', 'not_checked']);

    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'other.example'));
    expect(checkMessages($results, 'fail'))->toContain('1 link(s) to this site are broken.');
});

test('retries links with GET when HEAD is not allowed', function () {
    Http::fake(function (Request $request) {
        return match (true) {
            $request->url() === SITE . '/page' => Http::response('<a href="/head-refused">x</a>', 200),
            $request->url() === SITE . '/head-refused' && $request->method() === 'HEAD' => Http::response('', 405),
            $request->url() === SITE . '/head-refused' => Http::response('fine', 200),
            default => Http::response('', 404),
        };
    });

    $uuid = $this->postJson('/api/v1/tools/scans', ['url' => SITE . '/page'])->json('uuid');

    $this->getJson("/api/v1/tools/scans/{$uuid}")->assertJsonPath('results.links.response.0.check', 'ok');
});

test('reports image sizes, formats and missing dimensions', function () {
    $results = scanResults('<html><body><img src="/big.jpg" alt="Big"><img src="/small.webp" alt="Small" width="10" height="10"></body></html>', [
        SITE . '/big.jpg' => Http::response('', 200, ['Content-Type' => 'image/jpeg', 'Content-Length' => '500000']),
        SITE . '/small.webp' => Http::response('', 200, ['Content-Type' => 'image/webp', 'Content-Length' => '2000']),
    ]);

    expect($results['images']['response'][0])
        ->size_bytes->toBe(500000)
        ->large->toBeTrue()
        ->legacy_format->toBeTrue()
        ->missing_dimensions->toBeTrue()
        ->and($results['images']['response'][1])
        ->large->toBeFalse()
        ->legacy_format->toBeFalse()
        ->missing_dimensions->toBeFalse();
});

test('follows the sitemap from robots.txt and sitemap indexes', function () {
    $results = scanResults('<html></html>', [
        SITE . '/robots.txt' => Http::response("User-agent: *\nSitemap: " . SITE . "/index.xml\n", 200),
        SITE . '/index.xml' => Http::response('<?xml version="1.0"?><sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><sitemap><loc>' . SITE . '/pages.xml</loc></sitemap></sitemapindex>', 200),
        SITE . '/pages.xml' => Http::response('<?xml version="1.0"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>' . SITE . '/page/</loc></url><url><loc>' . SITE . '/x</loc></url></urlset>', 200),
    ]);

    expect($results['sitemap'])
        ->found->toBeTrue()
        ->source->toBe(SITE . '/index.xml')
        ->is_index->toBeTrue()
        ->url_count->toBe(2)
        ->listed->toBeTrue();
});

test('warns when the page is not in the sitemap', function () {
    $results = scanResults('<html></html>', [
        SITE . '/sitemap.xml' => Http::response('<?xml version="1.0"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>' . SITE . '/x</loc></url></urlset>', 200),
    ]);

    expect($results['sitemap']['listed'])->toBeFalse()
        ->and(checkMessages($results, 'warn'))->toContain('This page is not listed in the sitemap.');
});

test('validates hreflang links', function () {
    $results = scanResults(<<<'HTML'
        <html><head>
            <link rel="alternate" hreflang="en" href="https://93.184.216.34/page">
            <link rel="alternate" hreflang="it" href="https://93.184.216.34/it">
            <link rel="alternate" hreflang="de" href="https://93.184.216.34/de">
            <link rel="alternate" hreflang="english" href="https://93.184.216.34/en">
        </head></html>
        HTML, [
        SITE . '/it' => Http::response('<link rel="alternate" hreflang="en" href="https://93.184.216.34/page">', 200),
        SITE . '/de' => Http::response('<html></html>', 200),
    ]);

    $issues = collect($results['others']['response'])->pluck('issues', 'code')->all();

    expect($issues['en'])->toBe([])
        ->and($issues['it'])->toBe([])
        ->and($issues['de'])->toBe(['Does not link back to this page with hreflang'])
        ->and($issues['english'])->toContain('Invalid language code');
    expect(checkMessages($results, 'info'))->toContain('There is no x-default hreflang link for visitors in other languages.');
});

test('lists missing required structured data properties', function () {
    $results = scanResults(<<<'HTML'
        <html><head><script type="application/ld+json">
            {"@context": "https://schema.org", "@graph": [{"@type": "Product", "name": "Chair"}, {"@type": "BreadcrumbList", "itemListElement": []}]}
        </script></head></html>
        HTML);

    expect($results['structured_data']['response'][0]['problems'])->toBe(['Product: missing offers or review or aggregateRating']);
});

test('builds the social preview and lists missing tags', function () {
    $results = scanResults('<html><head><title>Page title</title><meta property="og:image" content="/share.png"></head></html>');

    expect($results['social'])
        ->missing->toBe(['og:title', 'og:description', 'og:url', 'twitter:card'])
        ->preview->toBe([
            'title' => 'Page title',
            'description' => '',
            'image' => SITE . '/share.png',
            'site' => '93.184.216.34',
        ]);
});

test('compares what search engines and browsers get', function () {
    Http::fake(function (Request $request) {
        if ($request->url() !== SITE . '/page') {
            return Http::response('', 404);
        }

        $isGooglebot = str_contains($request->header('User-Agent')[0] ?? '', 'Googlebot');

        return Http::response($isGooglebot ? '<title>For robots</title><h1>Robots</h1>' : '<title>For people</title><h1>People</h1>', 200);
    });

    $uuid = $this->postJson('/api/v1/tools/scans', ['url' => SITE . '/page', 'user_agent' => 'desktop'])->json('uuid');
    $comparison = $this->getJson("/api/v1/tools/scans/{$uuid}")->json('results.comparison');

    expect($comparison['compared_as'])->toBe('googlebot_smartphone')
        ->and($comparison['status'])->toBe('compared')
        ->and(collect($comparison['differences'])->pluck('other', 'field')->all())
        ->toMatchArray(['title' => 'For robots', 'h1' => 'Robots']);
});

test('runs PageSpeed Insights once and stores the result', function () {
    Http::fake([
        SITE . '/page' => Http::response('<html></html>', 200),
        PageSpeedFixture::URL => Http::response(PageSpeedFixture::body(), 200),
        '*' => Http::response('', 404),
    ]);

    $uuid = $this->postJson('/api/v1/tools/scans', ['url' => SITE . '/page'])->json('uuid');

    $this->postJson("/api/v1/tools/scans/{$uuid}/pagespeed")
        ->assertOk()
        ->assertJsonPath('results.pagespeed.score', 87)
        ->assertJsonPath('results.pagespeed.field.0', ['label' => 'Largest Contentful Paint', 'value' => '2.1 s', 'rating' => 'good'])
        ->assertJsonPath('results.pagespeed.field.2.value', '0.05')
        ->assertJsonPath('results.pagespeed.lab.0.value', '1.2 s');

    // Stored: a second call does not run the test again
    $this->postJson("/api/v1/tools/scans/{$uuid}/pagespeed")->assertOk();
    expect(collect(Http::recorded())->filter(fn ($pair) => str_starts_with($pair[0]->url(), mb_rtrim(PageSpeedFixture::URL, '*'))))->toHaveCount(1);
});

test('reports a failed PageSpeed test', function () {
    Http::fake([
        SITE . '/page' => Http::response('<html></html>', 200),
        PageSpeedFixture::URL => Http::response(['error' => ['message' => 'quota']], 429),
        '*' => Http::response('', 404),
    ]);

    $uuid = $this->postJson('/api/v1/tools/scans', ['url' => SITE . '/page'])->json('uuid');

    $this->postJson("/api/v1/tools/scans/{$uuid}/pagespeed")->assertStatus(502);
});

final class PageSpeedFixture
{
    public const URL = 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed*';

    /**
     * @return array<string, mixed>
     */
    public static function body(): array
    {
        return [
            'loadingExperience' => ['metrics' => [
                'LARGEST_CONTENTFUL_PAINT_MS' => ['percentile' => 2100, 'category' => 'FAST'],
                'INTERACTION_TO_NEXT_PAINT' => ['percentile' => 250, 'category' => 'AVERAGE'],
                'CUMULATIVE_LAYOUT_SHIFT_SCORE' => ['percentile' => 5, 'category' => 'FAST'],
            ]],
            'lighthouseResult' => [
                'categories' => ['performance' => ['score' => 0.87]],
                'audits' => [
                    'first-contentful-paint' => ['displayValue' => '1.2 s', 'score' => 0.95],
                    'largest-contentful-paint' => ['displayValue' => '2.5 s', 'score' => 0.8],
                ],
            ],
        ];
    }
}
