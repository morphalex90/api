<?php

declare(strict_types=1);

use App\Models\Tools\Scan;
use App\Services\Tools\PageFetcher;
use Illuminate\Support\Facades\Http;

// Public IP literal: no DNS lookup needed in tests.
const SCAN_SITE = 'https://93.184.216.34';

beforeEach(function () {
    config([
        'cors.groups.tools' => ['https://tools.test'],
        'cors.allowed_origins' => ['https://tools.test'],
    ]);
    $this->withHeaders(['Origin' => 'https://tools.test']);
    Http::preventStrayRequests();
});

function fakeSite(string $html, array $extra = []): void
{
    Http::fake(array_merge([
        SCAN_SITE . '/robots.txt' => Http::response("User-agent: *\n</pre><img src=x onerror=alert(1)>", 200),
        SCAN_SITE . '/sitemap.xml' => Http::response('<?xml version="1.0"?><urlset><url><loc>' . SCAN_SITE . '/</loc></url></urlset>', 200),
        SCAN_SITE . '/page' => Http::response($html, 200),
    ], $extra));
}

function createScan(): string
{
    return test()->postJson('/api/v1/tools/scans', ['url' => SCAN_SITE . '/page'])
        ->assertOk()
        ->json('uuid');
}

test('creates a scan and returns its uuid', function () {
    fakeSite('<html><body>Hi</body></html>');

    $uuid = createScan();

    expect(Scan::where('uuid', $uuid)->exists())->toBeTrue();
    $this->getJson("/api/v1/tools/scans/{$uuid}")->assertOk()->assertJsonPath('scan.url', SCAN_SITE . '/page');
});

test('returns 404 for unknown scans', function () {
    $this->getJson('/api/v1/tools/scans/not-a-scan')->assertNotFound();
});

test('rejects non-http urls', function (string $url) {
    $this->postJson('/api/v1/tools/scans', ['url' => $url])->assertUnprocessable();
})->with(['http://93.184.216.34/', 'file:///etc/passwd', 'ftp://example.com/', 'gopher://127.0.0.1:6379/', 'not a url']);

test('refuses to fetch internal addresses', function (string $url) {
    Http::fake();

    $this->postJson('/api/v1/tools/scans', ['url' => $url])->assertNotFound();

    Http::assertNothingSent();
})->with([
    'https://127.0.0.1/',
    'https://localhost/',
    'https://10.0.0.5/',
    'https://192.168.1.1/',
    'https://172.16.0.1/',
    'https://169.254.169.254/latest/meta-data/',
    'https://100.64.0.1/',
    'https://[::1]/',
    'https://0.0.0.0/',
    'https://user:pass@93.184.216.34/',
]);

test('does not follow redirects to internal addresses', function () {
    Http::fake([
        SCAN_SITE . '/page' => Http::response('', 302, ['Location' => 'https://169.254.169.254/latest/meta-data/']),
    ]);

    $this->postJson('/api/v1/tools/scans', ['url' => SCAN_SITE . '/page'])->assertNotFound();

    Http::assertSentCount(1);
});

test('does not follow redirects to plain http', function () {
    Http::fake([
        SCAN_SITE . '/page' => Http::response('', 301, ['Location' => 'http://93.184.216.34/page']),
    ]);

    $this->postJson('/api/v1/tools/scans', ['url' => SCAN_SITE . '/page'])->assertNotFound();

    Http::assertSentCount(1);
});

test('follows redirects to public addresses', function () {
    fakeSite('<html><body>Final</body></html>', [
        SCAN_SITE . '/old' => Http::response('', 301, ['Location' => '/page']),
    ]);

    $this->postJson('/api/v1/tools/scans', ['url' => SCAN_SITE . '/old'])->assertOk();
});

test('step responses are plain data, never html', function () {
    fakeSite(<<<'HTML'
        <html><head>
            <meta name="description" content="Desc">
            <meta property="og:url" content="https://93.184.216.34/page">
            <link rel="canonical" href="/page">
        </head><body>
            <h2>Second</h2><h1>First</h1>
            <a href="about" title="About">About us</a>
            <a href="/x"><span><img src="pic&quot;onerror=&quot;alert(1).png"></span></a>
            <img src="/a.png" data-src="/lazy.png">
        </body></html>
        HTML);

    $uuid = createScan();

    $links = $this->getJson("/api/v1/tools/scans/{$uuid}/step_links")->assertOk()->assertJsonPath('count', 2);
    $links->assertJsonPath('response.0.href', SCAN_SITE . '/about')
        ->assertJsonPath('response.0.internal_text', 'About us')
        ->assertJsonPath('response.1.internal_text', '')
        ->assertJsonPath('response.1.image', SCAN_SITE . '/pic%22onerror=%22alert(1).png')
        ->assertJsonPath('response.1.error_class', 'notitle');

    $this->getJson("/api/v1/tools/scans/{$uuid}/step_images")
        ->assertJsonPath('response.1.data_src', '/lazy.png')
        ->assertJsonPath('response.1.image', SCAN_SITE . '/a.png');

    $this->getJson("/api/v1/tools/scans/{$uuid}/step_headings")
        ->assertJsonPath('response.0.type', 'H2')
        ->assertJsonPath('response.1.type', 'H1');

    $this->getJson("/api/v1/tools/scans/{$uuid}/step_meta")
        ->assertJsonPath('count', 2)
        ->assertJsonPath('response.0', ['type' => 'name', 'label' => 'description', 'content' => 'Desc', 'color' => ''])
        ->assertJsonPath('response.1.color', 'green');

    $this->getJson("/api/v1/tools/scans/{$uuid}/step_others")
        ->assertJsonPath('response.0.value', SCAN_SITE . '/page')
        ->assertJsonPath('response.0.color', 'green');

    $this->getJson("/api/v1/tools/scans/{$uuid}/step_robots")
        ->assertJsonPath('response.found', true)
        ->assertJsonPath('response.content', "User-agent: *\n</pre><img src=x onerror=alert(1)>");

    $sitemap = $this->getJson("/api/v1/tools/scans/{$uuid}/step_sitemap")
        ->assertJsonPath('response.found', true)
        ->assertJsonPath('response.valid', true);
    expect($sitemap->json('response.content'))->toContain('<loc>' . SCAN_SITE . '/</loc>');
});

test('does not send basic auth credentials to another host', function () {
    Http::fake([
        SCAN_SITE . '/page' => Http::response('', 302, ['Location' => 'https://93.184.216.35/page']),
        'https://93.184.216.35/page' => Http::response('<html></html>', 200),
    ]);

    $this->postJson('/api/v1/tools/scans', [
        'url' => SCAN_SITE . '/page',
        'auth_username' => 'user',
        'auth_password' => 'secret',
    ])->assertOk();

    Http::assertSent(fn ($request) => $request->url() === SCAN_SITE . '/page' && $request->hasHeader('Authorization'));
    Http::assertSent(fn ($request) => $request->url() === 'https://93.184.216.35/page' && ! $request->hasHeader('Authorization'));
});

test('rate limits scan creation', function () {
    fakeSite('<html></html>');

    foreach (range(1, 5) as $ignored) {
        $this->postJson('/api/v1/tools/scans', ['url' => SCAN_SITE . '/page'])->assertOk();
    }

    $this->postJson('/api/v1/tools/scans', ['url' => SCAN_SITE . '/page'])->assertTooManyRequests();
});

test('fetches the page, robots.txt and sitemap as the chosen user agent', function () {
    fakeSite('<html></html>');

    $uuid = $this->postJson('/api/v1/tools/scans', ['url' => SCAN_SITE . '/page', 'user_agent' => 'googlebot_smartphone'])
        ->assertOk()
        ->json('uuid');

    $this->getJson("/api/v1/tools/scans/{$uuid}")->assertJsonPath('scan.user_agent', 'googlebot_smartphone');
    $this->getJson("/api/v1/tools/scans/{$uuid}/step_robots")->assertOk();
    $this->getJson("/api/v1/tools/scans/{$uuid}/step_sitemap")->assertOk();

    Http::assertSentCount(3);
    Http::assertSent(fn ($request) => str_contains($request->header('User-Agent')[0] ?? '', 'Googlebot/2.1')
        && str_contains($request->header('User-Agent')[0], 'Mobile'));
    Http::assertNotSent(fn ($request) => ! str_contains($request->header('User-Agent')[0] ?? '', 'Googlebot/2.1'));
});

test('uses the scanner user agent by default', function () {
    fakeSite('<html></html>');

    createScan();

    Http::assertSent(fn ($request) => ($request->header('User-Agent')[0] ?? '') === PageFetcher::USER_AGENT);
});

test('rejects unknown user agents', function () {
    $this->postJson('/api/v1/tools/scans', ['url' => SCAN_SITE . '/page', 'user_agent' => 'curl/8'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('user_agent');
});

test('requires both username and password for basic auth', function () {
    $this->postJson('/api/v1/tools/scans', ['url' => SCAN_SITE . '/page', 'auth_username' => 'user'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('auth_password');
});
