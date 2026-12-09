<?php

namespace Freddy\Webmail\Tests;

use Freddy\Webmail\SMTPClient;
use PHPUnit\Framework\TestCase;

final class MessageIdListTest extends TestCase
{
    public function testKeepsOnlyWellFormedIdsInOrder(): void
    {
        $value = '<a@lab.test> junk <b@lab.test>  <a@lab.test> <pas-d-arobase> <c@lab.test>';
        self::assertSame('<a@lab.test> <b@lab.test> <c@lab.test>', SMTPClient::messageIdList($value));
    }

    public function testHeaderInjectionIsImpossible(): void
    {
        $value = "<a@lab.test>\r\nBcc: victime@lab.test <b@lab.test\r\n>";
        $list = SMTPClient::messageIdList($value);
        self::assertSame('<a@lab.test>', $list);
        self::assertStringNotContainsString("\n", $list);
    }

    public function testLimitKeepsMostRecentIds(): void
    {
        self::assertSame('<c@x.test>', SMTPClient::messageIdList('<a@x.test> <b@x.test> <c@x.test>', 1));
        self::assertSame('<b@x.test> <c@x.test>', SMTPClient::messageIdList('<a@x.test> <b@x.test> <c@x.test>', 2));
        self::assertSame('', SMTPClient::messageIdList(''));
    }
}
