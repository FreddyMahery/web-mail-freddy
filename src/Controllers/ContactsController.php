<?php

declare(strict_types=1);

namespace Freddy\Webmail\Controllers;

use Freddy\Webmail\AddressBook;
use Freddy\Webmail\IMAPClient;
use Freddy\Webmail\Session;
use InvalidArgumentException;

/**
 * Carnet d'adresses : page Contacts (formulaires) et API JSON de la saisie automatique.
 *
 * Toutes les routes exigent une session ; les mutations sont protégées par le
 * jeton CSRF vérifié dans le routeur. Les formulaires suivent le motif
 * Post/Redirect/Get, l'API répond en JSON.
 *
 * @see https://cheatsheetseries.owasp.org/cheatsheets/Cross-Site_Request_Forgery_Prevention_Cheat_Sheet.html
 */
class ContactsController extends BaseController
{
    /** Nombre de messages envoyés lus pour l'import. */
    private const IMPORT_LIMIT = 200;

    /** Carnet ouvert à la demande. */
    private ?AddressBook $book = null;

    /**
     * GET /contacts : liste du carnet, filtrée par ?q=.
     */
    public function index(): void
    {
        $query = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 100);
        $this->render('contacts/index', [
            'contacts' => $this->book()->all($this->owner(), $query),
            'total' => $this->book()->count($this->owner()),
            'query' => $query,
            'limits' => ['name' => AddressBook::NAME_MAX, 'notes' => AddressBook::NOTES_MAX],
            'current_folder' => 'contacts',
        ]);
    }

    /**
     * POST /contacts : ajoute un contact depuis le formulaire.
     */
    public function create(): void
    {
        $this->attempt(function (): string {
            $contact = $this->book()->add($this->owner(), $this->formFields());
            return 'Contact ajouté : ' . $contact['email'] . '.';
        });
    }

    /**
     * POST /contacts/{id} : enregistre les modifications d'un contact.
     *
     * @param string $id Identifiant reçu dans l'URL.
     */
    public function update(string $id): void
    {
        $this->attempt(function () use ($id): string {
            $this->book()->update($this->owner(), self::id($id), $this->formFields());
            return 'Contact modifié.';
        });
    }

    /**
     * POST /contacts/{id}/delete : supprime un contact.
     *
     * @param string $id Identifiant reçu dans l'URL.
     */
    public function delete(string $id): void
    {
        $this->attempt(function () use ($id): string {
            if (!$this->book()->delete($this->owner(), self::id($id))) {
                throw new InvalidArgumentException('Contact introuvable.');
            }
            return 'Contact supprimé.';
        });
    }

    /**
     * POST /contacts/import : ajoute les destinataires des derniers messages envoyés.
     */
    public function import(): void
    {
        $this->attempt(function (): string {
            $added = $this->book()->import($this->owner(), $this->sentRecipients());
            return $added === 0
                ? 'Aucune nouvelle adresse dans les messages envoyés.'
                : sprintf('%d contact%s importé%s depuis les messages envoyés.', $added, $added > 1 ? 's' : '', $added > 1 ? 's' : '');
        });
    }

    /**
     * GET /api/contacts?q= : suggestions pour la saisie automatique (au plus AddressBook::SUGGESTIONS).
     */
    public function suggest(): void
    {
        $query = mb_substr((string)($_GET['q'] ?? ''), 0, 100);
        $this->json(['contacts' => $this->book()->suggest($this->owner(), $query)]);
    }

    /**
     * POST /api/contacts : ajoute un contact depuis la lecture d'un message (JSON).
     *
     * Réponse : 201 avec le contact, 409 s'il existe déjà, 422 si un champ est invalide.
     */
    public function store(): void
    {
        $fields = ['name' => $_POST['name'] ?? '', 'email' => $_POST['email'] ?? ''];
        try {
            $contact = $this->book()->add($this->owner(), $fields);
            $this->json(['success' => true, 'contact' => $contact], 201);
        } catch (InvalidArgumentException $e) {
            $status = $e->getMessage() === 'Ce contact existe déjà.' ? 409 : 422;
            $this->json(['success' => false, 'error' => $e->getMessage()], $status);
        }
    }

    /**
     * Exécute une mutation, place le message de réussite ou d'erreur, puis revient à la liste.
     *
     * @param callable(): string $action Renvoie le message de réussite.
     */
    private function attempt(callable $action): void
    {
        try {
            Session::setFlash('success', $action());
        } catch (InvalidArgumentException $e) {
            Session::setFlash('error', $e->getMessage());
        } catch (\Throwable $e) {
            error_log('Contacts : ' . get_class($e) . ' ' . $e->getMessage());
            Session::setFlash('error', 'Opération impossible pour le moment.');
        }
        $this->redirect('/contacts');
    }

    /**
     * Destinataires lus dans le dossier Envoyés du compte connecté.
     *
     * @return list<array{name: string, email: string}>
     * @throws \Exception si la connexion IMAP échoue
     */
    private function sentRecipients(): array
    {
        $credentials = Session::getImapCredentials();
        $client = new IMAPClient(
            (string)$_ENV['MAIL_IMAP_HOST'],
            (int)$_ENV['MAIL_IMAP_PORT'],
            (string)$_ENV['MAIL_IMAP_SECURITY']
        );
        $client->connect((string)$credentials['username'], (string)$credentials['password']);
        try {
            return $client->getRecipientAddresses('Sent', self::IMPORT_LIMIT);
        } finally {
            $client->disconnect();
        }
    }

    /**
     * Champs du formulaire de contact.
     *
     * @return array{name: string, email: string, notes: string}
     */
    private function formFields(): array
    {
        return [
            'name' => (string)($_POST['name'] ?? ''),
            'email' => (string)($_POST['email'] ?? ''),
            'notes' => (string)($_POST['notes'] ?? ''),
        ];
    }

    /**
     * Identifiant numérique strictement positif reçu dans l'URL.
     *
     * @throws InvalidArgumentException si la valeur n'est pas un entier positif
     */
    private static function id(string $id): int
    {
        $value = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($value === false) {
            throw new InvalidArgumentException('Contact introuvable.');
        }
        return $value;
    }

    /** Adresse du compte connecté, propriétaire du carnet. */
    private function owner(): string
    {
        return Session::getEmailAddress() ?? (string)Session::getUsername();
    }

    /** Carnet d'adresses, ouvert une fois par requête. */
    private function book(): AddressBook
    {
        return $this->book ??= new AddressBook();
    }
}
