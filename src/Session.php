<?php

namespace Freddy\Webmail;

/**
 * Gestionnaire de sessions
 */
class Session
{
    private static $started = false;

    /**
     * Démarrer la session
     */
    public static function start(): void
    {
        if (!self::$started && session_status() === PHP_SESSION_NONE) {
            $lifetime = max(300, (int)($_ENV['SESSION_LIFETIME'] ?? 3600));
            $secure = ($_ENV['SESSION_SECURE'] ?? 'false') === 'true' || ($_ENV['APP_ENV'] ?? '') === 'production';
            ini_set('session.use_strict_mode', '1');
            ini_set('session.gc_maxlifetime', (string)$lifetime);
            session_set_cookie_params([
                'lifetime' => 0, 'path' => '/', 'secure' => $secure,
                'httponly' => true, 'samesite' => 'Strict',
            ]);
            session_start();
            self::$started = true;
            if (isset($_SESSION['last_activity']) && time() - (int)$_SESSION['last_activity'] > $lifetime) {
                $_SESSION = [];
                session_regenerate_id(true);
            }
            $_SESSION['last_activity'] = time();

            // Régénérer l'ID de session périodiquement
            if (!isset($_SESSION['last_regeneration'])) {
                $_SESSION['last_regeneration'] = time();
            } elseif (time() - $_SESSION['last_regeneration'] > 300) {
                session_regenerate_id(true);
                $_SESSION['last_regeneration'] = time();
            }
        }
    }

    /**
     * Vérifier si l'utilisateur est authentifié
     */
    public static function isAuthenticated(): bool
    {
        return isset($_SESSION['user_authenticated']) && $_SESSION['user_authenticated'] === true;
    }

    /**
     * Authentifier un utilisateur
     */
    public static function authenticate(string $username): void
    {
        session_regenerate_id(true);
        $_SESSION['user_authenticated'] = true;
        $_SESSION['username'] = $username;
        $_SESSION['login_time'] = time();
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    /**
     * Déconnecter l'utilisateur
     */
    public static function logout(): void
    {
        $_SESSION = [];
        session_regenerate_id(true);
    }

    /**
     * Obtenir le nom d'utilisateur actuel
     */
    public static function getUsername(): ?string
    {
        return $_SESSION['username'] ?? null;
    }

    /**
     * Adresse d'expédition correspondant à un identifiant de connexion.
     * « nom@domaine » est gardé tel quel ; un identifiant court (« nom »,
     * accepté par Dovecot avec auth_username_format = %n) est complété par
     * MAIL_DEFAULT_DOMAIN. Retourne null si aucune adresse valide n'en sort.
     */
    public static function emailAddressFor(string $username): ?string
    {
        $username = trim($username);
        $domain = trim((string)($_ENV['MAIL_DEFAULT_DOMAIN'] ?? ''), " \t\n\r\0\x0B@");
        $address = str_contains($username, '@') ? $username : ($domain !== '' ? $username . '@' . $domain : '');
        return filter_var($address, FILTER_VALIDATE_EMAIL) ? $address : null;
    }

    /** Adresse d'expédition de l'utilisateur connecté. */
    public static function getEmailAddress(): ?string
    {
        $username = $_SESSION['imap_username'] ?? null;
        return is_string($username) ? self::emailAddressFor($username) : null;
    }

    /**
     * Stocker les informations de connexion IMAP
     */
    public static function setImapCredentials(string $username, string $password): void
    {
        $iv = random_bytes(12);
        $tag = '';
        $encrypted = openssl_encrypt($password, 'aes-256-gcm', self::credentialKey(), OPENSSL_RAW_DATA, $iv, $tag);
        if ($encrypted === false) {
            throw new \RuntimeException('Stockage des identifiants indisponible');
        }
        $_SESSION['imap_username'] = $username;
        $_SESSION['imap_credential'] = base64_encode($iv . $tag . $encrypted);
        unset($_SESSION['imap_password']);
    }

    /**
     * Identifiants IMAP de la session, déchiffrés (AES-256-GCM, clé storage/session.key).
     *
     * @return array{username: string, password: string}|null null sans session valide ou si le déchiffrement échoue.
     * @see https://www.php.net/manual/fr/function.openssl-decrypt.php openssl_decrypt()
     */
    public static function getImapCredentials(): ?array
    {
        if (!self::isAuthenticated() || !isset($_SESSION['imap_username'], $_SESSION['imap_credential'])) {
            return null;
        }
        $payload = base64_decode($_SESSION['imap_credential'], true);
        if ($payload === false || strlen($payload) < 29) {
            return null;
        }
        $password = openssl_decrypt(substr($payload, 28), 'aes-256-gcm', self::credentialKey(), OPENSSL_RAW_DATA, substr($payload, 0, 12), substr($payload, 12, 16));
        return $password === false ? null : ['username' => $_SESSION['imap_username'], 'password' => $password];
    }

    private static function credentialKey(): string
    {
        $directory = dirname(__DIR__) . '/storage';
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('Dossier de clés indisponible');
        }
        if ((fileperms($directory) & 0077) !== 0 && !@chmod($directory, 0700)) {
            throw new \RuntimeException('Permissions du dossier de clés insuffisantes');
        }
        $path = $directory . '/session.key';
        $created = @fopen($path, 'x');
        if ($created) {
            chmod($path, 0600);
            fwrite($created, random_bytes(32));
            fclose($created);
        }
        $key = @file_get_contents($path);
        if ($key === false || strlen($key) !== 32) {
            throw new \RuntimeException('Clé de session indisponible');
        }
        return $key;
    }

    /**
     * Générer un token CSRF
     */
    public static function generateCSRFToken(): string
    {
        if (!isset($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }

    /**
     * Vérifier le token CSRF
     */
    public static function verifyCSRFToken(string $token): bool
    {
        return isset($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token);
    }

    /**
     * Stocker un message flash
     */
    public static function setFlash(string $type, string $message): void
    {
        $_SESSION['flash'][$type][] = $message;
    }

    /**
     * Récupérer et supprimer les messages flash
     */
    public static function getFlash(string $type = null): array
    {
        if ($type) {
            $messages = $_SESSION['flash'][$type] ?? [];
            unset($_SESSION['flash'][$type]);
            return $messages;
        }

        $messages = $_SESSION['flash'] ?? [];
        unset($_SESSION['flash']);
        return $messages;
    }

    /**
     * Définir une valeur de session
     */
    public static function set(string $key, $value): void
    {
        $_SESSION[$key] = $value;
    }

    /**
     * Récupérer une valeur de session
     */
    public static function get(string $key, $default = null)
    {
        return $_SESSION[$key] ?? $default;
    }

    /**
     * Supprimer une valeur de session
     */
    public static function remove(string $key): void
    {
        unset($_SESSION[$key]);
    }

    /**
     * Vérifier si une clé existe en session
     */
    public static function has(string $key): bool
    {
        return isset($_SESSION[$key]);
    }
}
