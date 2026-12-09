<?php

declare(strict_types=1);

namespace Freddy\Webmail;

/**
 * Regroupe les messages d'une page de liste en conversations.
 *
 * Deux messages appartiennent à la même conversation si :
 * 1. l'un cite l'autre dans References ou In-Reply-To (RFC 5322 §3.6.4),
 *    directement ou par un ancêtre commun, même absent de la page ;
 * 2. à défaut, ils partagent le même sujet normalisé et au moins l'un d'eux
 *    est une réponse (« Re: », « TR: »… ou In-Reply-To présent). Deux messages
 *    sans lien qui s'appellent tous deux « Réunion » restent donc séparés.
 *
 * C'est une version simplifiée de l'algorithme de Jamie Zawinski, aussi décrit
 * par la commande IMAP THREAD=REFERENCES : union-find sur les identifiants, sans
 * construire l'arbre parent/enfant, puisque l'interface affiche un fil plat.
 * Le calcul est en O(n × r) pour n messages de r références : négligeable pour
 * les pages de 25 à 100 messages, et il ne demande aucune requête IMAP en plus.
 *
 * @see https://www.jwz.org/doc/threading.html Algorithme de référence
 * @see https://www.rfc-editor.org/rfc/rfc5256#section-2.1 Sujet de base (IMAP SORT/THREAD)
 * @see https://www.rfc-editor.org/rfc/rfc5322#section-3.6.4 Message-ID, In-Reply-To, References
 */
final class ThreadGrouper
{
    /** Préfixes de réponse ou de transfert retirés du sujet (français et anglais courants). */
    private const PREFIX = '/^\s*(?:(?:re|ré|réf|aw|sv|fw|fwd|tr|transf)\s*(?:\[\d+\])?\s*:\s*)+/iu';

    /** @var array<string, string> Parent de chaque nœud de l'union-find. */
    private array $parent = [];

    /**
     * Regroupe les messages en conversations, la plus récente en premier.
     *
     * L'ordre d'entrée (le plus récent d'abord, celui d'IMAPClient::getMessages())
     * est conservé dans chaque conversation et entre conversations.
     *
     * @param list<array<string, mixed>> $messages Résumés avec uid, message_id,
     *        in_reply_to, references, subject, seen.
     * @return list<array{latest: array<string, mixed>, messages: list<array<string, mixed>>, count: int, unread: int}>
     */
    public static function group(array $messages): array
    {
        return (new self())->build($messages);
    }

    /**
     * Sujet de base : sans préfixes de réponse, espaces réduites, en minuscules.
     *
     * @param string $subject Sujet décodé (RFC 2047 déjà appliquée).
     * @return string Clé de comparaison ; vide si le sujet est vide.
     * @see https://www.rfc-editor.org/rfc/rfc5256#section-2.1
     */
    public static function baseSubject(string $subject): string
    {
        $subject = preg_replace(self::PREFIX, '', $subject) ?? $subject;
        $subject = preg_replace('/\s+/u', ' ', $subject) ?? $subject;
        return mb_strtolower(trim($subject));
    }

    /**
     * Vrai si le sujet porte un préfixe de réponse ou de transfert.
     *
     * @param string $subject Sujet décodé.
     */
    public static function isReplySubject(string $subject): bool
    {
        return preg_match(self::PREFIX, $subject) === 1;
    }

    /**
     * @param list<array<string, mixed>> $messages
     * @return list<array{latest: array<string, mixed>, messages: list<array<string, mixed>>, count: int, unread: int}>
     */
    private function build(array $messages): array
    {
        foreach ($messages as $index => $message) {
            $this->linkReferences("m{$index}", $message);
        }
        $this->linkSubjects($messages);

        $threads = [];
        foreach ($messages as $index => $message) {
            $root = $this->find("m{$index}");
            $threads[$root] ??= ['latest' => $message, 'messages' => [], 'count' => 0, 'unread' => 0];
            $threads[$root]['messages'][] = $message;
            $threads[$root]['count']++;
            $threads[$root]['unread'] += empty($message['seen']) ? 1 : 0;
        }
        return array_values($threads);
    }

    /**
     * Relie le message à son propre Message-ID et à tous ceux qu'il cite.
     *
     * Les identifiants sont des nœuds à part entière : deux réponses au même
     * message absent de la page se retrouvent ainsi dans la même conversation.
     *
     * @param string               $node    Nœud du message (« m » + rang).
     * @param array<string, mixed> $message Résumé du message.
     */
    private function linkReferences(string $node, array $message): void
    {
        $ids = array_merge(
            self::ids((string)($message['message_id'] ?? '')),
            self::ids((string)($message['references'] ?? '')),
            self::ids((string)($message['in_reply_to'] ?? ''))
        );
        foreach ($ids as $id) {
            $this->union($node, 'id' . $id);
        }
    }

    /**
     * Repli sur le sujet pour les messages sans en-têtes de fil exploitables.
     *
     * @param list<array<string, mixed>> $messages
     */
    private function linkSubjects(array $messages): void
    {
        $bySubject = [];
        foreach ($messages as $index => $message) {
            $subject = (string)($message['subject'] ?? '');
            $base = self::baseSubject($subject);
            if ($base === '') {
                continue;
            }
            $bySubject[$base]['nodes'][] = "m{$index}";
            $isReply = self::isReplySubject($subject) || trim((string)($message['in_reply_to'] ?? '')) !== '';
            $bySubject[$base]['reply'] = ($bySubject[$base]['reply'] ?? false) || $isReply;
        }
        foreach ($bySubject as $group) {
            if ($group['reply'] && count($group['nodes']) > 1) {
                foreach (array_slice($group['nodes'], 1) as $node) {
                    $this->union($group['nodes'][0], $node);
                }
            }
        }
    }

    /**
     * Identifiants « <…@…> » en minuscules (la comparaison ignore la casse du domaine).
     *
     * @return list<string>
     */
    private static function ids(string $value): array
    {
        preg_match_all('/<[^<>\s@]+@[^<>\s@]+>/', $value, $matches);
        return array_map('strtolower', $matches[0]);
    }

    /**
     * Racine de l'ensemble du nœud, avec compression de chemin.
     *
     * @see https://fr.wikipedia.org/wiki/Union-find Structure union-find
     */
    private function find(string $node): string
    {
        $this->parent[$node] ??= $node;
        while ($this->parent[$node] !== $node) {
            $this->parent[$node] = $this->parent[$this->parent[$node]];
            $node = $this->parent[$node];
        }
        return $node;
    }

    /**
     * Réunit deux ensembles. La racine d'un message (« m… ») est préférée à celle
     * d'un identifiant, et le rang le plus petit (le plus récent) l'emporte :
     * la clé de chaque conversation reste ainsi stable et lisible.
     */
    private function union(string $first, string $second): void
    {
        $a = $this->find($first);
        $b = $this->find($second);
        if ($a === $b) {
            return;
        }
        if (self::rank($b) < self::rank($a)) {
            [$a, $b] = [$b, $a];
        }
        $this->parent[$b] = $a;
    }

    /**
     * Ordre de préférence d'une racine : messages par rang, puis identifiants.
     */
    private static function rank(string $node): int
    {
        return str_starts_with($node, 'm') ? (int)substr($node, 1) : PHP_INT_MAX;
    }
}
