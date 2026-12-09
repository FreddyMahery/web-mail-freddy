<?php

namespace Freddy\Webmail\Password;

/**
 * Pilote de changement de mot de passe du compte mail.
 *
 * Le webmail ne gère pas les comptes lui-même : chaque pilote délègue à
 * l'endroit où le serveur mail stocke réellement les mots de passe.
 */
interface PasswordChanger
{
    /** Le changement est-il possible avec cette configuration ? */
    public function isAvailable(): bool;

    /** Explication affichée quand le changement n'est pas disponible. */
    public function unavailableReason(): string;

    /**
     * Vérifie l'ancien mot de passe puis enregistre le nouveau.
     *
     * @throws PasswordChangeException message destiné à l'utilisateur
     */
    public function change(string $email, string $oldPassword, string $newPassword): void;
}
