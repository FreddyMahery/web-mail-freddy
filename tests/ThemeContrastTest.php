<?php

namespace Freddy\Webmail\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Freddy\Webmail\Preferences;

/**
 * Chaque thème de couleur ne change que les accents : on vérifie que ses
 * couleurs gardent un contraste WCAG AA (4,5:1) avec le texte qui les accompagne.
 */
final class ThemeContrastTest extends TestCase
{
    private const AA = 4.5;

    /** @return array<string, array{string}> */
    public static function themes(): array
    {
        $cases = [];
        foreach (array_keys(Preferences::THEMES) as $key) {
            $cases[$key] = [$key];
        }
        return $cases;
    }

    #[DataProvider('themes')]
    public function testAccentsKeepAaContrast(string $key): void
    {
        $theme = Preferences::THEMES[$key];
        $pairs = [
            'texte blanc sur bouton' => ['#ffffff', $theme['primary']],
            'texte blanc au survol' => ['#ffffff', $theme['dark']],
            'texte blanc sur barre latérale' => ['#ffffff', $theme['sidebar']],
            'lien sur fond blanc' => [$theme['primary'], '#ffffff'],
            'lien sur fond de page' => [$theme['primary'], '#f5f6fa'],
            'dossier actif (texte foncé sur fond doux)' => [$theme['dark'], $theme['soft']],
        ];
        foreach ($pairs as $label => [$text, $background]) {
            $ratio = self::contrast($text, $background);
            self::assertGreaterThanOrEqual(self::AA, $ratio, sprintf('%s : %s, %.2f:1', $key, $label, $ratio));
        }
    }

    public function testThemeCssOnlyOverridesAccentVariables(): void
    {
        foreach (array_keys(Preferences::THEMES) as $key) {
            $css = Preferences::themeCss($key);
            self::assertStringNotContainsString('--color-text', $css);
            self::assertStringNotContainsString('--color-bg', $css);
            self::assertStringNotContainsString('--color-surface', $css);
            self::assertStringNotContainsString('gradient', $css);
        }
    }

    public static function contrast(string $a, string $b): float
    {
        $la = self::luminance($a);
        $lb = self::luminance($b);
        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    private static function luminance(string $hex): float
    {
        $channels = array_map(
            static function (string $pair): float {
                $c = hexdec($pair) / 255;
                return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
            },
            str_split(ltrim($hex, '#'), 2)
        );
        return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
    }
}
