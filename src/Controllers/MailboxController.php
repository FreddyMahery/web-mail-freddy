<?php

namespace Freddy\Webmail\Controllers;

use Freddy\Webmail\Session;
use Freddy\Webmail\IMAPClient;
use Freddy\Webmail\ThreadGrouper;

/**
 * Contrôleur pour la gestion de la boîte aux lettres
 */
class MailboxController extends BaseController
{
    private $imapClient;

    /**
     * Ouvre la connexion IMAP de l'utilisateur connecté.
     *
     * Un échec n'interrompt pas la requête : inbox() affiche alors la vue de secours.
     */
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

            $this->render('mailbox/inbox', $this->listing($messages) + [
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



            $this->render('mailbox/inbox', $this->listing($messages) + [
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

    /**
     * Lignes de la liste : un message par ligne, ou une conversation par ligne.
     *
     * En mode conversations, chaque ligne est le message le plus récent du fil ;
     * elle porte le nombre de messages, le nombre de non lus et les UID de tout
     * le fil (les actions groupées s'appliquent alors à la conversation entière).
     * Le regroupement porte sur la page affichée : voir ThreadGrouper.
     *
     * @param list<array<string, mixed>> $messages Messages de la page, du plus récent au plus ancien.
     * @return array{messages: list<array<string, mixed>>, conversations: bool, threads: array<int, list<array<string, mixed>>>}
     */
    private function listing(array $messages): array
    {
        if (!$this->userPreferences()['conversations']) {
            return ['messages' => $messages, 'conversations' => false, 'threads' => []];
        }
        $rows = [];
        $threads = [];
        foreach (ThreadGrouper::group($messages) as $thread) {
            $row = $thread['latest'];
            $row['thread_count'] = $thread['count'];
            $row['thread_unread'] = $thread['unread'];
            $row['thread_uids'] = array_column($thread['messages'], 'uid');
            $rows[] = $row;
            if ($thread['count'] > 1) {
                // Seuls les champs utiles au volet de lecture partent dans la page.
                $threads[$row['uid']] = array_map(static fn(array $m): array => [
                    'uid' => $m['uid'],
                    'from' => $m['from_name'] ?: $m['from'],
                    'date' => self::shortDate((string)$m['date']),
                    'subject' => $m['subject'],
                    'preview' => $m['preview'],
                    'seen' => (bool)$m['seen'],
                ], $thread['messages']);
            }
        }
        return ['messages' => $rows, 'conversations' => true, 'threads' => $threads];
    }

    /**
     * Date d'en-tête (RFC 5322) au format court affiché dans le fil.
     *
     * @return string « jj/mm/aaaa hh:mm », ou chaîne vide si la date est illisible.
     * @see https://www.php.net/manual/fr/function.strtotime.php strtotime()
     */
    private static function shortDate(string $header): string
    {
        $timestamp = strtotime($header);
        return $timestamp === false ? '' : date('d/m/Y H:i', $timestamp);
    }
}
