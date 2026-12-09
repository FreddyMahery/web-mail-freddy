<?php

namespace Freddy\Webmail\Controllers;

use Freddy\Webmail\Session;
use Freddy\Webmail\SMTPClient;
use Freddy\Webmail\HtmlSanitizer;

/**
 * Contrôleur pour la composition de messages
 */
class ComposeController extends BaseController
{
    /**
     * Afficher le formulaire de composition
     */
    public function show(): void
    {
        // Récupérer les comptages pour la sidebar
        $folderCounts = [];
        $specialFolders = [];
        $messageData = [];

        try {
            $credentials = Session::getImapCredentials();
            if ($credentials) {
                $imapClient = new \Freddy\Webmail\IMAPClient(
                    $_ENV['MAIL_IMAP_HOST'],
                    (int)$_ENV['MAIL_IMAP_PORT'],
                    $_ENV['MAIL_IMAP_SECURITY']
                );
                $imapClient->connect($credentials['username'], $credentials['password']);
                $ownAddress = Session::getEmailAddress() ?? $credentials['username'];
                $folderCounts = $imapClient->getFolderCounts();
                $specialFolders = $imapClient->getSpecialFolders();

                // Conserver le contexte du dossier dans les liens de réponse/transfert.
                $folder = (string)($_GET['folder'] ?? 'INBOX');
                if ($folder !== 'INBOX') {
                    $imapClient->selectFolder($folder);
                }

                if (isset($_GET['draft'])) {
                    $imapClient->selectFolder('Drafts');
                    $uid = filter_var($_GET['draft'], FILTER_VALIDATE_INT);
                    if (!$uid || !$imapClient->getDraftId((int)$uid)) {
                        throw new \Exception('Brouillon introuvable');
                    }
                    $original = $imapClient->getMessage((int)$uid);
                    $messageData = [
                        'to' => implode(', ', $original['to']),
                        'cc' => implode(', ', $original['cc']),
                        'subject' => $original['subject'],
                        'body' => $original['html_body'] ? HtmlSanitizer::clean($original['html_body']) : $original['body'],
                        'body_is_html' => $original['html_body'] !== '',
                        'in_reply_to' => $original['in_reply_to'],
                        'references' => $original['references'],
                        'draft_uid' => (int)$uid,
                        'draft_id' => $imapClient->getDraftId((int)$uid),
                    ];
                }

                // Gérer les paramètres reply, replyAll, forward
                if (isset($_GET['reply']) || isset($_GET['replyAll'])) {
                    $uid = (int)($_GET['reply'] ?? $_GET['replyAll']);
                    $original = $imapClient->getMessage($uid);

                    $messageData['subject'] = preg_match('/^re\s*:/i', $original['subject'])
                        ? $original['subject'] : 'Re: ' . $original['subject'];
                    $messageData['in_reply_to'] = SMTPClient::messageIdList($original['message_id'], 1);
                    $messageData['references'] = SMTPClient::messageIdList(
                        $original['references'] . ' ' . $original['message_id']
                    );
                    $candidates = isset($_GET['replyAll'])
                        ? array_merge([$original['from']], $original['to'], $original['cc'])
                        : (strcasecmp($original['from'], $ownAddress) === 0
                            ? $original['to'] : [$original['from']]);
                    $recipients = [];
                    foreach ($candidates as $address) {
                        $key = strtolower(trim($address));
                        if (
                            $key !== '' && $key !== strtolower($ownAddress)
                            && filter_var($address, FILTER_VALIDATE_EMAIL) && !isset($recipients[$key])
                        ) {
                            $recipients[$key] = $address;
                        }
                    }
                    $recipients = array_values($recipients);
                    $messageData['to'] = array_shift($recipients) ?? '';
                    $messageData['cc'] = implode(', ', $recipients);

                    $messageData['body'] = "\n\n--- Message original ---\n"
                        . "De: " . $original['from'] . "\n"
                        . "Date: " . $original['date'] . "\n"
                        . "Sujet: " . $original['subject'] . "\n\n"
                        . strip_tags($original['body'] ?? '');
                } elseif (isset($_GET['forward'])) {
                    $uid = (int)$_GET['forward'];
                    $original = $imapClient->getMessage($uid);

                    $messageData['subject'] = preg_match('/^(fwd?|tr)\s*:/i', $original['subject'])
                        ? $original['subject'] : 'Fwd: ' . $original['subject'];
                    // Les pièces jointes restent sur le serveur IMAP : seul leur
                    // numéro de partie transite par le formulaire.
                    $messageData['forward_uid'] = $uid;
                    $messageData['forward_folder'] = $imapClient->getCurrentFolder();
                    $messageData['forward_attachments'] = $original['attachments'];
                    $messageData['body'] = "\n\n--- Message transféré ---\n"
                        . "De: " . $original['from'] . "\n"
                        . "Date: " . $original['date'] . "\n"
                        . "Sujet: " . $original['subject'] . "\n\n"
                        . strip_tags($original['body'] ?? '');
                }

                $imapClient->disconnect();
            }
        } catch (\Exception $e) {
            // En cas d'erreur, utiliser des comptages vides
            $folderCounts = [];
        }

        // Nouveau message vers un contact (lien « Écrire » du carnet) : adresse validée.
        $prefilledTo = filter_var((string)($_GET['to'] ?? ''), FILTER_VALIDATE_EMAIL);
        if (empty($messageData['to']) && $prefilledTo !== false) {
            $messageData['to'] = $prefilledTo;
        }

        // Signature : ajoutée aux nouveaux messages, réponses et transferts (pas aux brouillons repris).
        $signature = $this->userPreferences()['signature'];
        if ($signature !== '' && !isset($messageData['draft_uid'])) {
            $messageData['body'] = "\n\n-- \n" . $signature . ($messageData['body'] ?? '');
        }

        $this->render('compose/form', [
            'user_authenticated' => true,
            'username' => Session::getUsername(),
            'csrf_token' => Session::generateCSRFToken(),
            'folder_counts' => $folderCounts,
            'special_folders' => $specialFolders,
            'current_folder' => 'compose',
            'app_name' => 'WebMail Freddy',
            'to' => $messageData['to'] ?? '',
            'cc' => $messageData['cc'] ?? '',
            'subject' => $messageData['subject'] ?? '',
            'body' => $messageData['body'] ?? '',
            'in_reply_to' => $messageData['in_reply_to'] ?? '',
            'references' => $messageData['references'] ?? '',
            'forward_uid' => $messageData['forward_uid'] ?? null,
            'forward_folder' => $messageData['forward_folder'] ?? '',
            'forward_attachments' => $messageData['forward_attachments'] ?? [],
            'draft_uid' => $messageData['draft_uid'] ?? null,
            'draft_id' => $messageData['draft_id'] ?? null,
            'body_is_html' => $messageData['body_is_html'] ?? false
        ]);
    }

    /**
     * Envoyer un message
     */
    public function send(): void
    {
        $attachments = [];
        $sent = false;
        try {
            if (!Session::verifyCSRFToken((string)($_POST['csrf_token'] ?? ''))) {
                throw new \Exception('Jeton de sécurité invalide');
            }
            $credentials = Session::getImapCredentials();
            if (!$credentials) {
                throw new \Exception('Session expirée');
            }
            $to = $this->parseEmails((string)($_POST['to'] ?? ''));
            $cc = $this->parseEmails((string)($_POST['cc'] ?? ''));
            $bcc = $this->parseEmails((string)($_POST['bcc'] ?? ''));
            $subject = trim((string)($_POST['subject'] ?? ''));
            if (!$to || preg_match('/[\r\n]/', $subject) || strlen($subject) > 998) {
                throw new \Exception('Destinataire ou sujet invalide');
            }
            $attachments = $this->handleAttachments();
            $attachments = array_merge($attachments, $this->forwardedAttachments($credentials, $attachments));
            $mailData = [
                'from' => ['email' => Session::getEmailAddress() ?? $credentials['username'], 'name' => $this->userPreferences()['display_name']],
                'to' => $to, 'cc' => $cc, 'bcc' => $bcc,
                'subject' => $subject, 'body' => (string)($_POST['body'] ?? ''),
                'html' => true, 'attachments' => $attachments,
                'in_reply_to' => (string)($_POST['in_reply_to'] ?? ''),
                'references' => (string)($_POST['references'] ?? ''),
            ];
            $smtpClient = new SMTPClient(
                $_ENV['MAIL_SMTP_HOST'],
                (int)$_ENV['MAIL_SMTP_PORT'],
                $_ENV['MAIL_SMTP_SECURITY'],
                ($_ENV['MAIL_SMTP_AUTH'] ?? 'true') === 'true'
            );
            $smtpClient->setAuth($credentials['username'], $credentials['password']);
            $smtpClient->sendMail($mailData);
            $sent = true;
            try {
                $imapClient = new \Freddy\Webmail\IMAPClient(
                    $_ENV['MAIL_IMAP_HOST'],
                    (int)$_ENV['MAIL_IMAP_PORT'],
                    $_ENV['MAIL_IMAP_SECURITY']
                );
                $imapClient->connect($credentials['username'], $credentials['password']);
                $imapClient->saveSentMessage((string)$smtpClient->getLastMimeMessage());
                Session::setFlash('success', 'Message envoyé et archivé dans Envoyés');
            } catch (\Throwable $e) {
                error_log('Copie IMAP Sent échouée');
                Session::setFlash('warning', 'Message envoyé, mais sa copie dans Envoyés a échoué. Ne le renvoyez pas sans vérification.');
            }
            header('Location: /mailbox');
            return;
        } catch (\Throwable $e) {
            error_log('Envoi refusé : ' . get_class($e));
            Session::setFlash('error', $sent ? 'Message envoyé ; la confirmation est incomplète' : 'Envoi impossible. Vérifiez les adresses, la session et la connexion SMTP.');
            header('Location: /compose');
            return;
        } finally {
            foreach ($attachments as $attachment) {
                if (isset($attachment['path'])) {
                    @unlink($attachment['path']);
                }
            }
        }
    }

    /**
     * Parser une liste d'emails
     */
    private function parseEmails(string $emailList): array
    {
        $result = [];
        foreach (explode(',', $emailList) as $item) {
            $email = trim($item);
            if ($email === '') {
                continue;
            }
            if (preg_match('/[\r\n]/', $email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new \Exception('Adresse email invalide');
            }
            $result[] = $email;
        }
        return array_values(array_unique($result));
    }

    /**
     * Pièces jointes du message transféré, relues sur le serveur IMAP de
     * l'utilisateur connecté (ses identifiants de session) : le navigateur
     * n'envoie que l'UID, le dossier et les numéros de partie conservés.
     */
    private function forwardedAttachments(array $credentials, array $uploaded): array
    {
        $uid = filter_var($_POST['forward_uid'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $parts = $_POST['forward_parts'] ?? [];
        if (!$uid || !is_array($parts) || $parts === []) {
            return [];
        }
        $parts = array_values(array_unique(array_filter(
            array_map('strval', $parts),
            fn($part) => preg_match('/^[1-9][0-9]*(?:\.[1-9][0-9]*)*$/D', $part) === 1
        )));
        if (count($parts) > 20) {
            throw new \Exception('Trop de pièces jointes transférées');
        }
        $maxSize = (int)($_ENV['UPLOAD_MAX_SIZE'] ?? 10485760);
        $total = 0;
        foreach ($uploaded as $attachment) {
            $total += (int)@filesize($attachment['path']);
        }
        $directory = dirname(__DIR__, 2) . '/uploads/temp';
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \Exception('Stockage temporaire indisponible');
        }
        $imapClient = new \Freddy\Webmail\IMAPClient(
            $_ENV['MAIL_IMAP_HOST'],
            (int)$_ENV['MAIL_IMAP_PORT'],
            $_ENV['MAIL_IMAP_SECURITY']
        );
        $imapClient->connect($credentials['username'], $credentials['password']);
        $result = [];
        try {
            $imapClient->selectFolder((string)($_POST['forward_folder'] ?? 'INBOX'));
            $types = [];
            foreach ($imapClient->getMessage((int)$uid)['attachments'] as $known) {
                $types[$known['part']] = $known['type'];
            }
            foreach ($parts as $part) {
                if (!isset($types[$part])) {
                    throw new \Exception('Pièce jointe transférée introuvable');
                }
                $attachment = $imapClient->getAttachment((int)$uid, $part);
                $size = strlen($attachment['bytes']);
                $total += $size;
                if ($size > $maxSize || $total > 25 * 1024 * 1024) {
                    throw new \Exception('Pièces jointes transférées trop volumineuses');
                }
                $stored = $directory . '/' . bin2hex(random_bytes(16));
                if (file_put_contents($stored, $attachment['bytes'], LOCK_EX) !== $size) {
                    @unlink($stored);
                    throw new \Exception('Impossible de préparer la pièce jointe transférée');
                }
                chmod($stored, 0600);
                $name = preg_replace('/[\x00-\x1f\x7f]/', '_', basename(str_replace('\\', '/', $attachment['filename'])));
                $type = preg_match('#^[a-z0-9.+-]+/[a-z0-9.+-]+$#i', $types[$part]) ? $types[$part] : 'application/octet-stream';
                $result[] = ['path' => $stored, 'name' => $name !== '' ? $name : 'piece-jointe', 'type' => $type];
            }
            return $result;
        } catch (\Throwable $e) {
            foreach ($result as $attachment) {
                @unlink($attachment['path']);
            }
            throw $e;
        } finally {
            $imapClient->disconnect();
        }
    }

    /**
     * Gérer les pièces jointes
     */
    private function handleAttachments(): array
    {
        $names = $_FILES['attachments']['name'] ?? [];
        if (!is_array($names)) {
            return [];
        }
        $directory = dirname(__DIR__, 2) . '/uploads/temp';
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \Exception('Stockage temporaire indisponible');
        }
        $allowed = array_map('trim', explode(',', $_ENV['UPLOAD_ALLOWED_TYPES'] ?? 'jpg,jpeg,png,gif,pdf,doc,docx,txt,zip'));
        $mimeTypes = [
            'jpg' => ['image/jpeg'], 'jpeg' => ['image/jpeg'], 'png' => ['image/png'],
            'gif' => ['image/gif'], 'pdf' => ['application/pdf'],
            'txt' => ['text/plain', 'text/x-php'],
            'zip' => ['application/zip', 'application/x-zip-compressed'],
            'docx' => ['application/zip', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
            'doc' => ['application/msword', 'application/x-ole-storage', 'application/CDFV2'],
        ];
        $attachments = [];
        try {
            foreach ($names as $index => $name) {
                $error = $_FILES['attachments']['error'][$index] ?? UPLOAD_ERR_NO_FILE;
                if ($error === UPLOAD_ERR_NO_FILE) {
                    continue;
                }
                if ($error !== UPLOAD_ERR_OK) {
                    throw new \Exception('Transfert de pièce jointe impossible');
                }
                $path = $_FILES['attachments']['tmp_name'][$index] ?? '';
                $size = (int)($_FILES['attachments']['size'][$index] ?? 0);
                $name = basename(str_replace('\\', '/', (string)$name));
                $name = preg_replace('/[\x00-\x1f\x7f]/', '_', $name);
                $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
                if (
                    $name === '' || $size < 1 || $size > (int)($_ENV['UPLOAD_MAX_SIZE'] ?? 10485760)
                    || !in_array($extension, $allowed, true) || !isset($mimeTypes[$extension])
                    || !is_uploaded_file($path)
                ) {
                    throw new \Exception('Pièce jointe invalide');
                }
                $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
                if (!in_array($mime, $mimeTypes[$extension], true)) {
                    throw new \Exception('Type réel de pièce jointe non autorisé');
                }
                $stored = $directory . '/' . bin2hex(random_bytes(16));
                if (!move_uploaded_file($path, $stored)) {
                    throw new \Exception('Impossible de stocker la pièce jointe');
                }
                chmod($stored, 0600);
                $attachments[] = ['path' => $stored, 'name' => $name, 'type' => $mime];
            }
            return $attachments;
        } catch (\Throwable $e) {
            foreach ($attachments as $attachment) {
                @unlink($attachment['path']);
            }
            throw $e;
        }
    }
}
