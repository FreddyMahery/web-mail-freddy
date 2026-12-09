<?php

namespace Freddy\Webmail\Tests;

use Freddy\Webmail\Password\DovecotPasswdFileChanger;
use Freddy\Webmail\Password\NonePasswordChanger;
use Freddy\Webmail\Password\PasswordChangeException;
use PHPUnit\Framework\TestCase;

final class DovecotPasswdFileChangerTest extends TestCase
{
    private string $directory;
    private string $file;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/passwd-' . bin2hex(random_bytes(4));
        mkdir($this->directory, 0700);
        $this->file = $this->directory . '/users';
        file_put_contents($this->file, "# comptes de test\n"
            . 'alice@demo.test:' . DovecotPasswdFileChanger::hash('ancien-Mot-1') . "::::::\n"
            . 'bob@demo.test:' . DovecotPasswdFileChanger::hash('bob-Mot-de-passe-2') . ":5000:5000::/home/bob::\n");
        chmod($this->file, 0600);
    }

    protected function tearDown(): void
    {
        array_map('unlink', array_filter(glob($this->directory . '/{,.}*', GLOB_BRACE) ?: [], 'is_file'));
        @rmdir($this->directory);
    }

    public function testHashUsesDovecotSha512CryptFormat(): void
    {
        $hash = DovecotPasswdFileChanger::hash('secret');
        $this->assertMatchesRegularExpression('/^\{SHA512-CRYPT\}\$6\$[.\/A-Za-z0-9]{16}\$[.\/A-Za-z0-9]{86}$/', $hash);
        $this->assertTrue(DovecotPasswdFileChanger::verify('secret', $hash));
        $this->assertFalse(DovecotPasswdFileChanger::verify('Secret', $hash));
        $this->assertFalse(DovecotPasswdFileChanger::verify('secret', '{PLAIN}secret'));
    }

    public function testChangeRewritesOnlyTheUserLineAtomically(): void
    {
        $inode = fileinode($this->file);
        $bobLine = explode("\n", file_get_contents($this->file))[2];
        (new DovecotPasswdFileChanger($this->file))->change('alice@demo.test', 'ancien-Mot-1', 'Nouveau-Mot-2026');

        $lines = explode("\n", file_get_contents($this->file));
        $this->assertSame('# comptes de test', $lines[0]);
        $alice = explode(':', $lines[1]);
        $this->assertSame('alice@demo.test', $alice[0]);
        $this->assertTrue(DovecotPasswdFileChanger::verify('Nouveau-Mot-2026', $alice[1]));
        $this->assertSame(['', '', '', '', '', ''], array_slice($alice, 2));
        $this->assertSame($bobLine, $lines[2]);
        $this->assertNotSame($inode, fileinode($this->file), 'remplacement par renommage');
        $this->assertSame(0600, fileperms($this->file) & 0777);
        $this->assertSame([], glob($this->directory . '/.passwd-*'), 'aucun fichier temporaire restant');
    }

    public function testWrongOldPasswordLeavesFileUntouched(): void
    {
        $before = file_get_contents($this->file);
        try {
            (new DovecotPasswdFileChanger($this->file))->change('alice@demo.test', 'mauvais', 'Nouveau-Mot-2026');
            $this->fail('Exception attendue');
        } catch (PasswordChangeException $e) {
            $this->assertSame('Ancien mot de passe incorrect.', $e->getMessage());
        }
        $this->assertSame($before, file_get_contents($this->file));
    }

    public function testUnknownUserAndMissingFile(): void
    {
        $this->expectException(PasswordChangeException::class);
        (new DovecotPasswdFileChanger($this->file))->change('carol@demo.test', 'x', 'Nouveau-Mot-2026');
    }

    public function testDriversAvailability(): void
    {
        $this->assertTrue((new DovecotPasswdFileChanger($this->file))->isAvailable());
        $this->assertFalse((new DovecotPasswdFileChanger($this->directory . '/absent'))->isAvailable());
        $this->assertFalse((new NonePasswordChanger())->isAvailable());
    }
}
