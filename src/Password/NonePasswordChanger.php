<?php

namespace Freddy\Webmail\Password;

/**
 * Pilote par défaut : aucun changement depuis le webmail.
 *
 * Cas des comptes système (Dovecot + PAM) : seul l'administrateur du
 * serveur peut modifier le mot de passe, le webmail n'a pas ces droits.
 */
class NonePasswordChanger implements PasswordChanger
{
    /**
     * {@inheritDoc}
     */
    public function isAvailable(): bool
    {
        return false;
    }

    /**
     * {@inheritDoc}
     */
    public function unavailableReason(): string
    {
        return 'Le mot de passe de votre boîte est géré par le serveur mail. '
            . 'Pour le modifier, adressez-vous à l\'administrateur du serveur.';
    }

    /**
     * {@inheritDoc}
     */
    public function change(string $email, string $oldPassword, string $newPassword): void
    {
        throw new PasswordChangeException($this->unavailableReason());
    }
}
