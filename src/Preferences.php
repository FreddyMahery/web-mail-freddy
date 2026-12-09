<?php

declare(strict_types=1);

namespace Freddy\Webmail;

use InvalidArgumentException;
use PDO;

/**
 * Préférences par utilisateur, stockées dans SQLite hors de public/.
 *
 * Une ligne par adresse e-mail ; aucune donnée d'authentification n'y est
 * jamais écrite. Toutes les requêtes sont préparées.
 *
 * @see https://www.php.net/manual/fr/book.pdo.php PDO
 * @see https://www.sqlite.org/lang_upsert.html UPSERT SQLite
 */
class Preferences
{
    /**
     * Palette proposée : couleurs unies, contrastes WCAG AA vérifiés par ThemeContrastTest.
     *
     * - primary, dark, sidebar : fonds sous un texte blanc (bouton, survol, barre) ;
     * - soft : fond léger de l'élément actif en apparence claire ;
     * - accent_dark, soft_dark : lien et fond de l'élément actif en apparence sombre.
     *
     * @var array<string, array{label: string, primary: string, dark: string, soft: string,
     *     sidebar: string, accent_dark: string, soft_dark: string}>
     * @see https://www.w3.org/TR/WCAG22/#contrast-minimum WCAG 2.2, critère 1.4.3
     */
    public const THEMES = [
        'indigo' => [
            'label' => 'Indigo',
            'primary' => '#4f46e5',
            'dark' => '#4338ca',
            'soft' => '#eef2ff',
            'sidebar' => '#312e81',
            'accent_dark' => '#a5b4fc',
            'soft_dark' => '#2d326e',
        ],
        'bleu' => [
            'label' => 'Bleu',
            'primary' => '#1d4ed8',
            'dark' => '#1e40af',
            'soft' => '#eff6ff',
            'sidebar' => '#1e3a8a',
            'accent_dark' => '#93c5fd',
            'soft_dark' => '#1e346a',
        ],
        'sarcelle' => [
            'label' => 'Sarcelle',
            'primary' => '#0f766e',
            'dark' => '#115e59',
            'soft' => '#f0fdfa',
            'sidebar' => '#134e4a',
            'accent_dark' => '#5eead4',
            'soft_dark' => '#1a404a',
        ],
        'vert' => [
            'label' => 'Vert',
            'primary' => '#15803d',
            'dark' => '#166534',
            'soft' => '#f0fdf4',
            'sidebar' => '#14532d',
            'accent_dark' => '#86efac',
            'soft_dark' => '#1b433c',
        ],
        'framboise' => [
            'label' => 'Framboise',
            'primary' => '#be123c',
            'dark' => '#9f1239',
            'soft' => '#fff1f2',
            'sidebar' => '#881337',
            'accent_dark' => '#fda4af',
            'soft_dark' => '#4e223b',
        ],
        'ardoise' => [
            'label' => 'Ardoise',
            'primary' => '#334155',
            'dark' => '#1e293b',
            'soft' => '#f1f5f9',
            'sidebar' => '#0f172a',
            'accent_dark' => '#cbd5e1',
            'soft_dark' => '#243043',
        ],
    ];

    /**
     * Apparences proposées : la valeur est posée telle quelle sur <html data-theme>.
     *
     * « auto » suit le réglage du système grâce à color-scheme et light-dark().
     *
     * @var array<string, string>
     * @see https://developer.mozilla.org/fr/docs/Web/CSS/color-scheme color-scheme (MDN)
     */
    public const APPEARANCES = [
        'light' => 'Clair',
        'dark' => 'Sombre',
        'auto' => 'Automatique',
    ];

    /** @var list<int> Tailles de page autorisées pour la liste des messages. */
    public const PER_PAGE = [25, 50, 100];
    public const DISPLAY_NAME_MAX = 80;
    public const SIGNATURE_MAX = 1000;

    /** @var array{display_name: string, signature: string, theme: string, appearance: string, per_page: int, show_preview: bool} */
    public const DEFAULTS = [
        'display_name' => '',
        'signature' => '',
        'theme' => 'indigo',
        'appearance' => 'light',
        'per_page' => 25,
        'show_preview' => true,
    ];

    /** Connexion SQLite, ouverte une fois par requête HTTP. */
    private PDO $pdo;

    /**
     * Ouvre (ou crée en 0600) la base des préférences et met son schéma à jour.
     *
     * @param string|null $path Fichier SQLite ; par défaut storage/preferences.sqlite.
     * @throws \RuntimeException si le dossier ne peut pas être créé
     * @throws \PDOException si la base est illisible
     */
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
                appearance TEXT NOT NULL DEFAULT \'light\',
                updated_at TEXT NOT NULL
            )'
        );
        $this->addColumnIfMissing('appearance', "TEXT NOT NULL DEFAULT 'light'");
    }

    /**
     * Ajoute une colonne aux bases créées par une version précédente.
     *
     * SQLite n'a pas de « ADD COLUMN IF NOT EXISTS » : on lit d'abord le schéma.
     *
     * @param string $column     Nom de colonne (constante du code, jamais une saisie).
     * @param string $definition Type et valeur par défaut SQL.
     * @see https://www.sqlite.org/pragma.html#pragma_table_info PRAGMA table_info
     * @see https://www.sqlite.org/lang_altertable.html ALTER TABLE
     */
    private function addColumnIfMissing(string $column, string $definition): void
    {
        $columns = $this->pdo->query('PRAGMA table_info(preferences)')->fetchAll(PDO::FETCH_COLUMN, 1);
        if (!in_array($column, $columns, true)) {
            $this->pdo->exec("ALTER TABLE preferences ADD COLUMN {$column} {$definition}");
        }
    }

    /**
     * Préférences de l'adresse, complétées par les valeurs par défaut.
     *
     * Une valeur devenue invalide (thème retiré, par exemple) est remplacée par le défaut.
     *
     * @param string $email Adresse de l'utilisateur connecté (insensible à la casse).
     * @return array{display_name: string, signature: string, theme: string, appearance: string, per_page: int, show_preview: bool}
     */
    public function get(string $email): array
    {
        $statement = $this->pdo->prepare(
            'SELECT display_name, signature, theme, appearance, per_page, show_preview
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
            'appearance' => isset(self::APPEARANCES[$row['appearance']])
                ? $row['appearance'] : self::DEFAULTS['appearance'],
            'per_page' => in_array((int)$row['per_page'], self::PER_PAGE, true)
                ? (int)$row['per_page'] : self::DEFAULTS['per_page'],
            'show_preview' => (bool)$row['show_preview'],
        ];
    }

    /**
     * Valide puis enregistre les champs fournis (les autres sont conservés).
     *
     * @param string               $email   Adresse de l'utilisateur connecté.
     * @param array<string, mixed> $changes Champs reçus du formulaire.
     * @return array{display_name: string, signature: string, theme: string, appearance: string, per_page: int, show_preview: bool}
     * @throws InvalidArgumentException si une valeur est refusée
     */
    public function save(string $email, array $changes): array
    {
        $values = array_merge($this->get($email), self::validate($changes));
        $statement = $this->pdo->prepare(
            'INSERT INTO preferences
                (email, display_name, signature, theme, appearance, per_page, show_preview, updated_at)
             VALUES (:email, :display_name, :signature, :theme, :appearance, :per_page, :show_preview, :updated_at)
             ON CONFLICT(email) DO UPDATE SET
                display_name = excluded.display_name, signature = excluded.signature, theme = excluded.theme,
                appearance = excluded.appearance, per_page = excluded.per_page, show_preview = excluded.show_preview, updated_at = excluded.updated_at'
        );
        $statement->execute([
            'email' => self::key($email),
            'display_name' => $values['display_name'],
            'signature' => $values['signature'],
            'theme' => $values['theme'],
            'appearance' => $values['appearance'],
            'per_page' => $values['per_page'],
            'show_preview' => $values['show_preview'] ? 1 : 0,
            'updated_at' => gmdate('c'),
        ]);
        return $values;
    }

    /**
     * Normalise les champs connus ; ignore les autres.
     *
     * @param array<string, mixed> $changes Champs reçus du formulaire.
     * @return array<string, string|int|bool> Champs validés, prêts à enregistrer.
     * @throws InvalidArgumentException si une valeur est refusée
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
        if (array_key_exists('appearance', $changes)) {
            if (!isset(self::APPEARANCES[$changes['appearance']])) {
                throw new InvalidArgumentException('Apparence inconnue.');
            }
            $clean['appearance'] = (string)$changes['appearance'];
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

    /**
     * Variables CSS de la couleur choisie, à injecter après theme.css.
     *
     * Les valeurs claires sont toujours écrites ; un bloc @supports y ajoute les
     * paires light-dark() pour l'apparence sombre. Un navigateur qui ignore
     * light-dark() garde ainsi un thème clair complet.
     *
     * @param string $theme Clé de self::THEMES ; une clé inconnue donne le thème par défaut.
     * @return string Règles CSS sans dégradé ni saisie utilisateur (valeurs du code).
     * @see https://developer.mozilla.org/fr/docs/Web/CSS/color_value/light-dark light-dark() (MDN)
     */
    public static function themeCss(string $theme): string
    {
        $colors = self::THEMES[$theme] ?? self::THEMES[self::DEFAULTS['theme']];
        $rgb = self::rgb($colors['primary']);
        $light = [
            '--color-primary' => $colors['primary'],
            '--color-primary-dark' => $colors['dark'],
            '--color-primary-soft' => $colors['soft'],
            '--color-primary-rgb' => $rgb,
            '--color-sidebar' => $colors['sidebar'],
            '--color-link' => $colors['primary'],
            '--color-accent-text' => $colors['dark'],
            '--bs-primary' => $colors['primary'],
            '--bs-primary-rgb' => $rgb,
            '--bs-link-color' => $colors['primary'],
            '--bs-link-color-rgb' => $rgb,
            '--bs-link-hover-color' => $colors['dark'],
            '--bs-link-hover-color-rgb' => self::rgb($colors['dark']),
        ];
        $adaptive = [
            '--color-primary-soft' => [$colors['soft'], $colors['soft_dark']],
            '--color-link' => [$colors['primary'], $colors['accent_dark']],
            '--color-accent-text' => [$colors['dark'], $colors['accent_dark']],
            '--bs-link-color' => [$colors['primary'], $colors['accent_dark']],
            '--bs-link-hover-color' => [$colors['dark'], $colors['accent_dark']],
        ];
        $adaptiveCss = '';
        foreach ($adaptive as $name => [$lightValue, $darkValue]) {
            $adaptiveCss .= "{$name}:light-dark({$lightValue}, {$darkValue});";
        }
        return ':root{' . self::declarations($light) . '}'
            . '@supports (color: light-dark(#000, #fff)){:root{' . $adaptiveCss . '}}';
    }

    /**
     * Composantes « r, g, b » d'une couleur #rrggbb, pour les rgba() du CSS.
     *
     * @param string $hex Couleur au format #rrggbb.
     */
    private static function rgb(string $hex): string
    {
        return implode(', ', array_map('hexdec', str_split(substr($hex, 1), 2)));
    }

    /**
     * Sérialise des propriétés CSS « nom:valeur; ».
     *
     * @param array<string, string> $properties
     */
    private static function declarations(array $properties): string
    {
        $css = '';
        foreach ($properties as $name => $value) {
            $css .= "{$name}:{$value};";
        }
        return $css;
    }

    /**
     * Clé de stockage : adresse sans espaces, en minuscules.
     *
     * @param string $email Adresse saisie ou issue de la session.
     */
    private static function key(string $email): string
    {
        return mb_strtolower(trim($email));
    }
}
