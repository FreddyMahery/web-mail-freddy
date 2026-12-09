<?php

namespace Freddy\Webmail;

use Exception;

/**
 * Client IMAP pour la connexion et gestion des emails
 */
class IMAPClient
{
    private $connection;
    private $host;
    private $port;
    private $security;
    private $username;
    private $password;
    private $currentFolder = 'INBOX';
    private ?array $specialFolders = null;

    /**
     * Prépare la connexion IMAP (aucune connexion réseau ici).
     *
     * @param string $host     Serveur IMAP.
     * @param int    $port     993 (IMAPS) ou 143 (STARTTLS).
     * @param string $security « ssl » (TLS implicite) ou « tls »/« starttls » ;
     *                          tout autre transport est refusé à la connexion.
     * @see https://www.php.net/manual/fr/function.imap-open.php imap_open()
     */
    public function __construct(string $host, int $port = 143, string $security = 'tls')
    {
        $this->host = $host;
        $this->port = $port;
        $this->security = strtolower($security);
        $caFile = $_ENV['MAIL_TLS_CA_FILE'] ?? '';
        if ($caFile !== '') {
            if (!is_file($caFile) || !is_readable($caFile)) {
                throw new Exception('Autorité TLS configurée introuvable');
            }
            putenv('SSL_CERT_FILE=' . $caFile);
        }
    }

    /**
     * Connexion au serveur IMAP
     */
    public function connect(string $username, string $password): bool
    {
        $this->username = $username;
        $this->password = $password;

        // Construction de la chaîne de connexion
        $connectionString = $this->buildConnectionString();

        // Tentative de connexion
        // Une seule tentative : c-client réessaie sinon trois fois un mot de passe faux.
        $this->connection = @imap_open($connectionString, $username, $password, 0, 1);

        if (!$this->connection) {
            $lastErr = imap_last_error();
            self::flushImapErrors();

            throw new Exception('Impossible de se connecter au serveur IMAP: ' . ($lastErr ?? 'erreur inconnue'));
        }

        return true;
    }

    /**
     * Obtenir le dossier actuellement sélectionné
     */
    public function getCurrentFolder(): string
    {
        return $this->currentFolder;
    }

    /**
     * Construction de la chaîne de connexion IMAP
     */
    private function buildConnectionString(string $folder = 'INBOX'): string
    {
        if ($folder === '' || preg_match('/[\x00-\x1f\x7f{}]/', $folder)) {
            throw new Exception('Nom de dossier IMAP invalide');
        }
        $flags = ['/imap'];
        if ($this->security === 'ssl') {
            $flags[] = '/ssl';
        } elseif (in_array($this->security, ['tls', 'starttls'], true)) {
            $flags[] = '/tls';
        } else {
            throw new Exception('Le transport IMAP doit être chiffré');
        }
        $flags[] = '/validate-cert';
        return "{{$this->host}:{$this->port}" . implode('', $flags) . "}$folder";
    }

    private function mailboxRoot(): string
    {
        return substr($this->buildConnectionString(), 0, -5);
    }

    /**
     * Obtenir la liste des dossiers
     */
    public function getFolders(): array
    {
        if (!$this->connection) {
            throw new Exception('Pas de connexion IMAP active');
        }
        $root = $this->mailboxRoot();
        $folders = @imap_list($this->connection, $root, '*') ?: [];
        $result = ['INBOX'];
        foreach ($folders as $mailbox) {
            if (str_starts_with($mailbox, $root)) {
                $name = substr($mailbox, strlen($root));
                if ($name !== '' && !in_array($name, $result, true)) {
                    $result[] = $name;
                }
            }
        }
        return $result;
    }

    /**
     * Sélectionner un dossier
     */
    public function selectFolder(string $folder): bool
    {
        if (!$this->connection) {
            throw new Exception('Pas de connexion IMAP active');
        }
        $requested = $folder;
        if (in_array($folder, ['Sent', 'Drafts', 'Trash'], true)) {
            // Créer d'abord un dossier spécial disparu plutôt que sonder un nom absent.
            $this->ensureSpecialFolders();
        }
        $mapping = $this->getSpecialFolders();
        $candidates = isset($mapping[$folder]) ? [$mapping[$folder], $folder] : [$folder];
        $special = [
            'Sent' => ['Sent Items', 'Sent Messages', 'Envoyés'],
            'Drafts' => ['Draft', 'Brouillons'],
            'Trash' => ['Deleted', 'Deleted Items', 'Corbeille'],
        ];
        $candidates = array_unique(array_merge($candidates, $special[$folder] ?? []));
        // Ne sonder que des noms présents sur le serveur : un imap_reopen vers un
        // dossier absent laisse une erreur c-client et peut fermer le flux.
        $known = $this->getFolders();
        $candidates = array_filter($candidates, fn($name) => strtoupper($name) === 'INBOX' || in_array($name, $known, true));
        foreach ($candidates as $candidate) {
            if (@imap_reopen($this->connection, $this->buildConnectionString($candidate))) {
                $this->currentFolder = $candidate;
                return true;
            }
        }
        self::flushImapErrors();
        throw new Exception("Dossier IMAP introuvable : $requested");
    }

    /**
     * Obtenir la liste des messages
     */
    public function getMessages(int $limit = 50, int $offset = 0): array
    {
        if (!$this->connection) {
            throw new Exception('Pas de connexion IMAP active');
        }

        $messageCount = imap_num_msg($this->connection);

        if ($messageCount === 0) {
            return [];
        }

        $start = max(1, $messageCount - $offset - $limit + 1);
        $end = $messageCount - $offset;

        $messages = [];

        for ($i = $end; $i >= $start; $i--) {
            $header = imap_headerinfo($this->connection, $i);
            $overview = imap_fetch_overview($this->connection, $i);
            $uid = imap_uid($this->connection, $i);
            $structure = @imap_fetchstructure($this->connection, $i);

            $messages[] = [
                'uid' => $uid,
                'preview' => $structure ? $this->getPreview($uid, $structure) : '',
                'has_attachments' => $structure ? $this->getAttachments($uid, $structure) !== [] : false,
                'is_reply' => trim((string)($header->in_reply_to ?? '')) !== '',
                'message_id' => $header->message_id ?? '',
                // En-têtes de fil déjà présents dans imap_headerinfo() : le regroupement en
                // conversations (ThreadGrouper) ne coûte aucune requête IMAP de plus.
                'in_reply_to' => SMTPClient::messageIdList((string)($header->in_reply_to ?? ''), 1),
                'references' => SMTPClient::messageIdList((string)($header->references ?? '')),
                'date' => (string)($header->date ?? ($header->MailDate ?? '')),
                'from' => isset($header->from[0]->mailbox, $header->from[0]->host)
                ? $this->decodeHeader($header->from[0]->mailbox . '@' . $header->from[0]->host) : '',
                'from_name' => $this->decodeHeader($header->from[0]->personal ?? ''),
                'to' => isset($header->to[0]) ? $this->decodeHeader($header->to[0]->mailbox . '@' . $header->to[0]->host) : '',
                'subject' => $this->decodeHeader($header->subject ?? '(Pas de sujet)'),
                'size' => $header->Size,
                'seen' => $overview[0]->seen,
                'flagged' => $overview[0]->flagged,
                'recent' => $overview[0]->recent
            ];
        }

        return $messages;
    }

    /**
     * Destinataires (To et Cc) des derniers messages du dossier, sans doublon.
     *
     * Sert à importer le carnet d'adresses depuis les messages envoyés. Seuls
     * les en-têtes sont lus (imap_headerinfo), jamais les corps.
     *
     * @param string $folder Dossier logique (« Sent » est résolu par SPECIAL-USE).
     * @param int    $limit  Nombre de messages lus, les plus récents d'abord.
     * @return list<array{name: string, email: string}> Adresses en minuscules, nom décodé (RFC 2047).
     * @throws Exception si la connexion est absente ou le dossier introuvable
     * @see https://www.php.net/manual/fr/function.imap-headerinfo.php imap_headerinfo()
     */
    public function getRecipientAddresses(string $folder, int $limit = 200): array
    {
        $this->selectFolder($folder);
        $count = imap_num_msg($this->connection);
        $addresses = [];
        for ($number = $count; $number >= 1 && $number > $count - $limit; $number--) {
            $header = @imap_headerinfo($this->connection, $number);
            foreach (array_merge($header->to ?? [], $header->cc ?? []) as $recipient) {
                if (!isset($recipient->mailbox, $recipient->host) || $recipient->host === '.SYNTAX-ERROR.') {
                    continue;
                }
                $email = mb_strtolower($recipient->mailbox . '@' . $recipient->host);
                $addresses[$email] ??= ['name' => $this->decodeHeader($recipient->personal ?? ''), 'email' => $email];
            }
        }
        self::flushImapErrors();
        return array_values($addresses);
    }

    /**
     * Obtenir un message spécifique
     */
    public function getMessage(int $uid): array
    {
        if (!$this->connection) {
            throw new Exception('Pas de connexion IMAP active');
        }

        $sequence = imap_msgno($this->connection, $uid);
        if ($sequence < 1) {
            throw new Exception('Message IMAP introuvable');
        }
        $header = imap_headerinfo($this->connection, $sequence);
        $structure = imap_fetchstructure($this->connection, $sequence);

        $message = [
            'uid' => $uid,
            'message_id' => $header->message_id ?? '',
            'in_reply_to' => SMTPClient::messageIdList((string)($header->in_reply_to ?? ''), 1),
            'references' => SMTPClient::messageIdList((string)($header->references ?? '')),
            'date' => (string)($header->date ?? ($header->MailDate ?? '')),
            'from' => isset($header->from[0]->mailbox, $header->from[0]->host)
                ? $this->decodeHeader($header->from[0]->mailbox . '@' . $header->from[0]->host) : '',
            'from_name' => $this->decodeHeader($header->from[0]->personal ?? ''),
            'to' => [],
            'cc' => [],
            'subject' => $this->decodeHeader($header->subject ?? '(Pas de sujet)'),
            'body' => $this->getMessageBody($uid, $structure),
            'html_body' => $this->getMessageBody($uid, $structure, true),
            'attachments' => $this->getAttachments($uid, $structure)
        ];

        // Destinataires
        if (isset($header->to)) {
            foreach ($header->to as $to) {
                $message['to'][] = $this->decodeHeader($to->mailbox . '@' . $to->host);
            }
        }

        // Copie carbone
        if (isset($header->cc)) {
            foreach ($header->cc as $cc) {
                $message['cc'][] = $this->decodeHeader($cc->mailbox . '@' . $cc->host);
            }
        }

        return $message;
    }

    /**
     * Marquer un message comme lu
     */
    public function markAsRead(int $uid): bool
    {
        if (!$this->connection) {
            throw new Exception('Pas de connexion IMAP active');
        }

        return imap_setflag_full($this->connection, (string)$uid, '\\Seen', ST_UID);
    }

    /**
     * Marquer un message comme non lu
     */
    public function markAsUnread(int $uid): bool
    {
        if (!$this->connection) {
            throw new Exception('Pas de connexion IMAP active');
        }

        return imap_clearflag_full($this->connection, (string)$uid, '\\Seen', ST_UID);
    }

    /**
     * Supprimer un message (déplacer vers Trash)
     */
    public function deleteMessage(int $uid): bool
    {
        if (!$this->connection || imap_msgno($this->connection, $uid) < 1) {
            throw new Exception('Message IMAP introuvable');
        }
        $targetFolder = $this->getSpecialFolders()['Trash'];
        $inTrash = strcasecmp($this->currentFolder, $targetFolder) === 0 || strcasecmp($this->currentFolder, 'Trash') === 0;
        $socket = $this->openUidExpungeConnection();
        try {
            if (!$inTrash) {
                $this->selectTrashForCopy($uid);
            }
            if (!imap_delete($this->connection, (string)$uid, FT_UID)) {
                throw new Exception('Marquage IMAP impossible');
            }
            try {
                $this->imapCommand($socket, 'a004', 'UID EXPUNGE ' . $uid);
            } catch (\Throwable $error) {
                @imap_undelete($this->connection, (string)$uid, FT_UID);
                throw $error;
            }
            return true;
        } finally {
            $this->closeUidExpungeConnection($socket);
        }
    }

    /**
     * Alias de deleteMessage() : déplacement vers la corbeille.
     *
     * @param int $uid UID dans le dossier courant.
     * @return bool Vrai si le message a quitté le dossier.
     */
    public function moveToTrash(int $uid): bool
    {
        return $this->deleteMessage($uid);
    }

    private function openUidExpungeConnection(bool $requireUidplus = true)
    {
        $options = ['verify_peer' => true, 'verify_peer_name' => true,
            'allow_self_signed' => false, 'peer_name' => $this->host, 'SNI_enabled' => true];
        if (!empty($_ENV['MAIL_TLS_CA_FILE'])) {
            $options['cafile'] = $_ENV['MAIL_TLS_CA_FILE'];
        }
        $context = stream_context_create(['ssl' => $options]);
        $scheme = $this->security === 'ssl' ? 'ssl' : 'tcp';
        $stream = @stream_socket_client("$scheme://{$this->host}:{$this->port}", $number, $error, 5, STREAM_CLIENT_CONNECT, $context);
        if (!$stream) {
            throw new Exception('Connexion IMAP sécurisée pour suppression impossible');
        }
        try {
            stream_set_timeout($stream, 8);
            $greeting = fgets($stream, 8192);
            if ($greeting === false || !str_starts_with($greeting, '* OK')) {
                throw new Exception('Accueil IMAP inattendu');
            }
            if ($scheme === 'tcp') {
                $this->imapCommand($stream, 'a000', 'STARTTLS');
                if (!stream_socket_enable_crypto($stream, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    throw new Exception('STARTTLS IMAP impossible');
                }
            }
            $username = $this->imapQuoted($this->username);
            $password = $this->imapQuoted($this->password);
            $this->imapCommand($stream, 'a002', "LOGIN $username $password");
            $capability = $this->imapCommand($stream, 'a006', 'CAPABILITY');
            if ($requireUidplus && !preg_match('/\bUIDPLUS\b/i', $capability)) {
                throw new Exception('Serveur sans UIDPLUS : suppression ciblée indisponible');
            }
            $folder = $this->imapQuoted($this->currentFolder);
            $this->imapCommand($stream, 'a003', "SELECT $folder");
            return $stream;
        } catch (\Throwable $error) {
            fclose($stream);
            throw $error;
        }
    }

    private function imapQuoted(string $value): string
    {
        if (preg_match('/[\x00-\x1f\x7f]/', $value)) {
            throw new Exception('Valeur IMAP invalide');
        }
        return '"' . str_replace(['\\', '"'], ['\\\\', '\"'], $value) . '"';
    }

    private function imapCommand($stream, string $tag, string $command): string
    {
        if (fwrite($stream, "$tag $command\r\n") === false) {
            throw new Exception('Écriture IMAP impossible');
        }
        $response = '';
        for ($lineNumber = 0; $lineNumber < 200; $lineNumber++) {
            $line = fgets($stream, 8192);
            if ($line === false) {
                throw new Exception('Réponse IMAP absente');
            }
            $response .= $line;
            if (str_starts_with($line, $tag . ' ')) {
                if (!preg_match('/^' . preg_quote($tag, '/') . ' OK\b/i', $line)) {
                    throw new Exception('Commande IMAP refusée : ' . $tag);
                }
                return $response;
            }
        }
        throw new Exception('Réponse IMAP trop longue');
    }

    private function closeUidExpungeConnection($stream): void
    {
        @fwrite($stream, "a005 LOGOUT\r\n");
        fclose($stream);
    }

    /** Resolve RFC 6154 special-use flags, with explicit server-specific overrides. */
    public function getSpecialFolders(): array
    {
        if ($this->specialFolders !== null) {
            return $this->specialFolders;
        }
        $found = [];
        $socket = null;
        try {
            $socket = $this->openUidExpungeConnection(false);
            $listing = $this->imapCommand($socket, 'a007', 'LIST "" "*" RETURN (SPECIAL-USE)');
            foreach (preg_split('/\r?\n/', $listing) as $line) {
                if (!preg_match('/^\* LIST \(([^)]*)\) .+? ("[^"]+"|[^\s]+)$/i', $line, $parts)) {
                    continue;
                }
                $name = trim($parts[2], '"');
                $name = str_replace(['\\"', '\\\\'], ['"', '\\'], $name);
                foreach (['Sent' => '\\Sent', 'Drafts' => '\\Drafts', 'Trash' => '\\Trash'] as $kind => $flag) {
                    if (stripos($parts[1], $flag) !== false) {
                        $found[$kind] = $name;
                    }
                }
            }
        } catch (\Throwable $error) {
            // Servers without SPECIAL-USE can use configured or conventional names.
        } finally {
            if ($socket) {
                $this->closeUidExpungeConnection($socket);
            }
        }
        foreach (['Sent', 'Drafts', 'Trash'] as $kind) {
            $explicit = (string)($_ENV['MAIL_FOLDER_' . strtoupper($kind)] ?? '');
            $found[$kind] = $explicit !== '' ? $explicit : ($found[$kind] ?? $kind);
        }
        return $this->specialFolders = $found;
    }

    private function selectTrashForCopy(int $uid): void
    {
        $this->ensureSpecialFolders();
        $folders = $this->getFolders();
        foreach ($this->specialCandidates('Trash') as $name) {
            if (in_array($name, $folders, true) && @imap_mail_copy($this->connection, (string)$uid, $name, CP_UID)) {
                return;
            }
        }
        throw new Exception('Impossible de copier dans la corbeille');
    }

    /**
     * Vider la corbeille (supprimer définitivement tous les messages)
     */
    public function emptyTrash(): bool
    {
        $this->selectFolder('Trash');
        foreach ($this->getMessages(1000, 0) as $message) {
            $this->deleteMessage((int)$message['uid']);
        }
        return true;
    }

    /**
     * Sauvegarder un brouillon
     */
    public function saveDraft(array $draftData): array
    {
        if (!$this->connection) {
            throw new Exception('Pas de connexion IMAP active');
        }
        $id = (string)($draftData['draft_id'] ?? '');
        $oldUid = (int)($draftData['draft_uid'] ?? 0);
        if ($id !== '' && !preg_match('/^[a-f0-9]{32}$/D', $id)) {
            throw new Exception('Identifiant de brouillon invalide');
        }
        if ($oldUid > 0) {
            $this->selectFolder('Drafts');
            if ($id === '' || $this->getDraftId($oldUid) !== $id) {
                throw new Exception('Brouillon à remplacer introuvable');
            }
        }
        if ($id === '') {
            $id = bin2hex(random_bytes(16));
        }
        $email = (new \Symfony\Component\Mime\Email())
            ->from(Session::emailAddressFor($this->username) ?? $this->username)
            ->subject((string)($draftData['subject'] ?? ''))
            ->html((string)($draftData['body'] ?? ''))
            ->text(trim(strip_tags((string)($draftData['body'] ?? ''))));
        foreach (['to', 'cc', 'bcc'] as $field) {
            $addresses = array_filter(array_map('trim', explode(',', (string)($draftData[$field] ?? ''))));
            foreach ($addresses as $address) {
                if (preg_match('/[\r\n]/', $address) || !filter_var($address, FILTER_VALIDATE_EMAIL)) {
                    throw new Exception('Adresse de brouillon invalide');
                }
            }
            if ($addresses) {
                $email->$field(...$addresses);
            }
        }
        $email->getHeaders()->addTextHeader('X-Webmail-Draft-ID', $id);
        // Brouillon de réponse : conserver le fil pour l'envoi final.
        $inReplyTo = SMTPClient::messageIdList((string)($draftData['in_reply_to'] ?? ''), 1);
        if ($inReplyTo !== '') {
            $email->getHeaders()->addIdHeader('In-Reply-To', [trim($inReplyTo, '<>')]);
            $references = SMTPClient::messageIdList(((string)($draftData['references'] ?? '')) . ' ' . $inReplyTo);
            $email->getHeaders()->addIdHeader('References', array_map(fn($id) => trim($id, '<>'), explode(' ', $references)));
        }
        $this->appendSpecial('Drafts', $email->toString(), '\\Draft');
        $this->selectFolder('Drafts');
        $candidates = @imap_search($this->connection, 'ALL', SE_UID) ?: [];
        rsort($candidates, SORT_NUMERIC);
        $newUid = 0;
        foreach (array_slice($candidates, 0, 50) as $candidate) {
            if ($this->getDraftId((int)$candidate) === $id) {
                $newUid = (int)$candidate;
                break;
            }
        }
        if ($newUid < 1) {
            throw new Exception('Brouillon ajouté mais UID introuvable ; vérifier Drafts avant de réessayer');
        }
        if ($oldUid > 0) {
            $socket = $this->openUidExpungeConnection();
            try {
                if (!imap_delete($this->connection, (string)$oldUid, FT_UID)) {
                    throw new Exception('Ancien brouillon non marqué supprimé');
                }
                $this->imapCommand($socket, 'a004', 'UID EXPUNGE ' . $oldUid);
            } finally {
                $this->closeUidExpungeConnection($socket);
            }
        }
        return ['uid' => $newUid, 'id' => $id];
    }

    /**
     * Identifiant X-Draft-ID d'un brouillon, pour le remplacer sans doublon.
     *
     * @param int $uid UID dans le dossier Brouillons.
     * @return string|null Identifiant, ou null si le message est absent ou sans identifiant.
     */
    public function getDraftId(int $uid): ?string
    {
        if ($this->currentFolder !== $this->getSpecialFolders()['Drafts']) {
            $this->selectFolder('Drafts');
        }
        if (imap_msgno($this->connection, $uid) < 1) {
            return null;
        }
        $headers = imap_fetchheader($this->connection, $uid, FT_UID);
        return preg_match('/^X-Webmail-Draft-ID:\s*([a-f0-9]{32})\s*$/mi', $headers, $match) ? $match[1] : null;
    }

    /**
     * Copie le MIME réellement envoyé dans le dossier Envoyés, marqué comme lu.
     *
     * @param string $mime Message complet produit par PHPMailer.
     * @return bool Vrai si l'ajout IMAP a réussi.
     * @throws Exception si la connexion ou le message manque
     */
    public function saveSentMessage(string $mime): bool
    {
        if (!$this->connection || $mime === '') {
            throw new Exception('Message envoyé indisponible pour archivage');
        }
        return $this->appendSpecial('Sent', $mime, '\\Seen');
    }

    /** Noms reconnus pour chaque dossier spécial, nom configuré ou annoncé en premier. */
    private function specialCandidates(string $kind): array
    {
        $alternatives = [
            'Sent' => ['Sent', 'Sent Items', 'Sent Messages', 'Envoyés'],
            'Drafts' => ['Drafts', 'Draft', 'Brouillons'],
            'Trash' => ['Trash', 'Deleted', 'Deleted Items', 'Corbeille'],
        ];
        return array_values(array_unique(array_merge([$this->getSpecialFolders()[$kind] ?? $kind], $alternatives[$kind])));
    }

    /**
     * Créer Sent, Drafts et Trash s'ils n'existent sous aucun nom connu.
     * Un compte neuf (Maildir vide) n'a que INBOX ; sans ces dossiers,
     * l'archivage des envois, les brouillons et la corbeille échouent.
     *
     * @return string[] dossiers créés
     */
    public function ensureSpecialFolders(): array
    {
        if (!$this->connection) {
            throw new Exception('Pas de connexion IMAP active');
        }
        $known = $this->getFolders();
        $created = [];
        foreach (['Sent', 'Drafts', 'Trash'] as $kind) {
            if (array_intersect($this->specialCandidates($kind), $known)) {
                continue;
            }
            $name = $this->getSpecialFolders()[$kind];
            $mailbox = $this->buildConnectionString(mb_convert_encoding($name, 'UTF7-IMAP', 'UTF-8'));
            if (!@imap_createmailbox($this->connection, $mailbox)) {
                self::flushImapErrors();
                throw new Exception("Création du dossier IMAP impossible : $name");
            }
            @imap_subscribe($this->connection, $mailbox);
            $created[] = $name;
        }
        return $created;
    }

    /**
     * Vider les piles d'erreurs et d'alertes de c-client en les journalisant.
     * Sans cela, PHP les affiche en fin de requête (« Notice: PHP Request
     * Shutdown: Mailbox doesn't exist ») lorsque selectFolder ou
     * getFolderCounts sondent un dossier absent, ce qui casse aussi les
     * réponses JSON.
     */
    public static function flushImapErrors(): void
    {
        foreach ((imap_errors() ?: []) as $message) {
            error_log('IMAP : ' . $message);
        }
        foreach ((imap_alerts() ?: []) as $message) {
            error_log('Alerte IMAP : ' . $message);
        }
    }

    private function appendSpecial(string $folder, string $mime, string $flags): bool
    {
        $this->ensureSpecialFolders();
        $known = $this->getFolders();
        foreach ($this->specialCandidates($folder) as $name) {
            if (in_array($name, $known, true) && @imap_append($this->connection, $this->buildConnectionString($name), $mime, $flags)) {
                return true;
            }
        }
        throw new Exception("Archivage IMAP impossible dans $folder");
    }

    /**
     * Construire les flags pour la connexion au dossier
     */
    /**
     * Décoder les en-têtes MIME
     */
    private function decodeHeader(string $header): string
    {
        $decoded = imap_mime_header_decode($header);
        $result = '';

        foreach ($decoded as $part) {
            $charset = $part->charset ?? 'default';
            if ($charset === 'default') {
                $result .= $part->text;
            } else {
                $result .= mb_convert_encoding($part->text, 'UTF-8', $charset);
            }
        }

        return $result;
    }

    /**
     * Décoder le corps du message
     */
    private function decodeBody(string $body, $structure): string
    {
        if ($structure->encoding === 3) { // Base64
            $body = base64_decode($body);
        } elseif ($structure->encoding === 4) { // Quoted-printable
            $body = quoted_printable_decode($body);
        }

        // Conversion de charset si nécessaire
        if (isset($structure->parameters)) {
            foreach ($structure->parameters as $param) {
                if (strtolower($param->attribute) === 'charset') {
                    $body = mb_convert_encoding($body, 'UTF-8', $param->value);
                    break;
                }
            }
        }

        return $body;
    }

    /**
     * Obtenir le corps du message (gestion multipart)
     */
    private function getMessageBody(int $uid, $structure, bool $preferHtml = false): string
    {
        $text = '';
        $html = '';
        foreach ($this->leafParts($structure) as [$section, $part]) {
            if ($this->isAttachment($part)) {
                continue;
            }
            $type = $this->getMimeType($part);
            if ($type !== 'text/plain' && $type !== 'text/html') {
                continue;
            }
            $raw = $section === ''
                ? imap_body($this->connection, $uid, FT_UID | FT_PEEK)
                : imap_fetchbody($this->connection, $uid, $section, FT_UID | FT_PEEK);
            if ($raw === false) {
                continue;
            }
            $content = $this->decodeBody($raw, $part);
            if ($type === 'text/plain' && $text === '') {
                $text = $content;
            } elseif ($type === 'text/html' && $html === '') {
                $html = $content;
            }
        }
        if ($preferHtml) {
            return $html;
        }
        return $text !== '' ? $text : $this->htmlToText($html);
    }

    private function leafParts($structure, string $prefix = ''): array
    {
        if (!isset($structure->parts) || count($structure->parts) === 0) {
            return [[$prefix, $structure]];
        }
        $leaves = [];
        foreach ($structure->parts as $index => $part) {
            $section = $prefix === '' ? (string)($index + 1) : $prefix . '.' . ($index + 1);
            array_push($leaves, ...$this->leafParts($part, $section));
        }
        return $leaves;
    }

    private function isAttachment($part): bool
    {
        if (isset($part->disposition) && strtolower($part->disposition) === 'attachment') {
            return true;
        }
        foreach (array_merge($part->dparameters ?? [], $part->parameters ?? []) as $parameter) {
            if (in_array(strtolower($parameter->attribute), ['filename', 'name'], true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Obtenir le type MIME d'une partie
     */
    private function getMimeType($part): string
    {
        $primaryType = ['TEXT', 'MULTIPART', 'MESSAGE', 'APPLICATION', 'AUDIO', 'IMAGE', 'VIDEO', 'OTHER'];

        $type = $primaryType[$part->type] ?? 'TEXT';
        $subtype = $part->subtype ?? 'PLAIN';

        return strtolower($type . '/' . $subtype);
    }

    /**
     * Convertir HTML simple en texte
     */
    /**
     * Extrait d'environ 120 caractères pour la liste des messages.
     * Lit seulement la première partie texte (FT_PEEK : le message reste non
     * lu) et ignore les parties de plus de 256 Kio pour garder la liste rapide.
     */
    public function getPreview(int $uid, $structure, int $length = 120): string
    {
        $candidate = null;
        foreach ($this->leafParts($structure) as [$section, $part]) {
            if ($this->isAttachment($part)) {
                continue;
            }
            $type = $this->getMimeType($part);
            if ($type === 'text/plain') {
                $candidate = [$section, $part, false];
                break;
            }
            if ($type === 'text/html' && $candidate === null) {
                $candidate = [$section, $part, true];
            }
        }
        if ($candidate === null || (int)($candidate[1]->bytes ?? 0) > 262144) {
            return '';
        }
        [$section, $part, $isHtml] = $candidate;
        $raw = $section === ''
            ? @imap_body($this->connection, $uid, FT_UID | FT_PEEK)
            : @imap_fetchbody($this->connection, $uid, $section, FT_UID | FT_PEEK);
        if ($raw === false || $raw === '') {
            return '';
        }
        $text = $this->decodeBody($raw, $part);
        if ($isHtml) {
            $text = $this->htmlToText(preg_replace('#<(style|script|head)\b[^>]*>.*?</\1>#is', '', $text) ?? '');
        }
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        if (mb_strlen($text) > $length) {
            $text = rtrim(mb_substr($text, 0, $length - 1)) . '…';
        }
        return $text;
    }

    private function htmlToText(string $html): string
    {
        // Remplacer les <br> par des retours à la ligne
        $html = preg_replace('/<br\s*\/?>/i', "\n", $html);
        $html = preg_replace('/<\/p>/i', "\n\n", $html);

        // Supprimer les balises HTML
        $text = strip_tags($html);

        // Décoder les entités HTML
        $text = html_entity_decode($text, ENT_QUOTES, 'UTF-8');

        return trim($text);
    }

    /**
     * Obtenir les pièces jointes
     */
    private function getAttachments(int $uid, $structure): array
    {
        $attachments = [];
        foreach ($this->leafParts($structure) as [$section, $part]) {
            if (!$this->isAttachment($part) || $section === '') {
                continue;
            }
            $filename = 'piece-jointe-' . $section;
            foreach (array_merge($part->dparameters ?? [], $part->parameters ?? []) as $parameter) {
                if (in_array(strtolower($parameter->attribute), ['filename', 'name'], true)) {
                    $filename = $this->decodeHeader($parameter->value);
                    break;
                }
            }
            $attachments[] = [
                'filename' => $filename,
                'size' => (int)($part->bytes ?? 0),
                'type' => $this->getMimeType($part),
                'part' => $section,
            ];
        }
        return $attachments;
    }

    /**
     * Contenu décodé d'une pièce jointe du message.
     *
     * @param int    $uid        UID dans le dossier courant.
     * @param string $partNumber Numéro de partie MIME, vérifié (1, 2.1…).
     * @return array{filename: string, bytes: string}
     * @throws Exception si la partie est invalide, introuvable ou dépasse 25 Mo
     */
    public function getAttachment(int $uid, string $partNumber): array
    {
        if (!preg_match('/^[1-9][0-9]*(?:\.[1-9][0-9]*)*$/D', $partNumber)) {
            throw new Exception('Partie MIME invalide');
        }
        $message = $this->getMessage($uid);
        foreach ($message['attachments'] as $attachment) {
            if ($attachment['part'] === $partNumber) {
                $raw = imap_fetchbody($this->connection, $uid, (string)$partNumber, FT_UID | FT_PEEK);
                if ($raw === false) {
                    throw new Exception('Pièce jointe introuvable');
                }
                $structure = imap_fetchstructure($this->connection, imap_msgno($this->connection, $uid));
                $part = $this->structurePart($structure, (string)$partNumber);
                if (!$part) {
                    throw new Exception('Partie MIME introuvable');
                }
                $bytes = $part->encoding === 3 ? base64_decode($raw, true)
                    : ($part->encoding === 4 ? quoted_printable_decode($raw) : $raw);
                if ($bytes === false || strlen($bytes) > 25 * 1024 * 1024) {
                    throw new Exception('Pièce jointe invalide ou trop volumineuse');
                }
                return ['filename' => $attachment['filename'], 'bytes' => $bytes];
            }
        }
        throw new Exception('Pièce jointe introuvable');
    }

    private function structurePart($structure, string $section)
    {
        $part = $structure;
        foreach (explode('.', $section) as $component) {
            $index = (int)$component - 1;
            if ($index < 0 || !isset($part->parts[$index])) {
                return null;
            }
            $part = $part->parts[$index];
        }
        return $part;
    }

    /**
     * Rechercher des messages
     */
    public function search(string $criteria): array
    {
        if (!$this->connection) {
            throw new Exception('Pas de connexion IMAP active');
        }

        $results = imap_search($this->connection, $criteria, SE_UID);

        if (!$results) {
            return [];
        }

        $messages = [];
        foreach ($results as $uid) {
            $messages[] = $this->getMessage($uid);
        }

        return $messages;
    }

    /**
     * Compter le nombre de messages dans un dossier
     */
    public function getMessageCount(string $folderName = null): int
    {
        if (!$this->connection) {
            throw new Exception('Pas de connexion IMAP active');
        }

        $currentFolder = $this->currentFolder;

        if ($folderName && $folderName !== $this->currentFolder) {
            $this->selectFolder($folderName);
        }

        $mailbox_info = imap_mailboxmsginfo($this->connection);
        $count = $mailbox_info ? $mailbox_info->Nmsgs : 0;

        // Restaurer le dossier précédent si nécessaire
        if ($folderName && $folderName !== $currentFolder) {
            $this->selectFolder($currentFolder);
        }

        return $count;
    }

    /**
     * Obtenir le nombre de messages pour tous les dossiers principaux
     */
    public function getFolderCounts(): array
    {
        $counts = [];
        $folders = ['INBOX', 'Sent', 'Trash', 'Drafts'];

        foreach ($folders as $folder) {
            try {
                $counts[$folder] = $this->getMessageCount($folder);
            } catch (Exception $e) {
                // Si le dossier n'existe pas, mettre 0
                $counts[$folder] = 0;
            }
        }

        return $counts;
    }

    /**
     * Recherche avancée d'emails
     *
     * @param string $query Terme de recherche
     * @param string $type Type de recherche (all, subject, from, to, body)
     * @return array Liste des messages trouvés
     */
    public function searchMessages(string $query, string $type = 'all'): array
    {
        if (!$this->connection) {
            throw new Exception('Pas de connexion IMAP active');
        }

        // Échapper les valeurs avant construction des chaînes IMAP.
        $query = str_replace(["\\", '"', "\r", "\n"], ["\\\\", '\"', '', ''], $query);
        // c-client (imap_search) ne connaît pas l'opérateur OR d'IMAP4 :
        // la recherche « tout » est l'union de recherches champ par champ.
        $fields = [
            'subject' => ['SUBJECT'], 'from' => ['FROM'], 'to' => ['TO'], 'body' => ['BODY'],
        ][strtolower($type)] ?? ['SUBJECT', 'FROM', 'TO', 'BODY'];
        $results = [];
        foreach ($fields as $field) {
            foreach ((@imap_search($this->connection, $field . ' "' . $query . '"', SE_UID, 'UTF-8') ?: []) as $uid) {
                $results[(int)$uid] = (int)$uid;
            }
        }
        self::flushImapErrors();
        if (!$results) {
            return [];
        }
        krsort($results, SORT_NUMERIC);
        $results = array_values($results);

        // Limiter les résultats pour éviter la surcharge
        $results = array_slice($results, 0, 100);

        $messages = [];
        foreach ($results as $uid) {
            try {
                $messages[] = $this->getMessage($uid);
            } catch (Exception $e) {
                // Ignorer les messages qui causent des erreurs
                continue;
            }
        }

        return $messages;
    }

    /**
     * Fermer la connexion
     */
    public function disconnect(): void
    {
        if ($this->connection) {
            self::flushImapErrors();
            try {
                // use silence operator to avoid warnings on invalid connections
                @imap_close($this->connection);
            } catch (\Throwable $e) {
                // ignore errors when closing
            }
            $this->connection = null;
        }
    }

    /**
     * Destructeur
     */
    public function __destruct()
    {
        $this->disconnect();
    }
}
