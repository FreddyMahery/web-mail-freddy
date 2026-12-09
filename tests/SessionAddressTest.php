<?php

namespace Freddy\Webmail\Tests;

use Freddy\Webmail\Session;
use PHPUnit\Framework\TestCase;

final class SessionAddressTest extends TestCase
{
    private array $env;

    protected function setUp(): void
    {
        $this->env = $_ENV;
    }

    protected function tearDown(): void
    {
        $_ENV = $this->env;
    }

    public function testFullAddressIsKept(): void
    {
        $_ENV['MAIL_DEFAULT_DOMAIN'] = 'autre.test';
        self::assertSame('alice@lab.test', Session::emailAddressFor(' alice@lab.test '));
    }

    public function testShortLoginUsesDefaultDomain(): void
    {
        $_ENV['MAIL_DEFAULT_DOMAIN'] = '@lab.test';
        self::assertSame('alice@lab.test', Session::emailAddressFor('alice'));
    }

    public function testShortLoginWithoutDomainIsRejected(): void
    {
        $_ENV['MAIL_DEFAULT_DOMAIN'] = '';
        self::assertNull(Session::emailAddressFor('alice'));
    }

    public function testInvalidAddressIsRejected(): void
    {
        $_ENV['MAIL_DEFAULT_DOMAIN'] = 'lab.test';
        self::assertNull(Session::emailAddressFor("alice\r\nBcc: x@lab.test"));
        self::assertNull(Session::emailAddressFor('a b@lab.test'));
    }
}
