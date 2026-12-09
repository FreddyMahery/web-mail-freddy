<?php

declare(strict_types=1);

namespace Freddy\Webmail\Tests;

use Freddy\Webmail\AddressBook;
use Freddy\Webmail\Database;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Carnet d'adresses : isolement par propriétaire, validation, recherche, import.
 */
final class AddressBookTest extends TestCase
{
    private string $directory;
    private AddressBook $book;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/contacts-' . bin2hex(random_bytes(4));
        $this->book = new AddressBook(Database::open($this->directory . '/base.sqlite'));
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->directory . '/*') ?: []);
        @rmdir($this->directory);
    }

    public function testAddNormalisesAndListsSortedByName(): void
    {
        $this->book->add('Alice@Demo.test', ['name' => '  Zoé Petit ', 'email' => ' ZOE@Exemple.TEST ']);
        $this->book->add('alice@demo.test', ['name' => 'Bob Durand', 'email' => 'bob@demo.test', 'notes' => "Ligne 1\r\nLigne 2"]);

        $contacts = $this->book->all('alice@demo.test');
        $this->assertSame(['Bob Durand', 'Zoé Petit'], array_column($contacts, 'name'));
        $this->assertSame('zoe@exemple.test', $contacts[1]['email']);
        $this->assertSame("Ligne 1\nLigne 2", $contacts[0]['notes']);
    }

    public function testEachOwnerOnlySeesAndChangesOwnContacts(): void
    {
        $contact = $this->book->add('alice@demo.test', ['email' => 'claire@exemple.test']);

        $this->assertSame([], $this->book->all('bob@demo.test'));
        $this->assertFalse($this->book->delete('bob@demo.test', $contact['id']));
        $this->expectException(InvalidArgumentException::class);
        $this->book->update('bob@demo.test', $contact['id'], ['email' => 'pirate@exemple.test']);
    }

    public function testDuplicateAddressIsRefused(): void
    {
        $this->book->add('alice@demo.test', ['email' => 'bob@demo.test']);
        $this->expectExceptionMessage('Ce contact existe déjà.');
        $this->book->add('alice@demo.test', ['email' => 'BOB@demo.test']);
    }

    public function testUpdateKeepsAddressesUnique(): void
    {
        $this->book->add('alice@demo.test', ['email' => 'bob@demo.test']);
        $claire = $this->book->add('alice@demo.test', ['email' => 'claire@exemple.test']);

        $this->book->update('alice@demo.test', $claire['id'], ['name' => 'Claire', 'email' => 'claire@exemple.test']);
        $this->assertSame('Claire', $this->book->all('alice@demo.test', 'claire')[0]['name']);

        $this->expectExceptionMessage('Une autre fiche utilise déjà cette adresse.');
        $this->book->update('alice@demo.test', $claire['id'], ['email' => 'bob@demo.test']);
    }

    /**
     * @param array<string, string> $fields
     */
    #[DataProvider('invalidContacts')]
    public function testInvalidContactsAreRejected(array $fields): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->book->add('alice@demo.test', $fields);
    }

    /** @return array<string, array{array<string, string>}> */
    public static function invalidContacts(): array
    {
        return [
            'adresse vide' => [['email' => '']],
            'adresse invalide' => [['email' => 'pas une adresse']],
            'injection d’en-tête dans l’adresse' => [['email' => "bob@demo.test\r\nBcc: x@y.test"]],
            'injection d’en-tête dans le nom' => [['name' => "Bob\r\nBcc: x@y.test", 'email' => 'bob@demo.test']],
            'chevrons dans le nom' => [['name' => 'Bob <admin@demo.test>', 'email' => 'bob@demo.test']],
            'nom trop long' => [['name' => str_repeat('a', 101), 'email' => 'bob@demo.test']],
            'notes trop longues' => [['email' => 'bob@demo.test', 'notes' => str_repeat('a', 1001)]],
            'adresse trop longue' => [['email' => str_repeat('a', 64) . '@' . str_repeat('b', 190) . '.test']],
        ];
    }

    public function testSearchEscapesLikeWildcards(): void
    {
        $this->book->add('alice@demo.test', ['name' => 'Taux 100%', 'email' => 'taux@exemple.test']);
        $this->book->add('alice@demo.test', ['name' => 'Taux 1000', 'email' => 'mille@exemple.test']);

        $this->assertSame(['taux@exemple.test'], array_column($this->book->all('alice@demo.test', '100%'), 'email'));
        $this->assertSame([], $this->book->all('alice@demo.test', '_'));
    }

    public function testSuggestMatchesNameStartsAndLastName(): void
    {
        $this->book->add('alice@demo.test', ['name' => 'Alice Martin', 'email' => 'alice.m@exemple.test']);
        $this->book->add('alice@demo.test', ['name' => 'Marc Petit', 'email' => 'marc@exemple.test']);
        $this->book->add('alice@demo.test', ['name' => 'Zoé', 'email' => 'zoe@exemple.test']);

        $this->assertSame(['Alice Martin', 'Marc Petit'], array_column($this->book->suggest('alice@demo.test', 'mar'), 'name'));
        $this->assertSame(['zoe@exemple.test'], array_column($this->book->suggest('alice@demo.test', 'zoe@'), 'email'));
        $this->assertSame([], $this->book->suggest('alice@demo.test', 'm'), 'au moins deux caractères');
    }

    public function testSuggestReturnsAtMostTheConfiguredNumber(): void
    {
        for ($i = 0; $i < AddressBook::SUGGESTIONS + 3; $i++) {
            $this->book->add('alice@demo.test', ['name' => "Contact {$i}", 'email' => "contact{$i}@exemple.test"]);
        }
        $this->assertCount(AddressBook::SUGGESTIONS, $this->book->suggest('alice@demo.test', 'contact'));
    }

    public function testImportSkipsKnownInvalidAndOwnAddresses(): void
    {
        $this->book->add('alice@demo.test', ['name' => 'Bob', 'email' => 'bob@demo.test']);

        $added = $this->book->import('alice@demo.test', [
            ['name' => 'Bob Durand', 'email' => 'BOB@demo.test'],
            ['name' => 'Claire', 'email' => 'claire@exemple.test'],
            ['name' => '', 'email' => 'invalide'],
            ['name' => 'Moi', 'email' => 'Alice@demo.test'],
        ]);

        $this->assertSame(1, $added);
        $this->assertSame(['bob@demo.test', 'claire@exemple.test'], array_column($this->book->all('alice@demo.test'), 'email'));
        $this->assertSame('Bob', $this->book->all('alice@demo.test', 'bob')[0]['name'], 'le contact existant est conservé');
    }

    public function testDatabaseFileIsPrivate(): void
    {
        $this->assertSame(0600, fileperms($this->directory . '/base.sqlite') & 0777);
    }
}
