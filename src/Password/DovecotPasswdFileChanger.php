<?php

namespace Freddy\Webmail\Password;

/**
 * Pilote pour un serveur Dovecot à utilisateurs virtuels (passdb passwd-file).
 *
 * Format d'une ligne : utilisateur:{SCHEMA}hachage:uid:gid:gecos:home:shell:extra
 * Le nouveau mot de passe est haché en SHA512-CRYPT (compatible `doveadm pw
 * -s SHA512-CRYPT`). L'écriture passe par un fichier temporaire renommé
 * (atomique) sous un verrou exclusif ; Dovecot relit le fichier modifié.
 */
class DovecotPasswdFileChanger implements PasswordChanger
{
    /**
     * @param string $path Fichier passwd-file de Dovecot (PASSWORD_PASSWDFILE_PATH).
     * @see https://doc.dovecot.org/configuration_manual/authentication/passwd_file/
     */
    public function __construct(private string $path)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function isAvailable(): bool
    {
        return $this->path !== '' && is_file($this->path) && is_readable($this->path)
            && is_writable(dirname($this->path));
    }

    /**
     * {@inheritDoc}
     */
    public function unavailableReason(): string
    {
        return 'Le fichier des comptes du serveur mail est inaccessible : changement de mot de passe indisponible.';
    }

    /**
     * {@inheritDoc}
     *
     * L'ancien mot de passe est vérifié, le nouveau haché en SHA512-CRYPT, puis le
     * fichier réécrit de façon atomique sous verrou.
     */
    public function change(string $email, string $oldPassword, string $newPassword): void
    {
        if (!$this->isAvailable()) {
            throw new PasswordChangeException($this->unavailableReason());
        }
        $lock = fopen($this->path . '.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new PasswordChangeException('Changement de mot de passe momentanément impossible.');
        }
        try {
            $lines = file($this->path, FILE_IGNORE_NEW_LINES);
            if ($lines === false) {
                throw new PasswordChangeException($this->unavailableReason());
            }
            $index = $this->findUser($lines, $email);
            if ($index === null) {
                throw new PasswordChangeException('Compte introuvable dans le fichier des comptes.');
            }
            $fields = explode(':', $lines[$index]);
            if (!self::verify($oldPassword, $fields[1] ?? '')) {
                throw new PasswordChangeException('Ancien mot de passe incorrect.');
            }
            $fields[1] = self::hash($newPassword);
            $lines[$index] = implode(':', $fields);
            $this->writeAtomically(implode("\n", $lines) . "\n");
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Hachage SHA512-CRYPT au format Dovecot. */
    public static function hash(string $password): string
    {
        $salt = substr(strtr(base64_encode(random_bytes(12)), '+', '.'), 0, 16);
        return '{SHA512-CRYPT}' . crypt($password, '$6$' . $salt . '$');
    }

    /** Vérifie un mot de passe contre un hachage {SHA512-CRYPT}, {BLF-CRYPT} ou {CRYPT}. */
    public static function verify(string $password, string $stored): bool
    {
        if (!preg_match('/^\{(SHA512-CRYPT|SHA256-CRYPT|BLF-CRYPT|CRYPT)\}(\$.+)$/', $stored, $match)) {
            return false;
        }
        $hash = $match[2];
        return hash_equals($hash, crypt($password, $hash));
    }

    /** Ligne de l'utilisateur : adresse complète, sinon partie locale. */
    private function findUser(array $lines, string $email): ?int
    {
        $email = strtolower($email);
        $local = strstr($email, '@', true) ?: $email;
        $fallback = null;
        foreach ($lines as $index => $line) {
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $user = strtolower(strstr($line, ':', true) ?: '');
            if ($user === $email) {
                return $index;
            }
            if ($user === $local && $fallback === null) {
                $fallback = $index;
            }
        }
        return $fallback;
    }

    private function writeAtomically(string $content): void
    {
        $temporary = tempnam(dirname($this->path), '.passwd-');
        if ($temporary === false) {
            throw new PasswordChangeException('Écriture du fichier des comptes impossible.');
        }
        $mode = fileperms($this->path) & 0777;
        if (
            file_put_contents($temporary, $content, LOCK_EX) !== strlen($content) || !chmod($temporary, $mode ?: 0600)
            || !rename($temporary, $this->path)
        ) {
            @unlink($temporary);
            throw new PasswordChangeException('Écriture du fichier des comptes impossible.');
        }
    }
}
