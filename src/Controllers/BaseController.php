<?php

namespace Freddy\Webmail\Controllers;

use Freddy\Webmail\Preferences;
use Freddy\Webmail\Session;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/**
 * Contrôleur de base avec fonctionnalités communes
 */
abstract class BaseController
{
    protected $twig;

    /**
     * Prépare Twig (cache en production) et ses variables globales : nom de l'application,
     * mode démo, préférences et feuille du thème de l'utilisateur.
     *
     * @see https://twig.symfony.com/doc/3.x/api.html Environnement Twig
     */
    public function __construct()
    {
        // Initialiser Twig
        $loader = new FilesystemLoader(__DIR__ . '/../../templates');
        $this->twig = new Environment($loader, [
            'cache' => $_ENV['APP_ENV'] === 'production' ? __DIR__ . '/../../cache/twig' : false,
            'debug' => $_ENV['APP_DEBUG'] === 'true',
        ]);

        // Ajouter des variables globales
        $this->twig->addGlobal('app_name', $_ENV['APP_NAME']);
        $this->twig->addGlobal('app_url', $_ENV['APP_URL']);
        $this->twig->addGlobal('app_demo', self::isDemo());
        $this->twig->addGlobal('user_prefs', $this->userPreferences());
        // Feuille servie par ThemeController (pas de <style> intégré : CSP stricte).
        $this->twig->addGlobal('theme_href', '/theme/' . $this->userPreferences()['theme'] . '.css');
    }

    private ?array $userPreferences = null;
    private ?Preferences $preferenceStore = null;

    protected function preferences(): Preferences
    {
        return $this->preferenceStore ??= new Preferences();
    }

    /** Préférences de l'utilisateur connecté (valeurs par défaut sinon ou en cas d'erreur). */
    protected function userPreferences(): array
    {
        if ($this->userPreferences !== null) {
            return $this->userPreferences;
        }
        $email = Session::isAuthenticated() ? (Session::getEmailAddress() ?? Session::getUsername()) : null;
        try {
            $this->userPreferences = $email ? $this->preferences()->get($email) : Preferences::DEFAULTS;
        } catch (\Throwable $e) {
            error_log('Préférences indisponibles : ' . get_class($e));
            $this->userPreferences = Preferences::DEFAULTS;
        }
        return $this->userPreferences;
    }

    protected static function isDemo(): bool
    {
        return filter_var($_ENV['APP_DEMO'] ?? 'false', FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Rendre une vue
     */
    protected function render(string $template, array $data = []): void
    {
        $data['flash_messages'] = $data['flash_messages'] ?? Session::getFlash();
        // Les pages d'erreur gardent l'en-tête et le menu quand l'utilisateur est connecté.
        if (!isset($data['user_authenticated']) && Session::isAuthenticated()) {
            $data['user_authenticated'] = true;
            $data['username'] = $data['username'] ?? Session::getUsername();
            $data['csrf_token'] = $data['csrf_token'] ?? Session::generateCSRFToken();
        }
        echo $this->twig->render($template . '.html.twig', $data);
    }

    /**
     * Redirection
     */
    protected function redirect(string $url): void
    {
        header('Location: ' . $url);
        exit;
    }

    /**
     * Retourner du JSON
     */
    protected function json(array $data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json');
        echo json_encode($data);
        exit;
    }

    /**
     * Valider les données POST
     */
    protected function validateRequired(array $fields): array
    {
        $errors = [];
        foreach ($fields as $field) {
            if (!isset($_POST[$field]) || empty(trim($_POST[$field]))) {
                $errors[] = "Le champ {$field} est requis";
            }
        }
        return $errors;
    }

    /**
     * Nettoyer les données d'entrée
     */
    protected function sanitize(string $input): string
    {
        return htmlspecialchars(strip_tags(trim($input)), ENT_QUOTES, 'UTF-8');
    }

    /**
     * Gérer les erreurs 404
     */
    protected function notFound(string $message = 'Page non trouvée'): void
    {
        http_response_code(404);
        $this->render('error', [
            'title' => 'Erreur 404',
            'message' => $message
        ]);
        exit;
    }

    /**
     * Gérer les erreurs serveur
     */
    protected function serverError(string $message = 'Erreur interne du serveur'): void
    {
        http_response_code(500);
        $this->render('error', [
            'title' => 'Erreur 500',
            'message' => $message
        ]);
        exit;
    }
}
