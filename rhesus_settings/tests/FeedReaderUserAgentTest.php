<?php

namespace Tests;

use PHPUnit\Framework\TestCase;
use Rhesus_Settings;

final class FeedReaderUserAgentTest extends TestCase
{
    private const NOW = 1_800_000_000;
    private const FORBIDDEN = 'Client error: `GET https://social.example/@x.rss` resulted in a `403 Forbidden` response: <!doctype html>';

    public function testRecognizesA403(): void
    {
        $this->assertTrue(Rhesus_Settings::isForbiddenError(self::FORBIDDEN));
        $this->assertFalse(Rhesus_Settings::isForbiddenError('cURL error 28: Connection timed out after 15000 milliseconds'));
        $this->assertFalse(Rhesus_Settings::isForbiddenError('Client error: `GET https://x/feed/14031` resulted in a `404 Not Found` response'));
        $this->assertFalse(Rhesus_Settings::isForbiddenError(null));
    }

    public function testTriesItAfterA403(): void
    {
        $this->assertTrue(Rhesus_Settings::useFeedReaderUserAgent(null, self::FORBIDDEN, self::NOW));
    }

    public function testLeavesHealthyAndOtherwiseFailingFeedsAlone(): void
    {
        $this->assertFalse(Rhesus_Settings::useFeedReaderUserAgent(null, '', self::NOW));
        $this->assertFalse(Rhesus_Settings::useFeedReaderUserAgent(null, 'cURL error 28: timed out', self::NOW));
    }

    public function testKeepsUsingItOnceItWorked(): void
    {
        $state = ['works' => true, 'checked_at' => self::NOW - 30 * 86400];
        $this->assertTrue(Rhesus_Settings::useFeedReaderUserAgent($state, '', self::NOW));
    }

    public function testWaitsAWeekBeforeRetryingAfterItDidntHelp(): void
    {
        $recent = ['works' => false, 'checked_at' => self::NOW - 6 * 86400];
        $old = ['works' => false, 'checked_at' => self::NOW - 8 * 86400];
        $this->assertFalse(Rhesus_Settings::useFeedReaderUserAgent($recent, self::FORBIDDEN, self::NOW));
        $this->assertTrue(Rhesus_Settings::useFeedReaderUserAgent($old, self::FORBIDDEN, self::NOW));
    }

    public function testFeedsWithALoginAreLeftToTtRss(): void
    {
        $plugin = new Rhesus_Settings();
        // Returns before touching the database (Db::pdo() throws in tests)
        $this->assertSame('', $plugin->hook_fetch_feed('', 'https://example.com/feed', 1, 5, 0, 'user', 'pass'));
        $this->assertSame('<rss/>', $plugin->hook_fetch_feed('<rss/>', 'https://example.com/feed', 1, 5, 0, '', ''));
    }
}
