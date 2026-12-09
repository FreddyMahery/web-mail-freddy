<?php
/**
 * Point d'entrée principal de l'application webmail
 */

require_once __DIR__ . '/../vendor/autoload.php';

use Dotenv\Dotenv;
use Freddy\Webmail\Router;
use Freddy\Webmail\Session;

// Charger les variables d'environnement
// .env est facultatif si la configuration vient de l'environnement (image de démo).
$dotenv = Dotenv::createImmutable(__DIR__ . '/..');
$dotenv->safeLoad();
$dotenv->required(['MAIL_IMAP_HOST', 'MAIL_IMAP_PORT', 'MAIL_IMAP_SECURITY', 'APP_ENV']);

// Dernier filet : c-client affiche en fin de requête toute erreur restée dans
// sa pile (« PHP Request Shutdown: Mailbox doesn't exist… »). Les fonctions
// d'arrêt passent avant cette étape : on vide et on journalise.
register_shutdown_function([\Freddy\Webmail\IMAPClient::class, 'flushImapErrors']);

// Démarrer la session
Session::start();

// Configuration CORS et headers de sécurité
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('X-XSS-Protection: 1; mode=block');

// CSP actuelle : scripts intégrés et Quill demandent encore unsafe-inline/unsafe-eval.
// À durcir après extraction des scripts vers des fichiers locaux.
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline' 'unsafe-eval' https://cdn.jsdelivr.net https://cdnjs.cloudflare.com https://cdn.quilljs.com; style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net https://cdnjs.cloudflare.com https://fonts.googleapis.com https://cdn.quilljs.com; font-src 'self' https://fonts.gstatic.com https://cdnjs.cloudflare.com; img-src 'self' data: https:; connect-src 'self'");

if ($_ENV['APP_ENV'] === 'production') {
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}

// Routeur principal
$router = new Router();

// Routes d'authentification
$router->get('/', 'AuthController@showLogin');
$router->post('/login', 'AuthController@login');
$router->post('/logout', 'AuthController@logout');

// Routes mailbox (protégées)
$router->get('/mailbox', 'MailboxController@inbox');
$router->get('/mailbox/folder/{folder}', 'MailboxController@folder');
$router->get('/message/{uid}', 'MessageController@show');
$router->get('/api/message/{uid}', 'MessageController@getJson');
$router->get('/message/{uid}/attachment/{part}', 'MessageController@downloadAttachment');
$router->post('/message/{uid}/read', 'MessageController@markRead');
$router->post('/api/message/{uid}/unread', 'MessageController@markUnread');
$router->delete('/message/{uid}', 'MessageController@delete');

// Routes composition
$router->get('/compose', 'ComposeController@show');
$router->post('/compose', 'ComposeController@send');

// Routes API
$router->get('/api/folders', 'ApiController@folders');
$router->get('/api/messages/{folder}', 'ApiController@messages');
$router->get('/api/search', 'ApiController@search');
$router->post('/api/batch', 'ApiController@batchAction');
$router->post('/api/draft', 'ApiController@saveDraft');

// Paramètres
$router->get('/settings', 'SettingsController@show');
$router->post('/settings', 'SettingsController@update');
$router->post('/settings/conversations', 'SettingsController@toggleConversations');

// Carnet d'adresses
$router->get('/contacts', 'ContactsController@index');
$router->post('/contacts', 'ContactsController@create');
$router->post('/contacts/import', 'ContactsController@import');
$router->post('/contacts/{id:\d+}', 'ContactsController@update');
$router->post('/contacts/{id:\d+}/delete', 'ContactsController@delete');
$router->get('/api/contacts', 'ContactsController@suggest');
$router->post('/api/contacts', 'ContactsController@store');

try {
    $router->dispatch($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI']);
} catch (Exception $e) {
    if ($_ENV['APP_DEBUG'] === 'true') {
        http_response_code(500);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'Erreur interne du serveur (mode debug)';
        error_log(get_class($e));
    } else {
        http_response_code(500);
        echo 'Erreur interne du serveur';
    }
}
