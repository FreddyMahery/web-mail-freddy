<?php

namespace Freddy\Webmail\Tests;

use Freddy\Webmail\Preferences;
use PHPUnit\Framework\TestCase;

final class PreferencesTest extends TestCase
{
    private string $directory;
    private Preferences $store;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/prefs-' . bin2hex(random_bytes(4));
        $this->store = new Preferences($this->directory . '/preferences.sqlite');
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->directory . '/*') ?: []);
        @rmdir($this->directory);
    }

    public function testDefaultsForUnknownAddress(): void
    {
        $this->assertSame(Preferences::DEFAULTS, $this->store->get('personne@demo.test'));
    }

    public function testSaveMergesAndIsCaseInsensitive(): void
    {
        $this->store->save('Alice@Demo.test', ['display_name' => '  Alice Martin ', 'theme' => 'vert']);
        $this->store->save('alice@demo.test', ['per_page' => '50', 'show_preview' => '0']);
        $prefs = $this->store->get('ALICE@demo.test');
        $this->assertSame('Alice Martin', $prefs['display_name']);
        $this->assertSame('vert', $prefs['theme']);
        $this->assertSame(50, $prefs['per_page']);
        $this->assertFalse($prefs['show_preview']);
        $this->assertSame(0600, fileperms($this->directory . '/preferences.sqlite') & 0777);
    }

    public function testSignatureIsNormalised(): void
    {
        $values = $this->store->save('bob@demo.test', ['signature' => "Bob\r\n<b>Équipe</b>\r\n\r\n"]);
        $this->assertSame("Bob\n<b>Équipe</b>", $values['signature']);
    }

    /** @dataProvider invalidChanges */
    public function testInvalidValuesAreRejected(array $changes): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->store->save('alice@demo.test', $changes);
    }

    public static function invalidChanges(): array
    {
        return [
            'injection d’en-tête' => [['display_name' => "Alice\r\nBcc: x@y.test"]],
            'chevrons' => [['display_name' => 'Alice <admin@demo.test>']],
            'nom trop long' => [['display_name' => str_repeat('a', 81)]],
            'signature trop longue' => [['signature' => str_repeat('a', 1001)]],
            'thème inconnu' => [['theme' => 'arc-en-ciel']],
            'pagination libre' => [['per_page' => '1000']],
        ];
    }

    public function testThemeCssContainsOnlyPaletteColours(): void
    {
        $css = Preferences::themeCss('framboise');
        $this->assertStringContainsString('--color-primary:#be123c', $css);
        $this->assertStringContainsString('--color-primary-rgb:190, 18, 60', $css);
        $this->assertStringNotContainsString('gradient', $css);
        $this->assertSame(Preferences::themeCss('indigo'), Preferences::themeCss('inconnu'));
    }
}
