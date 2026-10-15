<?php

namespace Freddy\Webmail\Tests;

use Freddy\Webmail\HtmlSanitizer;
use PHPUnit\Framework\TestCase;

final class HtmlSanitizerTest extends TestCase
{
    public function testActiveContentIsRemovedAndReadableTextRemains(): void
    {
        $html = '<p>Bonjour <strong>Bob</strong></p><script>alert(1)</script>'
            . '<img src="https://outside.test/pixel" onerror="alert(2)">'
            . '<a href="javascript:alert(3)" onclick="alert(4)">mauvais</a>'
            . '<a href="https://example.test/help" style="color:red">aide</a>';
        $output = HtmlSanitizer::clean($html);
        self::assertStringContainsString('<p>Bonjour <strong>Bob</strong></p>', $output);
        self::assertStringContainsString('>mauvais</a>', $output);
        self::assertStringContainsString('href="https://example.test/help"', $output);
        self::assertStringNotContainsString('alert(', $output);
        self::assertStringNotContainsString('<img', $output);
        self::assertStringNotContainsString('style=', $output);
    }

    public function testEncodedScriptUrlAndSvgAreRemoved(): void
    {
        $output = HtmlSanitizer::clean('<a href="&#106;avascript:alert(1)">lien</a><svg onload="alert(2)"><text>secret</text></svg>');
        self::assertStringNotContainsString('javascript:', $output);
        self::assertStringNotContainsString('alert(', $output);
        self::assertStringNotContainsString('secret', $output);
        self::assertStringContainsString('lien', $output);
    }
}
