<?php

namespace Freddy\Webmail;

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use PHPMailer\PHPMailer\Exception;

/**
 * Client SMTP pour l'envoi d'emails
 */
class SMTPClient
{
    private $host;
    private $port;
    private $security;
    private $username;
    private $password;
    private $authRequired;
    private ?string $lastMimeMessage = null;

    /**
     * Prépare l'envoi SMTP (aucune connexion réseau ici).
     *
     * @param string $host         Serveur SMTP.
     * @param int    $port         587 (STARTTLS) ou 465 (TLS implicite).
     * @param string $security     « starttls »/« tls » ou « ssl » ; tout autre transport est refusé à l'envoi.
     * @param bool   $authRequired Authentification SMTP obligatoire.
     * @see https://github.com/PHPMailer/PHPMailer PHPMailer
     */
    public function __construct(
        string $host,
        int $port = 587,
        string $security = 'starttls',
        bool $authRequired = true
    ) {
        $this->host = $host;
        $this->port = $port;
        $this->security = strtolower($security);
        $this->authRequired = $authRequired;
    }

    /**
     * Configurer l'authentification
     */
    public function setAuth(string $username, string $password): void
    {
        $this->username = $username;
        $this->password = $password;
    }

    /**
     * Envoyer un email
     */
    public function sendMail(array $mailData): bool
    {
        $mail = new PHPMailer(true);

        try {
            // Configuration serveur
            $mail->isSMTP();
            $mail->Host = $this->host;
            $mail->CharSet = 'UTF-8';
            $mail->Port = $this->port;

            // Authentification
            if ($this->authRequired) {
                $mail->SMTPAuth = true;
                $mail->Username = $this->username;
                $mail->Password = $this->password;
            }

            // Sécurité
            switch ($this->security) {
                case 'ssl':
                    $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
                    break;
                case 'starttls':
                case 'tls':
                    $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
                    break;
                default:
                    throw new Exception('Le transport SMTP doit être chiffré');
            }

            // Options de debug en développement
            if (($_ENV['APP_DEBUG'] ?? 'false') === 'true') {
                $mail->SMTPDebug = SMTP::DEBUG_SERVER;
            }

            $caFile = $_ENV['MAIL_TLS_CA_FILE'] ?? '';
            if ($caFile !== '') {
                if (!is_file($caFile) || !is_readable($caFile)) {
                    throw new Exception('Autorité TLS configurée introuvable');
                }
                $mail->SMTPOptions = ['ssl' => ['cafile' => $caFile, 'verify_peer' => true, 'verify_peer_name' => true]];
            }

            // Expéditeur
            $fromEmail = $mailData['from']['email'] ?? $this->username;
            $fromName = $mailData['from']['name'] ?? '';
            $mail->setFrom($fromEmail, $fromName);
            // Sous `php -S`, PHPMailer déduit son nom d'hôte de SERVER_NAME
            // (souvent 0.0.0.0) : Message-ID et EHLO invalides. Utiliser le
            // domaine de l'expéditeur.
            $fromDomain = substr((string)strrchr($fromEmail, '@'), 1);
            if (filter_var($fromDomain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) && str_contains($fromDomain, '.')) {
                $mail->Hostname = $fromDomain;
            }

            // Destinataires
            if (isset($mailData['to'])) {
                foreach ($mailData['to'] as $recipient) {
                    if (is_string($recipient)) {
                        $mail->addAddress($recipient);
                    } else {
                        $mail->addAddress($recipient['email'], $recipient['name'] ?? '');
                    }
                }
            }

            // Copie carbone
            if (isset($mailData['cc'])) {
                foreach ($mailData['cc'] as $recipient) {
                    if (is_string($recipient)) {
                        $mail->addCC($recipient);
                    } else {
                        $mail->addCC($recipient['email'], $recipient['name'] ?? '');
                    }
                }
            }

            // Copie carbone cachée
            if (isset($mailData['bcc'])) {
                foreach ($mailData['bcc'] as $recipient) {
                    if (is_string($recipient)) {
                        $mail->addBCC($recipient);
                    } else {
                        $mail->addBCC($recipient['email'], $recipient['name'] ?? '');
                    }
                }
            }

            // Répondre à
            if (isset($mailData['reply_to'])) {
                $replyTo = $mailData['reply_to'];
                if (is_string($replyTo)) {
                    $mail->addReplyTo($replyTo);
                } else {
                    $mail->addReplyTo($replyTo['email'], $replyTo['name'] ?? '');
                }
            }

            // Fil de discussion (réponses)
            $inReplyTo = self::messageIdList((string)($mailData['in_reply_to'] ?? ''), 1);
            if ($inReplyTo !== '') {
                $mail->addCustomHeader('In-Reply-To', $inReplyTo);
                $references = self::messageIdList(trim(($mailData['references'] ?? '') . ' ' . $inReplyTo));
                $mail->addCustomHeader('References', $references);
            }

            // Sujet et contenu
            $mail->Subject = $mailData['subject'] ?? '';

            // Déterminer si le contenu est HTML
            if (isset($mailData['html']) && $mailData['html']) {
                $mail->isHTML(true);
                $mail->Body = $mailData['body'] ?? '';
                $mail->AltBody = $mailData['alt_body'] ?? trim(html_entity_decode(strip_tags(str_replace(['</p>', '<br>', '<br/>'], "\n", $mail->Body)), ENT_QUOTES, 'UTF-8'));
            } else {
                $mail->isHTML(false);
                $mail->Body = $mailData['body'] ?? '';
            }

            // Pièces jointes
            if (isset($mailData['attachments'])) {
                foreach ($mailData['attachments'] as $attachment) {
                    if (is_string($attachment)) {
                        $mail->addAttachment($attachment);
                    } else {
                        $mail->addAttachment(
                            $attachment['path'],
                            $attachment['name'] ?? '',
                            $attachment['encoding'] ?? 'base64',
                            $attachment['type'] ?? ''
                        );
                    }
                }
            }

            // Envoyer
            $result = $mail->send();
            $this->lastMimeMessage = $result ? $mail->getSentMIMEMessage() : null;

            if ($result) {
                return true;
            } else {
                throw new Exception('Erreur lors de l\'envoi: ' . $mail->ErrorInfo);
            }
        } catch (Exception $e) {
            throw new Exception('Erreur SMTP: ' . $e->getMessage());
        }
    }

    /**
     * Normaliser une liste d'identifiants de message (In-Reply-To, References).
     * Ne garde que des « <gauche@droite> » sans espace ni caractère de contrôle,
     * les $max derniers, séparés par une espace : aucune injection d'en-tête.
     */
    public static function messageIdList(string $value, int $max = 20): string
    {
        preg_match_all('/<[^<>\s@]+@[^<>\s@]+>/', $value, $matches);
        $ids = array_values(array_unique($matches[0]));
        return implode(' ', array_slice($ids, -$max));
    }

    /**
     * MIME complet du dernier message envoyé, pour la copie dans Envoyés.
     *
     * @return string|null null si rien n'a encore été envoyé.
     */
    public function getLastMimeMessage(): ?string
    {
        return $this->lastMimeMessage;
    }

    /**
     * Envoyer un email simple
     */
    public function sendSimple(
        string $to,
        string $subject,
        string $body,
        string $from = null,
        bool $isHtml = false
    ): bool {
        $mailData = [
            'to' => [$to],
            'subject' => $subject,
            'body' => $body,
            'html' => $isHtml
        ];

        if ($from) {
            $mailData['from'] = ['email' => $from];
        }

        return $this->sendMail($mailData);
    }

    /**
     * Créer un email de réponse
     */
    public function createReply(array $originalMessage, string $body, bool $replyAll = false): array
    {
        $replyData = [
            'subject' => 'Re: ' . preg_replace('/^Re:\s*/i', '', $originalMessage['subject']),
            'body' => $body,
            'to' => [$originalMessage['from']],
            'html' => false
        ];

        // Si c'est une réponse à tous
        if ($replyAll) {
            // Ajouter les autres destinataires en CC
            if (isset($originalMessage['to']) && is_array($originalMessage['to'])) {
                foreach ($originalMessage['to'] as $recipient) {
                    if ($recipient !== $this->username) {
                        $replyData['cc'][] = $recipient;
                    }
                }
            }

            if (isset($originalMessage['cc']) && is_array($originalMessage['cc'])) {
                foreach ($originalMessage['cc'] as $recipient) {
                    if ($recipient !== $this->username) {
                        $replyData['cc'][] = $recipient;
                    }
                }
            }
        }

        return $replyData;
    }

    /**
     * Créer un email de transfert
     */
    public function createForward(array $originalMessage, string $to, string $body = ''): array
    {
        $forwardSubject = 'Fwd: ' . preg_replace('/^Fwd:\s*/i', '', $originalMessage['subject']);

        $forwardBody = $body . "\n\n";
        $forwardBody .= "---------- Message transféré ----------\n";
        $forwardBody .= "De: " . $originalMessage['from'] . "\n";
        $forwardBody .= "Date: " . $originalMessage['date'] . "\n";
        $forwardBody .= "Sujet: " . $originalMessage['subject'] . "\n";
        $forwardBody .= "À: " . implode(', ', $originalMessage['to']) . "\n\n";
        $forwardBody .= $originalMessage['body'];

        return [
            'to' => [$to],
            'subject' => $forwardSubject,
            'body' => $forwardBody,
            'html' => false
        ];
    }

    /**
     * Valider une adresse email
     */
    public static function validateEmail(string $email): bool
    {
        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    /**
     * Valider plusieurs adresses email
     */
    public static function validateEmails(array $emails): array
    {
        $valid = [];
        $invalid = [];

        foreach ($emails as $email) {
            $cleanEmail = trim($email);
            if (self::validateEmail($cleanEmail)) {
                $valid[] = $cleanEmail;
            } else {
                $invalid[] = $cleanEmail;
            }
        }

        return ['valid' => $valid, 'invalid' => $invalid];
    }

    /**
     * Parser une liste d'emails séparés par des virgules
     */
    public static function parseEmailList(string $emailList): array
    {
        $emails = array_map('trim', explode(',', $emailList));
        return array_filter($emails, function ($email) {
            return !empty($email);
        });
    }
}
