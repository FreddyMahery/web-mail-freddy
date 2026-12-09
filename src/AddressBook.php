<?php

declare(strict_types=1);

namespace Freddy\Webmail;

use InvalidArgumentException;
use PDO;

/**
 * Carnet d'adresses personnel, stocké dans la base SQLite locale.
 *
 * Chaque contact appartient à une adresse (le compte connecté) : toutes les
 * requêtes filtrent sur ce propriétaire, préparées par PDO. Une adresse n'est
 * présente qu'une fois par carnet (contrainte UNIQUE).
 *
 * @see https://www.php.net/manual/fr/pdo.prepared-statements.php Requêtes préparées
 * @see https://www.sqlite.org/lang_createindex.html Index et contrainte UNIQUE
 */
final class AddressBook
{
    /** Longueur maximale d'un nom affiché. */
    public const NAME_MAX = 100;

    /** Longueur maximale d'une adresse (RFC 5321, section 4.5.3.1.3). */
    public const EMAIL_MAX = 254;

    /** Longueur maximale des notes libres. */
    public const NOTES_MAX = 1000;

    /** Nombre maximal de contacts par carnet, pour borner la base et les listes. */
    public const MAX_CONTACTS = 2000;

    /** Nombre de suggestions renvoyées à la saisie automatique. */
    public const SUGGESTIONS = 8;

    /** Connexion SQLite partagée avec les préférences. */
    private PDO $pdo;

    /**
     * Ouvre la base locale et crée la table des contacts si besoin.
     *
     * @param PDO|null $pdo Connexion existante (tests) ; sinon Database::open().
     */
    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::open();
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS contacts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                owner TEXT NOT NULL,
                name TEXT NOT NULL DEFAULT \'\',
                email TEXT NOT NULL,
                notes TEXT NOT NULL DEFAULT \'\',
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                UNIQUE (owner, email)
            )'
        );
    }

    /**
     * Contacts du carnet, triés par nom puis adresse, filtrés par une recherche facultative.
     *
     * @param string $owner Adresse du compte connecté.
     * @param string $query Texte cherché dans le nom, l'adresse et les notes.
     * @return list<array{id: int, name: string, email: string, notes: string}>
     */
    public function all(string $owner, string $query = ''): array
    {
        $statement = $this->pdo->prepare(
            "SELECT id, name, email, notes FROM contacts
             WHERE owner = :owner AND (:query = '' OR name LIKE :like ESCAPE '\\'
                   OR email LIKE :like ESCAPE '\\' OR notes LIKE :like ESCAPE '\\')
             ORDER BY CASE WHEN name = '' THEN email ELSE name END COLLATE NOCASE, email"
        );
        $query = trim($query);
        $statement->execute(['owner' => self::key($owner), 'query' => $query, 'like' => '%' . self::escapeLike($query) . '%']);
        return array_map([self::class, 'row'], $statement->fetchAll());
    }

    /**
     * Suggestions pour la saisie automatique : nom ou adresse qui commence par le texte saisi.
     *
     * @param string $owner  Adresse du compte connecté.
     * @param string $prefix Début du nom ou de l'adresse (2 caractères au moins).
     * @return list<array{id: int, name: string, email: string, notes: string}>
     */
    public function suggest(string $owner, string $prefix): array
    {
        $prefix = trim($prefix);
        if (mb_strlen($prefix) < 2) {
            return [];
        }
        $like = self::escapeLike($prefix) . '%';
        $statement = $this->pdo->prepare(
            "SELECT id, name, email, notes FROM contacts
             WHERE owner = :owner AND (name LIKE :like ESCAPE '\\' OR email LIKE :like ESCAPE '\\'
                   OR name LIKE :word ESCAPE '\\')
             ORDER BY name COLLATE NOCASE, email LIMIT " . self::SUGGESTIONS
        );
        // :word trouve aussi le nom de famille (« Mar » trouve « Alice Martin »).
        $statement->execute(['owner' => self::key($owner), 'like' => $like, 'word' => '% ' . $like]);
        return array_map([self::class, 'row'], $statement->fetchAll());
    }

    /**
     * Ajoute un contact.
     *
     * @param string $owner Adresse du compte connecté.
     * @param array<string, mixed> $fields Champs name, email et notes.
     * @return array{id: int, name: string, email: string, notes: string} Contact enregistré.
     * @throws InvalidArgumentException si un champ est invalide, l'adresse déjà présente ou le carnet plein
     */
    public function add(string $owner, array $fields): array
    {
        $contact = self::validate($fields);
        if ($this->count($owner) >= self::MAX_CONTACTS) {
            throw new InvalidArgumentException('Le carnet est plein (' . self::MAX_CONTACTS . ' contacts).');
        }
        if ($this->findByEmail($owner, $contact['email']) !== null) {
            throw new InvalidArgumentException('Ce contact existe déjà.');
        }
        $now = gmdate('c');
        $statement = $this->pdo->prepare(
            'INSERT INTO contacts (owner, name, email, notes, created_at, updated_at)
             VALUES (:owner, :name, :email, :notes, :now, :now)'
        );
        $statement->execute(['owner' => self::key($owner), 'now' => $now] + $contact);
        return ['id' => (int)$this->pdo->lastInsertId()] + $contact;
    }

    /**
     * Modifie un contact du carnet.
     *
     * @param string $owner Adresse du compte connecté.
     * @param int $id Identifiant du contact.
     * @param array<string, mixed> $fields Champs name, email et notes.
     * @throws InvalidArgumentException si un champ est invalide, le contact absent ou l'adresse déjà prise
     */
    public function update(string $owner, int $id, array $fields): void
    {
        $contact = self::validate($fields);
        $existing = $this->findByEmail($owner, $contact['email']);
        if ($existing !== null && $existing['id'] !== $id) {
            throw new InvalidArgumentException('Une autre fiche utilise déjà cette adresse.');
        }
        $statement = $this->pdo->prepare(
            'UPDATE contacts SET name = :name, email = :email, notes = :notes, updated_at = :now
             WHERE id = :id AND owner = :owner'
        );
        $statement->execute(['id' => $id, 'owner' => self::key($owner), 'now' => gmdate('c')] + $contact);
        if ($statement->rowCount() === 0) {
            throw new InvalidArgumentException('Contact introuvable.');
        }
    }

    /**
     * Supprime un contact du carnet.
     *
     * @param string $owner Adresse du compte connecté.
     * @param int $id Identifiant du contact.
     * @return bool Vrai si un contact a été supprimé.
     */
    public function delete(string $owner, int $id): bool
    {
        $statement = $this->pdo->prepare('DELETE FROM contacts WHERE id = :id AND owner = :owner');
        $statement->execute(['id' => $id, 'owner' => self::key($owner)]);
        return $statement->rowCount() > 0;
    }

    /**
     * Ajoute les adresses absentes du carnet ; les adresses déjà connues et invalides sont ignorées.
     *
     * @param string $owner Adresse du compte connecté (jamais ajoutée à son propre carnet).
     * @param list<array{name: string, email: string}> $addresses Adresses trouvées dans les messages.
     * @return int Nombre de contacts ajoutés.
     */
    public function import(string $owner, array $addresses): int
    {
        $added = 0;
        $this->pdo->beginTransaction();
        try {
            foreach ($addresses as $address) {
                if (mb_strtolower(trim($address['email'])) === self::key($owner)) {
                    continue;
                }
                try {
                    $this->add($owner, ['name' => $address['name'], 'email' => $address['email']]);
                    $added++;
                } catch (InvalidArgumentException) {
                    // Doublon, adresse invalide ou carnet plein : on passe à la suivante.
                }
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return $added;
    }

    /**
     * Normalise et valide les champs d'un contact.
     *
     * Le nom part dans l'en-tête To des messages composés : ni retour à la
     * ligne, ni caractère de contrôle, ni chevrons ou guillemets.
     *
     * @param array<string, mixed> $fields Champs name, email et notes.
     * @return array{name: string, email: string, notes: string}
     * @throws InvalidArgumentException si un champ est refusé
     * @see https://www.php.net/manual/fr/filter.filters.validate.php FILTER_VALIDATE_EMAIL
     * @see https://cheatsheetseries.owasp.org/cheatsheets/Input_Validation_Cheat_Sheet.html
     */
    public static function validate(array $fields): array
    {
        $name = trim((string)($fields['name'] ?? ''));
        $email = mb_strtolower(trim((string)($fields['email'] ?? '')));
        $notes = rtrim(str_replace(["\r\n", "\r"], "\n", (string)($fields['notes'] ?? '')));

        if (!mb_check_encoding($name . $email . $notes, 'UTF-8')) {
            throw new InvalidArgumentException('Le contact contient des caractères invalides.');
        }
        if (preg_match('/[\x00-\x1F\x7F<>"]/u', $name) || mb_strlen($name) > self::NAME_MAX) {
            throw new InvalidArgumentException('Le nom doit faire au plus ' . self::NAME_MAX . ' caractères, sans < > ".');
        }
        if (strlen($email) > self::EMAIL_MAX || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('Adresse e-mail invalide.');
        }
        if (preg_match('/[\x00-\x08\x0B-\x1F\x7F]/u', $notes) || mb_strlen($notes) > self::NOTES_MAX) {
            throw new InvalidArgumentException('Les notes doivent faire au plus ' . self::NOTES_MAX . ' caractères.');
        }
        return ['name' => $name, 'email' => $email, 'notes' => $notes];
    }

    /**
     * Nombre de contacts du carnet.
     *
     * @param string $owner Adresse du compte connecté.
     */
    public function count(string $owner): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM contacts WHERE owner = :owner');
        $statement->execute(['owner' => self::key($owner)]);
        return (int)$statement->fetchColumn();
    }

    /**
     * Contact du carnet ayant cette adresse, ou null.
     *
     * @return array{id: int, name: string, email: string, notes: string}|null
     */
    private function findByEmail(string $owner, string $email): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT id, name, email, notes FROM contacts WHERE owner = :owner AND email = :email'
        );
        $statement->execute(['owner' => self::key($owner), 'email' => mb_strtolower(trim($email))]);
        $row = $statement->fetch();
        return $row ? self::row($row) : null;
    }

    /**
     * Ligne SQL typée.
     *
     * @param array<string, mixed> $row
     * @return array{id: int, name: string, email: string, notes: string}
     */
    private static function row(array $row): array
    {
        return [
            'id' => (int)$row['id'],
            'name' => (string)$row['name'],
            'email' => (string)$row['email'],
            'notes' => (string)$row['notes'],
        ];
    }

    /**
     * Échappe les jokers de LIKE (% et _) pour chercher le texte tel quel.
     *
     * @see https://www.sqlite.org/lang_expr.html#like Opérateur LIKE et ESCAPE
     */
    private static function escapeLike(string $text): string
    {
        return strtr($text, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']);
    }

    /**
     * Clé du propriétaire : adresse sans espaces, en minuscules.
     */
    private static function key(string $owner): string
    {
        return mb_strtolower(trim($owner));
    }
}
