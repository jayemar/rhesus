<?php

namespace Tests;

use DOMDocument;
use PHPUnit\Framework\TestCase;
use Rhesus_Settings;

final class SanitizeHookTest extends TestCase
{
    private function sanitize(string $html): string
    {
        $doc = new DOMDocument();
        $doc->loadHTML('<?xml encoding="UTF-8"><html><body>' . $html . '</body></html>', LIBXML_NOERROR);
        $allowed = ['p'];
        $disallowed = ['class'];
        [$out, $outAllowed, $outDisallowed] = (new Rhesus_Settings())
            ->hook_sanitize($doc, 'https://example.com/', $allowed, $disallowed, 1);
        $this->assertSame($allowed, $outAllowed);
        $this->assertSame($disallowed, $outDisallowed);
        return $out->saveHTML($out->getElementsByTagName('body')->item(0));
    }

    public function testMarksAParagraphWithABackground(): void
    {
        $html = $this->sanitize('<p class="has-white-color has-background wp-block-paragraph">Series note</p><p class="wp-block-paragraph">Body</p>');

        $this->assertStringContainsString('<p class="has-white-color has-background wp-block-paragraph" role="note">Series note', $html);
        $this->assertStringContainsString('<p class="wp-block-paragraph">Body', $html);
    }

    public function testMarksAGroupWithABackground(): void
    {
        $html = $this->sanitize('<div class="wp-block-group has-background"><p>Correction</p></div>');

        $this->assertStringContainsString('<div class="wp-block-group has-background" role="note">', $html);
    }

    public function testKeepsAnExistingRole(): void
    {
        $html = $this->sanitize('<p class="has-background" role="alert">x</p>');

        $this->assertStringContainsString('role="alert"', $html);
        $this->assertStringNotContainsString('role="note"', $html);
    }

    public function testLeavesOtherBackgroundsAlone(): void
    {
        // A button or a similarly named class isn't a box
        $html = $this->sanitize('<div class="wp-block-button has-background"><a class="has-background">Donate</a></div><p class="has-background-dim">x</p>');

        $this->assertStringNotContainsString('role=', $html);
    }
}
