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
            'apparence inconnue' => [['appearance' => 'fluo']],
            'pagination libre' => [['per_page' => '1000']],
        ];
    }

    public function testAppearanceIsSavedAndLightByDefault(): void
    {
        $this->assertSame('light', $this->store->get('alice@demo.test')['appearance']);
        $this->store->save('alice@demo.test', ['appearance' => 'dark']);
        $this->assertSame('dark', $this->store->get('alice@demo.test')['appearance']);
        $this->store->save('alice@demo.test', ['theme' => 'vert']);
        $this->assertSame('dark', $this->store->get('alice@demo.test')['appearance'], 'les autres champs sont conservés');
    }

    public function testConversationsAreOffByDefaultAndSaved(): void
    {
        $this->assertFalse($this->store->get('alice@demo.test')['conversations']);
        $this->store->save('alice@demo.test', ['conversations' => '1']);
        $this->assertTrue($this->store->get('alice@demo.test')['conversations']);
        $this->store->save('alice@demo.test', ['conversations' => '0', 'theme' => 'vert']);
        $this->assertFalse($this->store->get('alice@demo.test')['conversations']);
    }

    public function testDatabaseFromVersionOneIsMigrated(): void
    {
        // Base de la version 1.0 : pas de colonne appearance.
        $path = $this->directory . '/ancienne.sqlite';
        $pdo = new \PDO('sqlite:' . $path);
        $pdo->exec("CREATE TABLE preferences (email TEXT PRIMARY KEY, display_name TEXT NOT NULL DEFAULT '',
            signature TEXT NOT NULL DEFAULT '', theme TEXT NOT NULL DEFAULT 'indigo', per_page INTEGER NOT NULL DEFAULT 25,
            show_preview INTEGER NOT NULL DEFAULT 1, updated_at TEXT NOT NULL)");
        $pdo->exec("INSERT INTO preferences (email, theme, updated_at) VALUES ('bob@demo.test', 'bleu', '2026-10-17')");
        $pdo = null;

        $store = new Preferences($path);
        $prefs = $store->get('bob@demo.test');
        $this->assertSame('bleu', $prefs['theme']);
        $this->assertSame('light', $prefs['appearance']);
        $this->assertSame('auto', $store->save('bob@demo.test', ['appearance' => 'auto'])['appearance']);
        $this->assertFalse($prefs['conversations'], 'colonne conversations ajoutée en 1.3, désactivée');
        $this->assertTrue($store->save('bob@demo.test', ['conversations' => '1'])['conversations']);
    }

    public function testThemeCssContainsOnlyPaletteColours(): void
    {
        $css = Preferences::themeCss('framboise');
        $this->assertStringContainsString('--color-primary:#be123c', $css);
        $this->assertStringContainsString('--color-primary-rgb:190, 18, 60', $css);
        $this->assertStringNotContainsString('gradient', $css);
        $this->assertStringContainsString('--color-link:light-dark(#be123c, #fda4af)', $css);
        $this->assertSame(Preferences::themeCss('indigo'), Preferences::themeCss('inconnu'));
    }
}
