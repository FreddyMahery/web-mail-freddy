<?php

namespace Freddy\Webmail\Tests;

use Freddy\Webmail\Password\PasswordPolicy;
use PHPUnit\Framework\TestCase;

final class PasswordPolicyTest extends TestCase
{
    public function testStrongPasswordIsAccepted(): void
    {
        $this->assertSame([], PasswordPolicy::check('Vert-Sapin-2026', 'Vert-Sapin-2026', 'ancien', 'alice@demo.test'));
    }

    /** @dataProvider weakPasswords */
    public function testWeakPasswordsAreRejected(string $new, string $confirm, string $old, string $expected): void
    {
        $errors = implode(' ', PasswordPolicy::check($new, $confirm, $old, 'alice@demo.test'));
        $this->assertStringContainsString($expected, $errors);
    }

    public static function weakPasswords(): array
    {
        return [
            'trop court' => ['Ab1!', 'Ab1!', 'x', 'au moins 10'],
            'confirmation différente' => ['Vert-Sapin-2026', 'Vert-Sapin-2027', 'x', 'confirmation'],
            'une seule classe' => ['abcdefghijkl', 'abcdefghijkl', 'x', 'trois types'],
            'identique à l’ancien' => ['Vert-Sapin-2026', 'Vert-Sapin-2026', 'Vert-Sapin-2026', 'différent'],
            'contient l’identifiant' => ['Alice-2026-Ok', 'Alice-2026-Ok', 'x', 'identifiant'],
            'deux-points' => ['Vert:Sapin-2026', 'Vert:Sapin-2026', 'x', '« : »'],
        ];
    }
}
