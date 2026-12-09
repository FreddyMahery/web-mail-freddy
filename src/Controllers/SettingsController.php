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
    private const SECTIONS = ['profil', 'preferences', 'securite'];

    public function show(): void
    {
        $email = Session::getEmailAddress() ?? (string)Session::getUsername();
        $section = in_array($_GET['section'] ?? '', self::SECTIONS, true) ? $_GET['section'] : 'profil';
        $this->renderPage($email, $section, $this->preferences()->get($email));
    }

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
                $preferences->save($email, [
                    'theme' => $_POST['theme'] ?? '',
                    'per_page' => $_POST['per_page'] ?? '',
                    'show_preview' => isset($_POST['show_preview']) ? '1' : '0',
                ]);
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

    private function renderPage(string $email, string $section, array $values): void
    {
        $changer = PasswordChangerFactory::fromEnvironment();
        $this->render('settings/index', [
            'section' => $section,
            'prefs' => $values,
            'themes' => Preferences::THEMES,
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
