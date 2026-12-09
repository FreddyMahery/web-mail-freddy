<?php

declare(strict_types=1);

namespace Freddy\Webmail\Tests;

use Freddy\Webmail\ThreadGrouper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Regroupement en conversations : en-têtes de fil, repli sur le sujet, ordre et compteurs.
 */
final class ThreadGrouperTest extends TestCase
{
    /**
     * Résumé de message minimal, comme IMAPClient::getMessages().
     *
     * @return array<string, mixed>
     */
    private static function message(int $uid, string $subject, string $id, string $replyTo = '', string $references = '', bool $seen = true): array
    {
        return [
            'uid' => $uid, 'subject' => $subject, 'message_id' => $id,
            'in_reply_to' => $replyTo, 'references' => $references, 'seen' => $seen,
        ];
    }

    /** @param list<array{messages: list<array<string, mixed>>}> $threads */
    private static function uids(array $threads): array
    {
        return array_map(static fn(array $t): array => array_column($t['messages'], 'uid'), $threads);
    }

    public function testRepliesJoinTheirThreadNewestFirst(): void
    {
        $threads = ThreadGrouper::group([
            self::message(5, 'Re: Budget', '<5@x.test>', '<3@x.test>', '<1@x.test> <3@x.test>'),
            self::message(4, 'Planning', '<4@x.test>', '', '', false),
            self::message(3, 'Re: Budget', '<3@x.test>', '<1@x.test>', '<1@x.test>', false),
            self::message(1, 'Budget', '<1@x.test>'),
        ]);

        $this->assertSame([[5, 3, 1], [4]], self::uids($threads));
        $this->assertSame(5, $threads[0]['latest']['uid']);
        $this->assertSame([3, 1], [$threads[0]['count'], $threads[0]['unread']]);
        $this->assertSame([1, 1], [$threads[1]['count'], $threads[1]['unread']]);
    }

    public function testSiblingsShareAnAncestorMissingFromThePage(): void
    {
        $threads = ThreadGrouper::group([
            self::message(9, 'Autre sujet', '<9@x.test>', '<parent@x.test>'),
            self::message(8, 'Re: Question', '<8@x.test>', '', '<PARENT@X.test>'),
        ]);
        $this->assertSame([[9, 8]], self::uids($threads), 'identifiants comparés sans tenir compte de la casse');
    }

    public function testSubjectFallbackNeedsAReply(): void
    {
        $threads = ThreadGrouper::group([
            self::message(3, 'TR : Réunion', '<3@x.test>'),
            self::message(2, 'Réunion', '<2@x.test>'),
            self::message(1, 'Note', '<1@x.test>'),
            self::message(0, 'Note', '<0@x.test>'),
        ]);
        $this->assertSame([[3, 2], [1], [0]], self::uids($threads), 'deux « Note » sans réponse restent séparés');
    }

    public function testMessagesWithoutSubjectOrIdsStayAlone(): void
    {
        $threads = ThreadGrouper::group([
            self::message(2, '', ''),
            self::message(1, 'Re:', ''),
        ]);
        $this->assertSame([[2], [1]], self::uids($threads));
    }

    public function testEmptyPage(): void
    {
        $this->assertSame([], ThreadGrouper::group([]));
    }

    #[DataProvider('subjects')]
    public function testBaseSubject(string $subject, string $expected): void
    {
        $this->assertSame($expected, ThreadGrouper::baseSubject($subject));
    }

    /** @return array<string, array{string, string}> */
    public static function subjects(): array
    {
        return [
            'réponse' => ['Re: Budget', 'budget'],
            'imbriqué' => ['RE: Fwd: re:  Budget   2027', 'budget 2027'],
            'français' => ['TR : Réf: Budget', 'budget'],
            'numéroté' => ['Re[2]: Budget', 'budget'],
            'sans préfixe' => ['Recette du jour', 'recette du jour'],
        ];
    }

    public function testHundredMessagePageIsFast(): void
    {
        $messages = [];
        for ($uid = 100; $uid > 0; $uid--) {
            $root = intdiv($uid, 5) * 5;
            $messages[] = self::message($uid, 'Re: Fil ' . $root, "<{$uid}@x.test>", "<{$root}@x.test>", "<{$root}@x.test>");
        }
        $start = hrtime(true);
        $threads = ThreadGrouper::group($messages);
        $this->assertLessThan(50, (hrtime(true) - $start) / 1e6, 'moins de 50 ms pour 100 messages');
        $this->assertCount(21, $threads);
    }
}
