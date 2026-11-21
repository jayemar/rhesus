<?php

namespace Tests;

use PHPUnit\Framework\TestCase;
use Rhesus_SiteIconFinder;

final class SiteIconFinderTest extends TestCase
{
    /** @var array<string, string> */
    private array $web = [];
    /** @var string[] */
    private array $fetched = [];
    /** @var array<string, string> Redirects: requested URL => final URL */
    private array $redirects = [];

    private function finder(?callable $allow = null): Rhesus_SiteIconFinder
    {
        return new Rhesus_SiteIconFinder(
            function (string $url) {
                $this->fetched[] = $url;
                $final = $this->redirects[$url] ?? $url;
                return [$this->web[$final] ?? false, $final];
            },
            $allow ?? fn() => true,
            1048576
        );
    }

    public function testCandidatesPreferRelIconBySizeThenAppleTouch(): void
    {
        $html = '<html><head>
            <link rel="apple-touch-icon" href="/touch.png">
            <link rel="icon" href="/16.png" sizes="16x16">
            <link rel="shortcut icon" href="/plain.ico">
            <link rel="icon" href="/192.png" sizes="192x192">
            <link rel="icon" href="/32.png" sizes="32x32">
            <link rel="mask-icon" href="/mask.svg">
            <link rel="stylesheet" href="/style.css">
        </head></html>';

        $this->assertSame([
            'https://example.com/32.png',
            'https://example.com/192.png',
            'https://example.com/plain.ico',
            'https://example.com/16.png',
            'https://example.com/touch.png',
        ], Rhesus_SiteIconFinder::iconCandidates($html, 'https://example.com/blog/post'));
    }

    public function testCandidatesSkipSvgAndResolveAgainstBase(): void
    {
        $html = '<html><head><base href="https://cdn.example.net/assets/">
            <link rel="icon" type="image/svg+xml" href="icon.svg">
            <link rel="icon" href="icon.svg?v=2">
            <link rel="ICON" href="img/fav.png">
            <link rel="icon" href="//other.example.org/x.ico">
        </head></html>';

        $this->assertSame([
            'https://cdn.example.net/assets/img/fav.png',
            'https://other.example.org/x.ico',
        ], Rhesus_SiteIconFinder::iconCandidates($html, 'https://example.com/'));
    }

    public function testCandidatesFoundOutsideHead(): void
    {
        // Malformed pages can leave links in the body after parsing
        $html = '<p>oops</p><link rel="icon" href="fav.png">';
        $this->assertSame(['https://example.com/a/fav.png'],
            Rhesus_SiteIconFinder::iconCandidates($html, 'https://example.com/a/b'));
    }

    public function testResolve(): void
    {
        $base = 'https://example.com/a/b/page.html';
        $this->assertSame('https://example.com/a/b/x.png', Rhesus_SiteIconFinder::resolve($base, 'x.png'));
        $this->assertSame('https://example.com/a/x.png', Rhesus_SiteIconFinder::resolve($base, '../x.png'));
        $this->assertSame('https://example.com/a/b/x.png', Rhesus_SiteIconFinder::resolve($base, './x.png'));
        $this->assertSame('https://example.com/x.png', Rhesus_SiteIconFinder::resolve($base, '/x.png'));
        $this->assertSame('https://cdn.example.com/x.png', Rhesus_SiteIconFinder::resolve($base, '//cdn.example.com/x.png'));
        $this->assertSame('http://other.com/x.png', Rhesus_SiteIconFinder::resolve($base, 'http://other.com/x.png'));
        $this->assertNull(Rhesus_SiteIconFinder::resolve($base, 'javascript:alert(1)'));
    }

    public function testTriesTheNextCandidateWhenOneFails(): void
    {
        $this->web = [
            'https://example.com/' => '<html><head>
                <link rel="icon" href="/dead.png"><link rel="icon" href="/text.png">
                <link rel="icon" href="/good.png"></head></html>',
            'https://example.com/text.png' => 'not an image',
            'https://example.com/good.png' => PNG_1PX,
        ];

        $found = $this->finder()->find('https://example.com/');

        $this->assertSame('https://example.com/good.png', $found['url']);
        $this->assertSame(PNG_1PX, $found['content']);
    }

    public function testFallsBackToFaviconIcoAtTheFinalUrlsOrigin(): void
    {
        $this->redirects = ['http://example.com/' => 'https://www.example.com/'];
        $this->web = [
            'https://www.example.com/' => '<html><head><link rel="icon" href="/dead.png"></head></html>',
            'https://www.example.com/favicon.ico' => PNG_1PX,
        ];

        $found = $this->finder()->find('http://example.com/');

        $this->assertSame('https://www.example.com/favicon.ico', $found['url']);
    }

    public function testFallsBackToTheHomePageForASiteUnderAPath(): void
    {
        $this->web = [
            'https://user.github.io/project/' => '<html><head></head></html>',
            'https://user.github.io/' => '<html><head><link rel="icon" href="/me.png"></head></html>',
            'https://user.github.io/me.png' => PNG_1PX,
        ];

        $found = $this->finder()->find('https://user.github.io/project/');

        $this->assertSame('https://user.github.io/me.png', $found['url']);
        // /favicon.ico is only tried once, though both pages share it
        $this->assertSame(1, count(array_keys($this->fetched, 'https://user.github.io/favicon.ico')));
    }

    public function testDataUriIcon(): void
    {
        $this->web = ['https://example.com/' =>
            '<html><head><link rel="icon" href="data:image/png;base64,' . base64_encode(PNG_1PX) . '"></head></html>'];

        $found = $this->finder()->find('https://example.com/');

        $this->assertSame(PNG_1PX, $found['content']);
    }

    public function testDisallowedUrlsAreNotFetched(): void
    {
        $this->web = [
            'https://example.com/' => '<html><head><link rel="icon" href="http://10.0.0.1/x.png"></head></html>',
            'http://10.0.0.1/x.png' => PNG_1PX,
        ];

        $found = $this->finder(fn($url) => !str_contains($url, '10.0.0.1'))->find('https://example.com/');

        $this->assertNull($found);
        $this->assertNotContains('http://10.0.0.1/x.png', $this->fetched);
    }

    public function testNothingFound(): void
    {
        $this->assertNull($this->finder()->find('https://example.com/'));
    }
}
