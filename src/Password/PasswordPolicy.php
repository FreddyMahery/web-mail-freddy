<?php

namespace Freddy\Webmail\Password;

/** Règles minimales de robustesse d'un nouveau mot de passe. */
final class PasswordPolicy
{
    public const MIN_LENGTH = 10;
    public const MAX_LENGTH = 128;

    /**
     * @return string[] erreurs à afficher ; vide si le mot de passe est accepté
     */
    public static function check(string $new, string $confirmation, string $old, string $email): array
    {
        $errors = [];
        $length = mb_strlen($new, 'UTF-8');
        if ($new !== $confirmation) {
            $errors[] = 'La confirmation ne correspond pas au nouveau mot de passe.';
        }
        if ($length < self::MIN_LENGTH) {
            $errors[] = 'Le mot de passe doit contenir au moins ' . self::MIN_LENGTH . ' caractères.';
        }
        if ($length > self::MAX_LENGTH) {
            $errors[] = 'Le mot de passe ne doit pas dépasser ' . self::MAX_LENGTH . ' caractères.';
        }
        if (!mb_check_encoding($new, 'UTF-8') || preg_match('/[\x00-\x1F\x7F:]/', $new)) {
            // « : » sépare les champs d'un fichier passwd-file.
            $errors[] = 'Le mot de passe contient un caractère non autorisé (contrôle ou « : »).';
        }
        $classes = (int)preg_match('/[a-z]/', $new) + (int)preg_match('/[A-Z]/', $new)
            + (int)preg_match('/\d/', $new) + (int)preg_match('/[^a-zA-Z\d]/', $new);
        if ($classes < 3) {
            $errors[] = 'Utilisez au moins trois types de caractères : minuscules, majuscules, chiffres, symboles.';
        }
        if ($new !== '' && $new === $old) {
            $errors[] = 'Le nouveau mot de passe doit être différent de l\'ancien.';
        }
        $local = strtolower(strstr($email, '@', true) ?: $email);
        if (strlen($local) >= 3 && str_contains(strtolower($new), $local)) {
            $errors[] = 'Le mot de passe ne doit pas contenir votre identifiant.';
        }
        return $errors;
    }
}
