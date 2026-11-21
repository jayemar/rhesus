<?php

namespace Tests;

use PHPUnit\Framework\TestCase;
use Rhesus_Settings;
use ORM;

final class CreateCategoryTest extends TestCase
{
    private Rhesus_Settings $plugin;

    protected function setUp(): void
    {
        ORM::reset();
        $_REQUEST = [];
        $_SESSION = ['uid' => 42];
        $this->plugin = new Rhesus_Settings();
    }

    public function testRequiresLogin(): void
    {
        $_SESSION = [];
        $_REQUEST = ['title' => 'News'];

        [$status, $content] = $this->plugin->createCategory();

        $this->assertSame(1, $status);
        $this->assertSame('NOT_LOGGED_IN', $content['error']);
        $this->assertEmpty(ORM::$tables);
    }

    public function testRequiresATitle(): void
    {
        $_REQUEST = ['title' => '   '];

        [$status, $content] = $this->plugin->createCategory();

        $this->assertSame(1, $status);
        $this->assertSame('MISSING_TITLE', $content['error']);
        $this->assertEmpty(ORM::$tables);
    }

    public function testCreatesATopLevelCategory(): void
    {
        ORM::seed('ttrss_feed_categories', ['id' => 7, 'owner_uid' => 42, 'title' => 'Tech']);
        $_REQUEST = ['title' => '  News  '];

        [$status, $content] = $this->plugin->createCategory();

        $this->assertSame(0, $status);
        $this->assertSame(['id' => 8, 'title' => 'News', 'created' => true], $content);
        $row = ORM::$tables['ttrss_feed_categories'][1];
        $this->assertSame(42, $row->owner_uid);
        $this->assertNull($row->parent_cat);
        $this->assertSame('News', $row->title);
    }

    public function testReturnsTheExistingCategoryWithTheSameTitle(): void
    {
        ORM::seed('ttrss_feed_categories', ['id' => 7, 'owner_uid' => 42, 'title' => 'News']);
        $_REQUEST = ['title' => 'news'];

        [$status, $content] = $this->plugin->createCategory();

        $this->assertSame(0, $status);
        $this->assertSame(['id' => 7, 'title' => 'News', 'created' => false], $content);
        $this->assertCount(1, ORM::$tables['ttrss_feed_categories']);
    }

    public function testIgnoresOtherUsersCategories(): void
    {
        ORM::seed('ttrss_feed_categories', ['id' => 7, 'owner_uid' => 99, 'title' => 'News']);
        $_REQUEST = ['title' => 'News'];

        [$status, $content] = $this->plugin->createCategory();

        $this->assertSame(0, $status);
        $this->assertTrue($content['created']);
        $this->assertSame(8, $content['id']);
    }
}
