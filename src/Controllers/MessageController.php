<?php

namespace Freddy\Webmail\Controllers;

use Freddy\Webmail\HtmlSanitizer;
use Freddy\Webmail\IMAPClient;
use Freddy\Webmail\Session;

class MessageController extends BaseController
{
    private IMAPClient $imapClient;

    public function __construct()
    {
        parent::__construct();
        $credentials = Session::getImapCredentials();
        if (!$credentials) {
            throw new \RuntimeException('Session mail expirée');
        }
        $this->imapClient = new IMAPClient($_ENV['MAIL_IMAP_HOST'], (int)$_ENV['MAIL_IMAP_PORT'], $_ENV['MAIL_IMAP_SECURITY']);
        $this->imapClient->connect($credentials['username'], $credentials['password']);
    }

    private function selectRequestedFolder(): string
    {
        $folder = (string)($_GET['folder'] ?? $_POST['folder'] ?? 'INBOX');
        $this->imapClient->selectFolder($folder);
        return $this->imapClient->getCurrentFolder();
    }

    public function show(int $uid): void
    {
        try {
            $folder = $this->selectRequestedFolder();
            $message = $this->imapClient->getMessage($uid);
            $this->imapClient->markAsRead($uid);
            $this->render('message/show', [
                'message' => $message, 'safe_html' => HtmlSanitizer::clean($message['html_body']),
                'folder' => $folder, 'user_authenticated' => true,
                'username' => Session::getUsername(), 'csrf_token' => Session::generateCSRFToken(),
                'folder_counts' => $this->imapClient->getFolderCounts(), 'special_folders' => $this->imapClient->getSpecialFolders(), 'current_folder' => $folder,
            ]);
        } catch (\Throwable $e) {
            $this->notFound('Message introuvable');
        }
    }

    public function getJson(int $uid): void
    {
        try {
            $folder = $this->selectRequestedFolder();
            $message = $this->imapClient->getMessage($uid);
            $this->imapClient->markAsRead($uid);
            $this->json(['success' => true, 'message' => [
                'uid' => $uid, 'folder' => $folder, 'subject' => $message['subject'],
                'from' => $message['from'], 'from_name' => $message['from_name'],
                'to' => implode(', ', $message['to']), 'date' => $message['date'],
                'date_formatted' => date('d/m/Y à H:i', strtotime($message['date'])),
                'body' => $message['html_body'] !== '' ? HtmlSanitizer::clean($message['html_body']) : nl2br(htmlspecialchars($message['body'], ENT_QUOTES, 'UTF-8')),
                'is_html' => $message['html_body'] !== '',
                'has_attachments' => count($message['attachments']) > 0,
                'attachments' => $message['attachments'],
            ]]);
        } catch (\Throwable $e) {
            $this->json(['success' => false, 'error' => 'Message introuvable'], 404);
        }
    }

    public function downloadAttachment(int $uid, string $part): void
    {
        try {
            $this->selectRequestedFolder();
            $attachment = $this->imapClient->getAttachment($uid, $part);
            $name = preg_replace('/[\x00-\x1f\x7f"\\\\\/]/', '_', $attachment['filename']);
            $name = trim($name, '. ');
            if ($name === '') {
                $name = 'piece-jointe';
            }
            header('Content-Type: application/octet-stream');
            header('Content-Disposition: attachment; filename="' . $name . '"; filename*=UTF-8\'\'' . rawurlencode($name));
            header('Content-Length: ' . strlen($attachment['bytes']));
            header('X-Content-Type-Options: nosniff');
            echo $attachment['bytes'];
        } catch (\Throwable $e) {
            $this->notFound('Pièce jointe introuvable');
        }
    }

    public function markRead(int $uid): void
    {
        $this->changeFlag($uid, true);
    }

    public function markUnread(int $uid): void
    {
        $this->changeFlag($uid, false);
    }

    private function changeFlag(int $uid, bool $read): void
    {
        try {
            $this->selectRequestedFolder();
            if ($read ? $this->imapClient->markAsRead($uid) : $this->imapClient->markAsUnread($uid)) {
                $this->json(['success' => true]);
            }
            throw new \RuntimeException('Marquage impossible');
        } catch (\Throwable $e) {
            $this->json(['success' => false, 'error' => 'Message introuvable ou action impossible'], 409);
        }
    }

    public function delete(int $uid): void
    {
        try {
            $this->selectRequestedFolder();
            if (!$this->imapClient->deleteMessage($uid)) {
                throw new \RuntimeException('Suppression impossible');
            }
            $this->json(['success' => true]);
        } catch (\Throwable $e) {
            error_log('Suppression IMAP impossible');
            $this->json(['success' => false, 'error' => 'Suppression impossible ; vérifiez la corbeille'], 409);
        }
    }
}
