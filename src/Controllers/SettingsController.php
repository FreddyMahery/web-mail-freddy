<?php

namespace Freddy\Webmail\Controllers;

use Freddy\Webmail\LoginThrottle;
use Freddy\Webmail\Password\PasswordChangeException;
use Freddy\Webmail\Password\PasswordChanger;
use Freddy\Webmail\Password\PasswordChangerFactory;
use Freddy\Webmail\Password\PasswordPolicy;
use Freddy\Webmail\Preferences;
use Freddy\Webmail\Session;

/**
 * Page Paramètres : profil, préférences d'affichage et mot de passe.
 */
class SettingsController extends BaseController
{
    /** @var list<string> Onglets de la page, dans l'ordre d'affichage. */
    private const SECTIONS = ['profil', 'preferences', 'securite'];

    /** @var array<string, string> Icône Font Awesome de chaque apparence. */
    private const APPEARANCE_ICONS = ['light' => 'fa-sun', 'dark' => 'fa-moon', 'auto' => 'fa-circle-half-stroke'];

    /**
     * GET /settings : affiche l'onglet demandé (?section=), « profil » par défaut.
     */
    public function show(): void
    {
        $email = Session::getEmailAddress() ?? (string)Session::getUsername();
        $section = in_array($_GET['section'] ?? '', self::SECTIONS, true) ? $_GET['section'] : 'profil';
        $this->renderPage($email, $section, $this->preferences()->get($email));
    }

    /**
     * POST /settings : enregistre l'onglet envoyé puis redirige (motif PRG).
     *
     * Le jeton CSRF est déjà vérifié par le routeur. Les erreurs de validation
     * sont affichées telles quelles ; les autres sont journalisées sans détail.
     *
     * @see https://en.wikipedia.org/wiki/Post/Redirect/Get Post/Redirect/Get
     */
    public function update(): void
    {
        $email = Session::getEmailAddress() ?? (string)Session::getUsername();
        $section = in_array($_POST['section'] ?? '', self::SECTIONS, true) ? $_POST['section'] : 'profil';
        $preferences = $this->preferences();

        try {
            if ($section === 'profil') {
                $preferences->save($email, [
                    'display_name' => $_POST['display_name'] ?? '',
                    'signature' => $_POST['signature'] ?? '',
                ]);
                Session::setFlash('success', 'Profil enregistré.');
            } elseif ($section === 'preferences') {
                $changes = [
                    'theme' => $_POST['theme'] ?? '',
                    'per_page' => $_POST['per_page'] ?? '',
                    'show_preview' => isset($_POST['show_preview']) ? '1' : '0',
                    'conversations' => isset($_POST['conversations']) ? '1' : '0',
                ];
                // Champ ajouté en 1.1 : absent d'un ancien formulaire, l'apparence enregistrée est gardée.
                if (isset($_POST['appearance'])) {
                    $changes['appearance'] = $_POST['appearance'];
                }
                $preferences->save($email, $changes);
                Session::setFlash('success', 'Préférences enregistrées.');
            } else {
                $this->changePassword($email, PasswordChangerFactory::fromEnvironment());
            }
        } catch (\InvalidArgumentException | PasswordChangeException $e) {
            Session::setFlash('error', $e->getMessage());
        } catch (\Throwable $e) {
            error_log('Paramètres : ' . get_class($e) . ' ' . $e->getMessage());
            Session::setFlash('error', 'Enregistrement impossible pour le moment.');
        }
        $this->redirect('/settings?section=' . $section);
    }

    /**
     * POST /settings/conversations : bascule l'affichage en conversations depuis la liste.
     *
     * Le retour n'accepte qu'un chemin local de la boîte (/mailbox…) : un champ
     * « return » forgé ne peut pas rediriger vers un autre site.
     *
     * @see https://cheatsheetseries.owasp.org/cheatsheets/Unvalidated_Redirects_and_Forwards_Cheat_Sheet.html
     */
    public function toggleConversations(): void
    {
        $email = Session::getEmailAddress() ?? (string)Session::getUsername();
        $return = (string)($_POST['return'] ?? '');
        if (preg_match('#^/mailbox(?:/folder/[^/\s\x5c][^\s\x5c]*)?$#D', $return) !== 1) {
            $return = '/mailbox';
        }
        try {
            $enabled = !$this->preferences()->get($email)['conversations'];
            $this->preferences()->save($email, ['conversations' => $enabled]);
        } catch (\Throwable $e) {
            error_log('Préférence conversations : ' . get_class($e));
            Session::setFlash('error', 'Enregistrement impossible pour le moment.');
        }
        $this->redirect($return);
    }

    /**
     * Change le mot de passe avec le pilote configuré, puis met à jour la session.
     *
     * @param string          $email   Adresse du compte connecté.
     * @param PasswordChanger $changer Pilote choisi par PASSWORD_DRIVER.
     * @throws PasswordChangeException si le pilote, la politique ou l'ancien mot de passe refuse
     */
    private function changePassword(string $email, PasswordChanger $changer): void
    {
        if (!$changer->isAvailable()) {
            throw new PasswordChangeException($changer->unavailableReason());
        }
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'inconnue';
        if (LoginThrottle::blocked($ip)) {
            throw new PasswordChangeException('Trop de tentatives. Réessayez dans quelques minutes.');
        }
        $old = (string)($_POST['current_password'] ?? '');
        $new = (string)($_POST['new_password'] ?? '');
        $errors = PasswordPolicy::check($new, (string)($_POST['confirm_password'] ?? ''), $old, $email);
        if ($errors !== []) {
            throw new PasswordChangeException(implode(' ', $errors));
        }
        try {
            $changer->change($email, $old, $new);
        } catch (PasswordChangeException $e) {
            LoginThrottle::failure($ip);
            throw $e;
        }
        // Les connexions IMAP/SMTP suivantes doivent utiliser le nouveau secret.
        $credentials = Session::getImapCredentials();
        Session::setImapCredentials($credentials['username'] ?? $email, $new);
        Session::setFlash('success', 'Mot de passe modifié.');
    }

    /**
     * Rend la page Paramètres avec les choix proposés et l'état du pilote de mot de passe.
     *
     * @param string               $email   Adresse du compte connecté.
     * @param string               $section Onglet actif.
     * @param array<string, mixed> $values  Préférences actuelles.
     */
    private function renderPage(string $email, string $section, array $values): void
    {
        $changer = PasswordChangerFactory::fromEnvironment();
        $this->render('settings/index', [
            'section' => $section,
            'prefs' => $values,
            'themes' => Preferences::THEMES,
            'appearances' => Preferences::APPEARANCES,
            'appearance_icons' => self::APPEARANCE_ICONS,
            'per_page_choices' => Preferences::PER_PAGE,
            'email' => $email,
            'mail_server' => (string)($_ENV['MAIL_IMAP_HOST'] ?? ''),
            'password_available' => $changer->isAvailable(),
            'password_reason' => $changer->unavailableReason(),
            'password_min_length' => PasswordPolicy::MIN_LENGTH,
            'user_authenticated' => true,
            'username' => Session::getUsername(),
            'csrf_token' => Session::generateCSRFToken(),
            'current_folder' => 'settings',
            'folder_counts' => [],
            'special_folders' => ['Sent' => 'Sent', 'Drafts' => 'Drafts', 'Trash' => 'Trash'],
        ]);
    }
}
