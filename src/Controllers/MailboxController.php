<?php

namespace Freddy\Webmail\Controllers;

use Freddy\Webmail\Session;
use Freddy\Webmail\IMAPClient;

/**
 * Contrôleur pour la gestion de la boîte aux lettres
 */
class MailboxController extends BaseController
{
    private $imapClient;

    public function __construct()
    {
        parent::__construct();

        // Récupérer les credentials IMAP depuis la session
        $credentials = Session::getImapCredentials();
        if (!$credentials) {
            $this->redirect('/');
            return;
        }

        try {
            $this->imapClient = new IMAPClient(
                $_ENV['MAIL_IMAP_HOST'],
                (int)$_ENV['MAIL_IMAP_PORT'],
                $_ENV['MAIL_IMAP_SECURITY']
            );
            $this->imapClient->connect($credentials['username'], $credentials['password']);
        } catch (\Exception $e) {
            // Laisser inbox() afficher la vue de secours et les avertissements en session.
            $this->imapClient = null;
            Session::setFlash('error', 'Connexion à la boîte mail impossible');
        }
    }

    /**
     * Afficher la boîte de réception
     */
    public function inbox(): void
    {
        try {
            $page = (int)($_GET['page'] ?? 1);
            $limit = $this->userPreferences()['per_page'];
            $offset = ($page - 1) * $limit;

            $messages = $this->imapClient->getMessages($limit, $offset);
            $folders = $this->imapClient->getFolders();
            $folderCounts = $this->imapClient->getFolderCounts();

            $this->render('mailbox/inbox', [
                'messages' => $messages,
                'folders' => $folders,
                'folder_counts' => $folderCounts,
                'special_folders' => $this->imapClient->getSpecialFolders(),
                'current_folder' => 'INBOX',
                'page' => $page,
                'app_name' => 'WebMail Freddy',
                'user_authenticated' => true,
                'username' => Session::getUsername(),
                'csrf_token' => Session::generateCSRFToken()
            ]);
        } catch (\Throwable $e) {
            Session::setFlash('error', 'Impossible de charger la boîte de réception');
            $this->render('mailbox/fallback', [
                'messages' => [],
                'folders' => [],
                'folder_counts' => [],
                'special_folders' => ['Sent' => 'Sent', 'Drafts' => 'Drafts', 'Trash' => 'Trash'],
                'current_folder' => 'INBOX',
                'page' => 1,
                'user_authenticated' => true,
                'username' => Session::getUsername()
            ]);
        }
    }

    /**
     * Afficher un dossier spécifique
     */
    public function folder(string $folderName): void
    {
        try {
            // Le nom du dossier provient de la requête et ne doit pas être journalisé.

            // Essayer de sélectionner le dossier
            $this->imapClient->selectFolder($folderName);

            $page = (int)($_GET['page'] ?? 1);
            $limit = $this->userPreferences()['per_page'];
            $offset = ($page - 1) * $limit;

            $messages = $this->imapClient->getMessages($limit, $offset);
            $folders = $this->imapClient->getFolders();
            $folderCounts = $this->imapClient->getFolderCounts();



            $this->render('mailbox/inbox', [
                'messages' => $messages,
                'folders' => $folders,
                'folder_counts' => $folderCounts,
                'special_folders' => $this->imapClient->getSpecialFolders(),
                'current_folder' => $this->imapClient->getCurrentFolder(),
                'page' => $page,
                'app_name' => 'WebMail Freddy',
                'user_authenticated' => true,
                'username' => Session::getUsername(),
                'csrf_token' => Session::generateCSRFToken()
            ]);
        } catch (\Exception $e) {
            error_log('Chargement du dossier IMAP impossible');
            Session::setFlash('error', 'Impossible de charger ce dossier');
            $this->redirect('/mailbox');
        }
    }
}
