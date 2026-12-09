<?php

namespace Freddy\Webmail\Password;

/** Choisit le pilote d'après PASSWORD_DRIVER (none par défaut). */
final class PasswordChangerFactory
{
    /**
     * Pilote choisi par PASSWORD_DRIVER (« none » par défaut, ou « dovecot-passwdfile »).
     */
    public static function fromEnvironment(): PasswordChanger
    {
        return match (strtolower(trim((string)($_ENV['PASSWORD_DRIVER'] ?? 'none')))) {
            'dovecot-passwdfile' => new DovecotPasswdFileChanger((string)($_ENV['PASSWORD_PASSWDFILE_PATH'] ?? '')),
            default => new NonePasswordChanger(),
        };
    }
}
