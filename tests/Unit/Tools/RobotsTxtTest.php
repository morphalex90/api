<?php

declare(strict_types=1);

use App\Services\Tools\Scan\RobotsTxt;

test('applies the most specific user agent group and the longest rule', function () {
    $robots = RobotsTxt::parse(<<<'TXT'
        User-agent: *
        Disallow: /

        User-agent: Googlebot
        User-agent: Bingbot
        Disallow: /private
        Allow: /private/public
        Disallow: /*.pdf$

        Sitemap: https://example.com/sitemap.xml
        TXT);

    expect($robots->isAllowed('googlebot', '/'))->toBeTrue()
        ->and($robots->isAllowed('googlebot', '/private/page'))->toBeFalse()
        ->and($robots->isAllowed('googlebot', '/private/public/page'))->toBeTrue()
        ->and($robots->isAllowed('googlebot', '/files/a.pdf'))->toBeFalse()
        ->and($robots->isAllowed('googlebot', '/files/a.pdf?x=1'))->toBeTrue()
        ->and($robots->isAllowed('bingbot', '/private'))->toBeFalse()
        ->and($robots->isAllowed('otherbot', '/anything'))->toBeFalse()
        ->and($robots->sitemaps)->toBe(['https://example.com/sitemap.xml']);
});

test('allows everything when there are no matching rules', function () {
    $robots = RobotsTxt::parse("User-agent: *\nDisallow:\n");

    expect($robots->isAllowed('googlebot', '/page'))->toBeTrue();
});

test('allow wins ties of equal length', function () {
    $robots = RobotsTxt::parse("User-agent: *\nDisallow: /page\nAllow: /page\n");

    expect($robots->isAllowed('googlebot', '/page'))->toBeTrue();
});
