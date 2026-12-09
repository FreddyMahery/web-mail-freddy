<?php

/**
 * Contacts d'exemple pour la démo Docker (comptes alice et bob@demo.test).
 *
 * Lancé au démarrage du conteneur de démo ; sans effet hors démo (APP_DEMO)
 * et idempotent : une adresse déjà présente n'est pas ajoutée deux fois.
 * Toutes les adresses sont fictives (domaines réservés .test, RFC 2606).
 *
 * Usage : php bin/seed-demo-contacts.php
 *
 * @see https://www.rfc-editor.org/rfc/rfc2606 Domaines réservés aux exemples
 */

declare(strict_types=1);

use Freddy\Webmail\AddressBook;

require dirname(__DIR__) . '/vendor/autoload.php';

if (!filter_var(getenv('APP_DEMO') ?: 'false', FILTER_VALIDATE_BOOLEAN)) {
    fwrite(STDERR, "APP_DEMO n'est pas activé : aucun contact ajouté.\n");
    exit(0);
}

$samples = [
    'alice@demo.test' => [
        ['name' => 'Bob Durand', 'email' => 'bob@demo.test', 'notes' => 'Développeur, équipe webmail'],
        ['name' => 'Claire Moreau', 'email' => 'claire.moreau@exemple.test', 'notes' => 'Responsable du budget'],
        ['name' => 'David Lefèvre', 'email' => 'david.lefevre@exemple.test', 'notes' => ''],
    ],
    'bob@demo.test' => [
        ['name' => 'Alice Martin', 'email' => 'alice@demo.test', 'notes' => 'Cheffe de projet'],
        ['name' => 'Claire Moreau', 'email' => 'claire.moreau@exemple.test', 'notes' => ''],
        ['name' => 'Support informatique', 'email' => 'support@exemple.test', 'notes' => 'Tickets et accès'],
    ],
];

$book = new AddressBook();
foreach ($samples as $owner => $contacts) {
    $added = 0;
    foreach ($contacts as $contact) {
        try {
            $book->add($owner, $contact);
            $added++;
        } catch (InvalidArgumentException) {
            // Déjà présent (redémarrage du conteneur) : rien à faire.
        }
    }
    echo "{$owner} : {$added} contact(s) ajouté(s).\n";
}
