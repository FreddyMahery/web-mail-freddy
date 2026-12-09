<?php

namespace Freddy\Webmail;

use InvalidArgumentException;
use PDO;

/**
 * Préférences par utilisateur, stockées dans SQLite hors de public/.
 *
 * Une ligne par adresse e-mail ; aucune donnée d'authentification n'y est
 * jamais écrite. Toutes les requêtes sont préparées.
 */
class Preferences
{
    /**
     * Palette proposée : couleurs unies, texte blanc au contraste AA vérifié
     * (principale ≥ 5:1, survol ≥ 7:1, barre latérale ≥ 9:1 sur blanc).
     */
    public const THEMES = [
        'indigo' => [
            'label' => 'Indigo',
            'primary' => '#4f46e5',
            'dark' => '#4338ca',
            'soft' => '#eef2ff',
            'sidebar' => '#312e81',
        ],
        'bleu' => [
            'label' => 'Bleu',
            'primary' => '#1d4ed8',
            'dark' => '#1e40af',
            'soft' => '#eff6ff',
            'sidebar' => '#1e3a8a',
        ],
        'sarcelle' => [
            'label' => 'Sarcelle',
            'primary' => '#0f766e',
            'dark' => '#115e59',
            'soft' => '#f0fdfa',
            'sidebar' => '#134e4a',
        ],
        'vert' => [
            'label' => 'Vert',
            'primary' => '#15803d',
            'dark' => '#166534',
            'soft' => '#f0fdf4',
            'sidebar' => '#14532d',
        ],
        'framboise' => [
            'label' => 'Framboise',
            'primary' => '#be123c',
            'dark' => '#9f1239',
            'soft' => '#fff1f2',
            'sidebar' => '#881337',
        ],
        'ardoise' => [
            'label' => 'Ardoise',
            'primary' => '#334155',
            'dark' => '#1e293b',
            'soft' => '#f1f5f9',
            'sidebar' => '#0f172a',
        ],
    ];

    public const PER_PAGE = [25, 50, 100];
    public const DISPLAY_NAME_MAX = 80;
    public const SIGNATURE_MAX = 1000;

    public const DEFAULTS = [
        'display_name' => '',
        'signature' => '',
        'theme' => 'indigo',
        'per_page' => 25,
        'show_preview' => true,
    ];

    private PDO $pdo;

    public function __construct(?string $path = null)
    {
        $path ??= dirname(__DIR__) . '/storage/preferences.sqlite';
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('Dossier des préférences indisponible');
        }
        $isNew = !is_file($path);
        $this->pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        if ($isNew) {
            @chmod($path, 0600);
        }
        $this->pdo->exec('PRAGMA busy_timeout = 3000');
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS preferences (
                email TEXT PRIMARY KEY,
                display_name TEXT NOT NULL DEFAULT \'\',
                signature TEXT NOT NULL DEFAULT \'\',
                theme TEXT NOT NULL DEFAULT \'indigo\',
                per_page INTEGER NOT NULL DEFAULT 25,
                show_preview INTEGER NOT NULL DEFAULT 1,
                updated_at TEXT NOT NULL
            )'
        );
    }

    /** Préférences de l'adresse, complétées par les valeurs par défaut. */
    public function get(string $email): array
    {
        $statement = $this->pdo->prepare(
            'SELECT display_name, signature, theme, per_page, show_preview
             FROM preferences WHERE email = :email'
        );
        $statement->execute(['email' => self::key($email)]);
        $row = $statement->fetch();
        if (!$row) {
            return self::DEFAULTS;
        }
        return [
            'display_name' => (string)$row['display_name'],
            'signature' => (string)$row['signature'],
            'theme' => isset(self::THEMES[$row['theme']]) ? $row['theme'] : self::DEFAULTS['theme'],
            'per_page' => in_array((int)$row['per_page'], self::PER_PAGE, true)
                ? (int)$row['per_page'] : self::DEFAULTS['per_page'],
            'show_preview' => (bool)$row['show_preview'],
        ];
    }

    /**
     * Valide puis enregistre les champs fournis (les autres sont conservés).
     *
     * @throws InvalidArgumentException si une valeur est refusée
     */
    public function save(string $email, array $changes): array
    {
        $values = array_merge($this->get($email), self::validate($changes));
        $statement = $this->pdo->prepare(
            'INSERT INTO preferences (email, display_name, signature, theme, per_page, show_preview, updated_at)
             VALUES (:email, :display_name, :signature, :theme, :per_page, :show_preview, :updated_at)
             ON CONFLICT(email) DO UPDATE SET
                display_name = excluded.display_name, signature = excluded.signature, theme = excluded.theme,
                per_page = excluded.per_page, show_preview = excluded.show_preview, updated_at = excluded.updated_at'
        );
        $statement->execute([
            'email' => self::key($email),
            'display_name' => $values['display_name'],
            'signature' => $values['signature'],
            'theme' => $values['theme'],
            'per_page' => $values['per_page'],
            'show_preview' => $values['show_preview'] ? 1 : 0,
            'updated_at' => gmdate('c'),
        ]);
        return $values;
    }

    /**
     * Normalise les champs connus ; ignore les autres.
     *
     * @throws InvalidArgumentException
     */
    public static function validate(array $changes): array
    {
        $clean = [];
        if (array_key_exists('display_name', $changes)) {
            $name = trim((string)$changes['display_name']);
            // Le nom part dans l'en-tête From : ni retour à la ligne ni caractère de contrôle.
            if (preg_match('/[\x00-\x1F\x7F<>"]/u', $name) || !mb_check_encoding($name, 'UTF-8')) {
                throw new InvalidArgumentException('Le nom affiché contient des caractères non autorisés.');
            }
            if (mb_strlen($name) > self::DISPLAY_NAME_MAX) {
                throw new InvalidArgumentException('Le nom affiché dépasse ' . self::DISPLAY_NAME_MAX . ' caractères.');
            }
            $clean['display_name'] = $name;
        }
        if (array_key_exists('signature', $changes)) {
            $signature = str_replace(["\r\n", "\r"], "\n", (string)$changes['signature']);
            $signature = rtrim($signature);
            if (!mb_check_encoding($signature, 'UTF-8') || preg_match('/[\x00-\x08\x0B-\x1F\x7F]/u', $signature)) {
                throw new InvalidArgumentException('La signature contient des caractères non autorisés.');
            }
            if (mb_strlen($signature) > self::SIGNATURE_MAX) {
                throw new InvalidArgumentException('La signature dépasse ' . self::SIGNATURE_MAX . ' caractères.');
            }
            $clean['signature'] = $signature;
        }
        if (array_key_exists('theme', $changes)) {
            if (!isset(self::THEMES[$changes['theme']])) {
                throw new InvalidArgumentException('Couleur de thème inconnue.');
            }
            $clean['theme'] = (string)$changes['theme'];
        }
        if (array_key_exists('per_page', $changes)) {
            $perPage = filter_var($changes['per_page'], FILTER_VALIDATE_INT);
            if (!in_array($perPage, self::PER_PAGE, true)) {
                throw new InvalidArgumentException('Nombre de messages par page non autorisé.');
            }
            $clean['per_page'] = $perPage;
        }
        if (array_key_exists('show_preview', $changes)) {
            $clean['show_preview'] = filter_var($changes['show_preview'], FILTER_VALIDATE_BOOLEAN);
        }
        return $clean;
    }

    /** Variables CSS du thème, à injecter après theme.css. */
    public static function themeCss(string $theme): string
    {
        $colors = self::THEMES[$theme] ?? self::THEMES[self::DEFAULTS['theme']];
        $rgb = implode(', ', array_map('hexdec', str_split(substr($colors['primary'], 1), 2)));
        $darkRgb = implode(', ', array_map('hexdec', str_split(substr($colors['dark'], 1), 2)));
        return ':root{'
            . "--color-primary:{$colors['primary']};--color-primary-dark:{$colors['dark']};"
            . "--color-primary-soft:{$colors['soft']};--color-primary-rgb:{$rgb};--color-sidebar:{$colors['sidebar']};"
            . "--bs-primary:{$colors['primary']};--bs-primary-rgb:{$rgb};--bs-link-color:{$colors['primary']};"
            . "--bs-link-color-rgb:{$rgb};--bs-link-hover-color:{$colors['dark']};"
            . "--bs-link-hover-color-rgb:{$darkRgb};}";
    }


    private static function key(string $email): string
    {
        return mb_strtolower(trim($email));
    }
}
