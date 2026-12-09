<?php

namespace Freddy\Webmail\Controllers;

use Freddy\Webmail\Session;
use Freddy\Webmail\IMAPClient;
use Freddy\Webmail\LoginThrottle;

/**
 * Contrôleur d'authentification
 */
class AuthController extends BaseController
{
    /**
     * Afficher la page de connexion
     */
    public function showLogin(): void
    {
        // Rediriger si déjà connecté
        if (Session::isAuthenticated()) {
            $this->redirect('/mailbox');
            return;
        }

        $this->render('login', [
            'csrf_token' => Session::generateCSRFToken(),
            'app_name' => $_ENV['APP_NAME'],
            // Nom affiché depuis .env : aucun serveur écrit en dur dans la vue.
            'mail_server' => (string)($_ENV['MAIL_IMAP_HOST'] ?? ''),
            // Avec un domaine par défaut, « alice » suffit : le champ ne doit pas l'interdire.
            'short_login' => trim((string)($_ENV['MAIL_DEFAULT_DOMAIN'] ?? ''), " @") !== '',
        ]);
    }

    /**
     * Traiter la connexion
     */
    public function login(): void
    {
        // Vérifier le token CSRF
        $csrfToken = $_POST['csrf_token'] ?? '';
        if (!Session::verifyCSRFToken($csrfToken)) {
            Session::setFlash('error', 'Token de sécurité invalide');
            $this->redirect('/');
            return;
        }

        $username = trim($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';

        if (empty($username) || empty($password)) {
            Session::setFlash('error', 'Nom d\'utilisateur et mot de passe requis');
            $this->redirect('/');
            return;
        }

        if (Session::emailAddressFor($username) === null) {
            // Sans adresse complète, ni l'envoi ni les brouillons ne peuvent fonctionner.
            Session::setFlash('error', 'Saisissez votre adresse complète (nom@domaine).');
            $this->redirect('/');
            return;
        }

        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
        if (LoginThrottle::blocked($ip)) {
            Session::setFlash('error', 'Trop de tentatives. Réessayez plus tard.');
            $this->redirect('/');
            return;
        }

        try {
            // Tenter la connexion IMAP
            $imapClient = new IMAPClient(
                $_ENV['MAIL_IMAP_HOST'],
                (int)$_ENV['MAIL_IMAP_PORT'],
                $_ENV['MAIL_IMAP_SECURITY']
            );

            if ($imapClient->connect($username, $password)) {
                // Connexion réussie
                LoginThrottle::success($ip);
                Session::setImapCredentials($username, $password);
                Session::authenticate($username);
                try {
                    // Un compte neuf n'a que INBOX : préparer Envoyés, Brouillons, Corbeille.
                    $imapClient->ensureSpecialFolders();
                } catch (\Throwable $e) {
                    error_log('Dossiers spéciaux non créés : ' . $e->getMessage());
                }

                Session::setFlash('success', 'Connexion réussie');
                $this->redirect('/mailbox');
            } else {
                LoginThrottle::failure($ip);
                Session::setFlash('error', 'Connexion impossible. Vérifiez vos identifiants et le serveur mail.');
                $this->redirect('/');
            }
        } catch (\Exception $e) {
            LoginThrottle::failure($ip);
            Session::setFlash('error', 'Connexion impossible. Vérifiez vos identifiants et le serveur mail.');
            $this->redirect('/');
        }
    }

    /**
     * Déconnexion
     */
    public function logout(): void
    {
        Session::logout();
        Session::setFlash('info', 'Vous avez été déconnecté');
        $this->redirect('/');
    }
}
