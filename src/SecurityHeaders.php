<?php

declare(strict_types=1);

namespace Freddy\Webmail;

/**
 * En-têtes HTTP de sécurité envoyés avec chaque réponse de l'application.
 *
 * Depuis la 1.4, toutes les ressources (Bootstrap, Font Awesome, Quill) sont
 * servies depuis public/assets et aucun script ni style n'est écrit dans les
 * pages : la CSP n'autorise donc que 'self', sans 'unsafe-inline',
 * 'unsafe-eval' ni nonce.
 *
 * @see https://cheatsheetseries.owasp.org/cheatsheets/HTTP_Headers_Cheat_Sheet.html En-têtes recommandés (OWASP)
 * @see https://cheatsheetseries.owasp.org/cheatsheets/Content_Security_Policy_Cheat_Sheet.html CSP (OWASP)
 * @see https://developer.mozilla.org/fr/docs/Web/HTTP/Headers/Content-Security-Policy Directives CSP (MDN)
 */
final class SecurityHeaders
{
    /**
     * Directives CSP, dans l'ordre d'envoi.
     *
     * - img-src accepte data: pour les images collées dans l'éditeur ;
     *   les images distantes des messages sont retirées par HtmlSanitizer.
     * - form-action et base-uri empêchent de détourner un formulaire ou les liens relatifs.
     * - frame-ancestors remplace X-Frame-Options (gardé pour les anciens navigateurs).
     *
     * @var array<string, string>
     */
    public const CSP = [
        'default-src' => "'self'",
        'script-src' => "'self'",
        'style-src' => "'self'",
        'img-src' => "'self' data:",
        'font-src' => "'self'",
        'connect-src' => "'self'",
        'object-src' => "'none'",
        'base-uri' => "'self'",
        'form-action' => "'self'",
        'frame-ancestors' => "'none'",
    ];

    /**
     * Fonctionnalités du navigateur dont le webmail n'a pas besoin, toutes refusées.
     *
     * @var list<string>
     * @see https://developer.mozilla.org/fr/docs/Web/HTTP/Headers/Permissions-Policy
     */
    public const DENIED_FEATURES = [
        'camera', 'microphone', 'geolocation', 'payment', 'usb', 'serial',
        'magnetometer', 'gyroscope', 'accelerometer', 'display-capture',
    ];

    /**
     * Valeur de l'en-tête Content-Security-Policy.
     */
    public static function contentSecurityPolicy(): string
    {
        $parts = [];
        foreach (self::CSP as $directive => $sources) {
            $parts[] = "{$directive} {$sources}";
        }
        return implode('; ', $parts);
    }

    /**
     * Tous les en-têtes, nom → valeur (HSTS seulement en production, derrière HTTPS).
     *
     * @param bool $production Vrai si APP_ENV=production.
     * @return array<string, string>
     */
    public static function all(bool $production): array
    {
        $headers = [
            'Content-Security-Policy' => self::contentSecurityPolicy(),
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            // Les liens ouverts depuis un message ne transmettent pas l'URL du webmail.
            'Referrer-Policy' => 'no-referrer',
            'Permissions-Policy' => implode(', ', array_map(static fn(string $f): string => "{$f}=()", self::DENIED_FEATURES)),
            'Cross-Origin-Opener-Policy' => 'same-origin',
            // Filtre XSS historique désactivé, comme le recommande l'OWASP : la CSP le remplace.
            'X-XSS-Protection' => '0',
        ];
        if ($production) {
            $headers['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
        }
        return $headers;
    }

    /**
     * Envoie les en-têtes (à appeler avant toute sortie).
     *
     * @param bool $production Vrai si APP_ENV=production.
     */
    public static function send(bool $production): void
    {
        foreach (self::all($production) as $name => $value) {
            header("{$name}: {$value}");
        }
    }
}
