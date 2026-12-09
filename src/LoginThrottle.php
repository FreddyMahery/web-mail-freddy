<?php

namespace Freddy\Webmail;

/** Shared file-backed throttle for IMAP login attempts from one client IP. */
final class LoginThrottle
{
    private const WINDOW = 900;
    private const LIMIT = 5;

    /**
     * Vrai si l'adresse IP a atteint la limite d'échecs sur la fenêtre en cours.
     *
     * @param string $ip Adresse du client.
     * @see https://cheatsheetseries.owasp.org/cheatsheets/Authentication_Cheat_Sheet.html#protect-against-automated-attacks
     */
    public static function blocked(string $ip): bool
    {
        return self::readUpdate($ip, false, false);
    }

    /**
     * Compte un échec de connexion (ou d'ancien mot de passe) pour l'adresse IP.
     *
     * @param string $ip Adresse du client.
     */
    public static function failure(string $ip): void
    {
        self::readUpdate($ip, true, false);
    }

    /**
     * Remet à zéro le compteur de l'adresse IP après une connexion réussie.
     *
     * @param string $ip Adresse du client.
     */
    public static function success(string $ip): void
    {
        self::readUpdate($ip, false, true);
    }

    private static function readUpdate(string $ip, bool $failed, bool $reset): bool
    {
        $directory = dirname(__DIR__) . '/cache/login';
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('Protection des connexions indisponible');
        }
        $path = $directory . '/' . hash('sha256', $ip);
        $file = fopen($path, 'c+');
        if (!$file || !flock($file, LOCK_EX)) {
            throw new \RuntimeException('Protection des connexions indisponible');
        }
        try {
            $record = json_decode(stream_get_contents($file), true) ?: [];
            $time = time();
            $start = (int)($record['start'] ?? $time);
            $count = (int)($record['count'] ?? 0);
            if ($time - $start >= self::WINDOW || $reset) {
                $start = $time;
                $count = 0;
            }
            $blocked = $count >= self::LIMIT;
            if ($failed && !$blocked) {
                $count++;
            }
            rewind($file);
            ftruncate($file, 0);
            fwrite($file, json_encode(['start' => $start, 'count' => $count]));
            fflush($file);
            chmod($path, 0600);
            return $blocked;
        } finally {
            flock($file, LOCK_UN);
            fclose($file);
        }
    }
}
