<?php

declare(strict_types=1);

namespace Freddy\Webmail\Tests;

use Freddy\Webmail\Preferences;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Contraste WCAG AA (4,5:1) des couleurs du webmail, en apparence claire et sombre.
 *
 * - accents : les 6 thèmes de Preferences::THEMES ;
 * - palette de base : les paires light-dark() de public/css/theme.css, lues dans le fichier
 *   pour que le test suive toute modification de la feuille de style.
 *
 * @see https://www.w3.org/TR/WCAG22/#dfn-contrast-ratio Calcul du rapport de contraste
 */
final class ThemeContrastTest extends TestCase
{
    /** Rapport minimal pour du texte normal (critère 1.4.3). */
    private const AA = 4.5;

    /** Surfaces sombres de theme.css sur lesquelles un accent peut s'afficher. */
    private const DARK_SURFACES = ['#1e293b', '#0f172a', '#172033'];

    /**
     * Un cas par thème de couleur.
     *
     * @return array<string, array{string}>
     */
    public static function themes(): array
    {
        $cases = [];
        foreach (array_keys(Preferences::THEMES) as $key) {
            $cases[$key] = [$key];
        }
        return $cases;
    }

    #[DataProvider('themes')]
    public function testAccentsKeepAaContrastInLightAppearance(string $key): void
    {
        $theme = Preferences::THEMES[$key];
        self::assertPairs($key, [
            'texte blanc sur bouton' => ['#ffffff', $theme['primary']],
            'texte blanc au survol' => ['#ffffff', $theme['dark']],
            'texte blanc sur barre latérale' => ['#ffffff', $theme['sidebar']],
            'lien sur fond blanc' => [$theme['primary'], '#ffffff'],
            'lien sur fond de page' => [$theme['primary'], '#f5f6fa'],
            'dossier actif (texte foncé sur fond doux)' => [$theme['dark'], $theme['soft']],
        ]);
    }

    #[DataProvider('themes')]
    public function testAccentsKeepAaContrastInDarkAppearance(string $key): void
    {
        $theme = Preferences::THEMES[$key];
        $pairs = [
            'dossier actif (accent sur fond doux sombre)' => [$theme['accent_dark'], $theme['soft_dark']],
            'texte sur fond doux sombre' => ['#e2e8f0', $theme['soft_dark']],
            // Les boutons gardent la couleur principale et le texte blanc dans les deux apparences.
            'texte blanc sur bouton' => ['#ffffff', $theme['primary']],
        ];
        foreach (self::DARK_SURFACES as $surface) {
            $pairs['lien sur ' . $surface] = [$theme['accent_dark'], $surface];
        }
        self::assertPairs($key, $pairs);
    }

    public function testBasePaletteKeepsAaContrastInBothAppearances(): void
    {
        $palette = self::lightDarkPairs();
        $readable = [
            ['--color-text', '--color-surface'], ['--color-text', '--color-bg'], ['--color-text', '--color-surface-alt'],
            ['--color-text-secondary', '--color-surface'], ['--color-text-secondary', '--color-surface-alt'],
            ['--color-text-muted', '--color-surface'], ['--color-text-muted', '--color-bg'],
            ['--color-danger-strong', '--color-surface'],
            ['--color-success-text', '--color-success-soft'], ['--color-danger-text', '--color-danger-soft'],
            ['--color-warning-text', '--color-warning-soft'], ['--color-info-text', '--color-info-soft'],
        ];
        foreach (['clair' => 0, 'sombre' => 1] as $appearance => $index) {
            $pairs = [];
            foreach ($readable as [$text, $background]) {
                $pairs["{$text} sur {$background}"] = [$palette[$text][$index], $palette[$background][$index]];
            }
            self::assertPairs($appearance, $pairs);
        }
    }

    public function testThemeCssOnlyOverridesAccentVariables(): void
    {
        foreach (array_keys(Preferences::THEMES) as $key) {
            $css = Preferences::themeCss($key);
            self::assertStringNotContainsString('--color-text:', $css);
            self::assertStringNotContainsString('--color-bg', $css);
            self::assertStringNotContainsString('--color-surface', $css);
            self::assertStringNotContainsString('gradient', $css);
            self::assertStringContainsString('@supports (color: light-dark(#000, #fff))', $css);
        }
    }

    /**
     * Rapport de contraste WCAG entre deux couleurs #rrggbb.
     *
     * @return float Valeur entre 1 et 21.
     */
    public static function contrast(string $a, string $b): float
    {
        $la = self::luminance($a);
        $lb = self::luminance($b);
        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    /**
     * Vérifie chaque paire « texte, fond » et nomme celle qui échoue.
     *
     * @param array<string, array{string, string}> $pairs
     */
    private static function assertPairs(string $context, array $pairs): void
    {
        foreach ($pairs as $label => [$text, $background]) {
            $ratio = self::contrast($text, $background);
            self::assertGreaterThanOrEqual(self::AA, $ratio, sprintf('%s : %s, %.2f:1', $context, $label, $ratio));
        }
    }

    /**
     * Paires « --variable: light-dark(#clair, #sombre) » déclarées dans theme.css.
     *
     * @return array<string, array{string, string}>
     */
    private static function lightDarkPairs(): array
    {
        $css = (string)file_get_contents(dirname(__DIR__) . '/public/css/theme.css');
        preg_match_all('/(--[a-z-]+):\s*light-dark\((#[0-9a-f]{6}),\s*(#[0-9a-f]{6})\)/i', $css, $matches, PREG_SET_ORDER);
        $pairs = [];
        foreach ($matches as [, $name, $light, $dark]) {
            $pairs[$name] = [$light, $dark];
        }
        self::assertArrayHasKey('--color-surface', $pairs, 'theme.css doit déclarer ses paires light-dark().');
        return $pairs;
    }

    /**
     * Luminance relative d'une couleur sRGB.
     *
     * @see https://www.w3.org/TR/WCAG22/#dfn-relative-luminance
     */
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
