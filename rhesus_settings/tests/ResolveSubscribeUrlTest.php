<?php

namespace Tests;

use PHPUnit\Framework\TestCase;
use Rhesus_Settings;
use UrlHelper;

final class ResolveSubscribeUrlTest extends TestCase
{
    private Rhesus_Settings $plugin;

    protected function setUp(): void
    {
        UrlHelper::reset();
        $_SESSION = ['uid' => 42];
        $this->plugin = new Rhesus_Settings();
    }

    private static function rss(string $title, string $itemTitle, string $itemLink): string
    {
        return "<?xml version=\"1.0\"?><rss version=\"2.0\"><channel><title>$title</title><link>https://example.org/</link>"
            . "<item><title>$itemTitle</title><link>$itemLink</link></item></channel></rss>";
    }

    private function page(string $url, string $links): void
    {
        UrlHelper::$responses[$url] = "<html><head>$links</head><body></body></html>";
        UrlHelper::$content_types[$url] = 'text/html; charset=UTF-8';
    }

    private function feed(string $url, string $title, string $itemTitle, string $itemLink): void
    {
        UrlHelper::$responses[$url] = self::rss($title, $itemTitle, $itemLink);
        UrlHelper::$content_types[$url] = 'application/xml';
    }

    private function resolve(string $url): array
    {
        $_REQUEST = ['url' => $url];
        [$status, $content] = $this->plugin->resolveSubscribeUrl();
        $this->assertSame(0, $status);
        return $content;
    }

    public function testSingleAdvertisedFeedIsReturnedDirectly(): void
    {
        $this->page('https://93.184.215.14/', '<link rel="alternate" type="application/rss+xml" href="/feed/">');

        $content = $this->resolve('https://93.184.215.14/');

        $this->assertSame('https://93.184.215.14/feed/', $content['url']);
        $this->assertSame(['https://93.184.215.14/'], UrlHelper::$fetched);
    }

    public function testSeveralAdvertisedFeedsBecomeChoices(): void
    {
        $base = 'https://93.184.215.14';
        $this->page("$base/", '<link rel="alternate" type="application/rss+xml" title="Posts" href="/feed/">'
            . '<link rel="alternate" type="application/rss+xml" title="Comments" href="/comments/feed/">');
        $this->feed("$base/feed/", 'Example', 'A post', "$base/a-post");
        $this->feed("$base/comments/feed/", 'Example comments', 'Re: A post', "$base/a-post#c1");

        $content = $this->resolve("$base/");

        $this->assertArrayNotHasKey('url', $content);
        $this->assertSame([
            ['url' => "$base/feed/", 'title' => 'Example', 'sample' => 'A post'],
            ['url' => "$base/comments/feed/", 'title' => 'Example comments', 'sample' => 'Re: A post'],
        ], $content['choices']);
    }

    public function testFeedsRepeatingAnEarlierFeedAreDropped(): void
    {
        $base = 'https://93.184.215.14';
        $this->page("$base/", '<link rel="alternate" type="application/rss+xml" href="/feed/">'
            . '<link rel="alternate" type="application/atom+xml" href="/feed/atom/">'
            . '<link rel="alternate" type="application/rss+xml" href="/missing/">');
        $this->feed("$base/feed/", 'Site', 'Post', "$base/post");
        $this->feed("$base/feed/atom/", 'Site', 'Post', "$base/post");

        $content = $this->resolve("$base/");

        $this->assertSame("$base/feed/", $content['url']);
        $this->assertArrayNotHasKey('choices', $content);
    }

    public function testDirectFeedUrlIsReturnedAsIs(): void
    {
        $this->feed('https://93.184.215.14/rss.xml', 'Site', 'Post', 'https://93.184.215.14/post');

        $content = $this->resolve('https://93.184.215.14/rss.xml');

        $this->assertSame('https://93.184.215.14/rss.xml', $content['url']);
        $this->assertFalse($content['discovered']);
    }
}
