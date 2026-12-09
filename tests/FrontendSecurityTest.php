<?php

declare(strict_types=1);

namespace Freddy\Webmail\Tests;

use Freddy\Webmail\SecurityHeaders;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Garde-fous de la CSP stricte : aucun CDN, script, style ou gestionnaire
 * intégré dans les modèles et scripts, et ressources locales intactes.
 *
 * Un modèle qui réintroduit un CDN ou un onclick fait échouer ce test : la page
 * serait cassée par la CSP en production, autant le savoir avant.
 *
 * @see https://cheatsheetseries.owasp.org/cheatsheets/Content_Security_Policy_Cheat_Sheet.html
 */
final class FrontendSecurityTest extends TestCase
{
    private const ROOT = __DIR__ . '/..';

    /** @return array<string, array{string}> */
    public static function templates(): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT . '/templates'));
        foreach ($iterator as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), '.twig')) {
                $files[substr($file->getPathname(), strlen(self::ROOT) + 1)] = [$file->getPathname()];
            }
        }
        ksort($files);
        return $files;
    }

    /** @return array<string, array{string}> */
    public static function scripts(): array
    {
        $files = [];
        foreach (glob(self::ROOT . '/public/js/*.js') ?: [] as $path) {
            $files[basename($path)] = [$path];
        }
        return $files;
    }

    #[DataProvider('templates')]
    public function testTemplateLoadsNothingFromAnotherSite(string $path): void
    {
        $html = (string)file_get_contents($path);
        preg_match_all('/<(?:script|link|img|iframe)\b[^>]*\b(?:src|href)\s*=\s*["\']?\s*(?:https?:)?\/\//i', $html, $matches);
        $this->assertSame([], $matches[0], 'ressource externe (CDN) : la servir depuis public/assets');
    }

    #[DataProvider('templates')]
    public function testTemplateHasNoInlineScriptStyleOrHandler(string $path): void
    {
        $html = (string)file_get_contents($path);
        // Un bloc de données JSON (type="application/json") n'est pas exécuté : il reste permis.
        preg_match_all('/<script\b(?![^>]*\bsrc=)(?![^>]*type="application\/json")[^>]*>/i', $html, $scripts);
        $this->assertSame([], $scripts[0], 'script intégré : le déplacer dans public/js');
        $this->assertDoesNotMatchRegularExpression('/<style\b/i', $html, 'bloc <style> : le déplacer dans public/css');
        $this->assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $html, 'attribut style : utiliser une classe');
        $this->assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=/i', $html, 'gestionnaire on… : utiliser data-action');
        $this->assertDoesNotMatchRegularExpression('/href\s*=\s*["\']\s*javascript:/i', $html);
    }

    #[DataProvider('scripts')]
    public function testScriptsDoNotGenerateInlineHandlersOrEval(string $path): void
    {
        $code = (string)file_get_contents($path);
        $this->assertDoesNotMatchRegularExpression('/[\s"\']on[a-z]+\s*=\s*["\\\\]/', $code, 'gestionnaire on… dans du HTML généré');
        $this->assertDoesNotMatchRegularExpression('/\beval\s*\(|new\s+Function\s*\(/', $code);
        $this->assertDoesNotMatchRegularExpression('/setAttribute\(\s*["\']style["\']/', $code, 'style posé par attribut : bloqué par la CSP');
    }

    public function testContentSecurityPolicyIsStrict(): void
    {
        $policy = SecurityHeaders::contentSecurityPolicy();
        $this->assertStringNotContainsString('unsafe-inline', $policy);
        $this->assertStringNotContainsString('unsafe-eval', $policy);
        $this->assertStringNotContainsString('http', $policy, 'aucune origine externe');
        $this->assertStringContainsString("script-src 'self'", $policy);
        $this->assertStringContainsString("object-src 'none'", $policy);
        $this->assertStringContainsString("frame-ancestors 'none'", $policy);
    }

    public function testSecurityHeadersAreComplete(): void
    {
        $headers = SecurityHeaders::all(false);
        $this->assertSame('nosniff', $headers['X-Content-Type-Options']);
        $this->assertSame('no-referrer', $headers['Referrer-Policy']);
        $this->assertStringContainsString('camera=()', $headers['Permissions-Policy']);
        $this->assertArrayNotHasKey('Strict-Transport-Security', $headers, 'HSTS seulement en production (HTTPS)');
        $this->assertArrayHasKey('Strict-Transport-Security', SecurityHeaders::all(true));
    }

    public function testLocalAssetsMatchTheLockFile(): void
    {
        $lock = json_decode((string)file_get_contents(self::ROOT . '/assets.lock.json'), true, 512, JSON_THROW_ON_ERROR);
        $checked = 0;
        foreach ($lock['packages'] as $package) {
            $this->assertMatchesRegularExpression('/^sha512-[A-Za-z0-9+\/]+={0,2}$/', $package['integrity']);
            foreach ($package['files'] as $file => $hash) {
                $path = self::ROOT . '/public/assets/' . $file;
                $this->assertFileExists($path);
                $actual = 'sha384-' . base64_encode(hash_file('sha384', $path, true));
                $this->assertSame($hash, $actual, "{$file} modifié depuis son installation");
                $checked++;
            }
        }
        $this->assertGreaterThan(10, $checked);
    }

    public function testEveryReferencedLocalAssetExists(): void
    {
        foreach (self::templates() as [$path]) {
            preg_match_all('#(?:src|href)="(/(?:assets|js|css)/[^"?]+|/favicon\.svg)#', (string)file_get_contents($path), $matches);
            foreach ($matches[1] as $asset) {
                $this->assertFileExists(self::ROOT . '/public' . $asset, basename($path) . ' référence ' . $asset);
            }
        }
    }

    /**
     * Chaque page complète déclare l'icône locale : sans elle, le navigateur
     * demande /favicon.ico et journalise une erreur 404 à chaque visite.
     */
    public function testEveryPageDeclaresTheLocalFavicon(): void
    {
        foreach (self::templates() as [$path]) {
            $html = (string)file_get_contents($path);
            if (str_contains($html, '<head>')) {
                $this->assertStringContainsString('<link rel="icon" href="/favicon.svg"', $html, basename($path));
            }
        }
        $this->assertStringStartsWith('<svg', (string)file_get_contents(self::ROOT . '/public/favicon.svg'));
    }
}
