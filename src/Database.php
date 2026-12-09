<?php

declare(strict_types=1);

namespace Freddy\Webmail;

use PDO;
use RuntimeException;

/**
 * Ouverture de la base SQLite locale du webmail (préférences, contacts).
 *
 * Le fichier est créé hors de public/ avec les droits 0600 ; aucune donnée
 * d'authentification n'y est écrite.
 *
 * @see https://www.php.net/manual/fr/ref.pdo-sqlite.php Pilote PDO SQLite
 * @see https://www.sqlite.org/pragma.html#pragma_busy_timeout PRAGMA busy_timeout
 */
final class Database
{
    /** Chemin par défaut, relatif à la racine du projet. */
    public const DEFAULT_PATH = 'storage/preferences.sqlite';

    /**
     * Ouvre la base SQLite, en créant son dossier (0700) et son fichier (0600) au besoin.
     *
     * @param string|null $path Fichier SQLite ; par défaut storage/preferences.sqlite.
     * @return PDO Connexion en mode exception, lignes en tableaux associatifs.
     * @throws RuntimeException si le dossier ne peut pas être créé
     * @throws \PDOException si la base est illisible
     */
    public static function open(?string $path = null): PDO
    {
        $path ??= dirname(__DIR__) . '/' . self::DEFAULT_PATH;
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Dossier de la base locale indisponible');
        }
        $isNew = !is_file($path);
        $pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        if ($isNew) {
            @chmod($path, 0600);
        }
        // Deux requêtes simultanées (onglets) attendent le verrou au lieu d'échouer.
        $pdo->exec('PRAGMA busy_timeout = 3000');
        return $pdo;
    }
}
