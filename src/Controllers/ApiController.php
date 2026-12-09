<?php

namespace Freddy\Webmail\Controllers;

use Freddy\Webmail\Session;
use Freddy\Webmail\IMAPClient;

/**
 * Contrôleur API pour les appels AJAX
 */
class ApiController extends BaseController
{
    private $imapClient;

    /**
     * Ouvre la connexion IMAP de l'utilisateur connecté pour les actions JSON.
     *
     * Sans session mail valide, redirige vers la page de connexion.
     */
    public function __construct()
    {
        parent::__construct();

        // Récupérer les credentials IMAP depuis la session
        $credentials = Session::getImapCredentials();
        if (!$credentials) {
            $this->json(['error' => 'Non authentifié'], 401);
            exit;
        }

        try {
            $this->imapClient = new IMAPClient(
                $_ENV['MAIL_IMAP_HOST'],
                (int)$_ENV['MAIL_IMAP_PORT'],
                $_ENV['MAIL_IMAP_SECURITY']
            );
            $this->imapClient->connect($credentials['username'], $credentials['password']);
        } catch (\Exception $e) {
            $this->json(['error' => 'Erreur de connexion IMAP: ' . 'Opération mail impossible'], 500);
            exit;
        }
    }

    /**
     * Obtenir la liste des dossiers
     */
    public function folders(): void
    {
        try {
            $folders = $this->imapClient->getFolders();
            $this->json($folders);
        } catch (\Exception $e) {
            $this->json(['error' => 'Opération mail impossible'], 500);
        }
    }

    /**
     * Obtenir les messages d'un dossier
     */
    public function messages(string $folder): void
    {
        try {
            if ($folder !== 'INBOX') {
                $this->imapClient->selectFolder($folder);
            }

            $page = (int)($_GET['page'] ?? 1);
            $limit = (int)($_GET['limit'] ?? $this->userPreferences()['per_page']);
            $limit = max(1, min(100, $limit));
            $offset = ($page - 1) * $limit;

            $messages = $this->imapClient->getMessages($limit, $offset);
            $this->json([
                'messages' => $messages,
                'page' => $page,
                'folder' => $folder
            ]);
        } catch (\Exception $e) {
            $this->json(['error' => 'Opération mail impossible'], 500);
        }
    }

    /**
     * Rechercher des messages
     */
    public function search(): void
    {
        try {
            $query = $_GET['q'] ?? '';
            $type = $_GET['type'] ?? 'all';

            if (empty($query)) {
                $this->json(['error' => 'Paramètre de recherche manquant'], 400);
                return;
            }

            $folder = (string)($_GET['folder'] ?? 'INBOX');
            $this->imapClient->selectFolder($folder);
            $messages = $this->imapClient->searchMessages($query, $type);

            $this->json([
                'success' => true,
                'messages' => $messages,
                'query' => $query,
                'type' => $type,
                'count' => count($messages),
                'folder' => $folder
            ]);
        } catch (\Exception $e) {
            $this->json(['error' => 'Opération mail impossible'], 500);
        }
    }

    /**
     * Actions groupées sur plusieurs messages
     */
    public function batchAction(): void
    {
        try {
            $data = json_decode(file_get_contents('php://input'), true);
            $action = $data['action'] ?? '';
            $uids = $data['uids'] ?? [];
            $folder = (string)($data['folder'] ?? 'INBOX');
            $this->imapClient->selectFolder($folder);

            if (empty($action) || !is_array($uids) || empty($uids) || count($uids) > 100) {
                $this->json(['error' => 'Paramètres manquants'], 400);
                return;
            }

            $results = [];
            $errors = 0;

            foreach ($uids as $uid) {
                try {
                    switch ($action) {
                        case 'delete':
                            $this->imapClient->deleteMessage((int)$uid);
                            break;
                        case 'markRead':
                            $this->imapClient->markAsRead((int)$uid);
                            break;
                        case 'markUnread':
                            $this->imapClient->markAsUnread((int)$uid);
                            break;
                        default:
                            throw new \Exception('Action inconnue: ' . $action);
                    }
                    $results[] = ['uid' => $uid, 'success' => true];
                } catch (\Exception $e) {
                    $results[] = ['uid' => $uid, 'success' => false, 'error' => 'Opération mail impossible'];
                    $errors++;
                }
            }

            $this->json([
                'success' => $errors === 0,
                'action' => $action,
                'total' => count($uids),
                'errors' => $errors,
                'results' => $results
            ]);
        } catch (\Exception $e) {
            $this->json(['error' => 'Opération mail impossible'], 500);
        }
    }

    /**
     * Sauvegarder un brouillon
     */
    public function saveDraft(): void
    {
        try {
            $data = json_decode(file_get_contents('php://input'), true);

            if (empty($data)) {
                $this->json(['error' => 'Données manquantes'], 400);
                return;
            }

            $result = $this->imapClient->saveDraft($data);

            if ($result) {
                $this->json(['success' => true, 'message' => 'Brouillon sauvegardé', 'draft_uid' => $result['uid'], 'draft_id' => $result['id']]);
            } else {
                $this->json(['success' => false, 'error' => 'Échec de la sauvegarde'], 500);
            }
        } catch (\Exception $e) {
            $this->json(['success' => false, 'error' => 'Opération mail impossible'], 500);
        }
    }
}
