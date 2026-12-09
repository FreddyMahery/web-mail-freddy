<?php

declare(strict_types=1);

namespace Freddy\Webmail\Controllers;

use Freddy\Webmail\Preferences;

/**
 * Feuille de style de la couleur choisie, servie comme un fichier.
 *
 * Les variables de couleur étaient injectées dans un bloc <style> de chaque page ;
 * une CSP sans 'unsafe-inline' l'interdit. Elles sont désormais servies par
 * GET /theme/{nom}.css : le contenu ne dépend que du nom de thème (valeurs du
 * code, aucune donnée utilisateur), il est donc public et mis en cache.
 *
 * @see https://developer.mozilla.org/fr/docs/Web/HTTP/Headers/Content-Security-Policy/style-src style-src
 */
final class ThemeController
{
    /** Durée de cache navigateur : un jour (le nom de thème change l'URL). */
    private const MAX_AGE = 86400;

    /**
     * GET /theme/{name}.css : variables du thème et pastilles de la page Paramètres.
     *
     * @param string $name Clé de Preferences::THEMES ; inconnue → 404.
     */
    public function css(string $name): void
    {
        if (!isset(Preferences::THEMES[$name])) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=UTF-8');
            echo 'Thème inconnu';
            return;
        }
        header('Content-Type: text/css; charset=UTF-8');
        header('Cache-Control: public, max-age=' . self::MAX_AGE);
        echo Preferences::themeCss($name), "\n", self::swatches();
    }

    /**
     * Couleur de chaque pastille du choix de thème (remplace les attributs style).
     *
     * @return string Règles CSS, une par thème.
     */
    public static function swatches(): string
    {
        $rules = '';
        foreach (Preferences::THEMES as $key => $theme) {
            $rules .= ".theme-swatch-{$key}{background:{$theme['primary']}}\n";
        }
        return $rules;
    }
}
