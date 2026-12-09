<?php

namespace Freddy\Webmail;

use FastRoute\RouteCollector;
use FastRoute\Dispatcher;

/**
 * Routeur simple basé sur FastRoute
 */
class Router
{
    private $routes = [];
    private $middleware = [];

    /**
     * Déclare une route GET.
     *
     * @param string $route   Motif FastRoute, par exemple /message/{uid}.
     * @param string $handler « Contrôleur@méthode ».
     * @see https://github.com/nikic/FastRoute FastRoute
     */
    public function get(string $route, string $handler): void
    {
        $this->addRoute('GET', $route, $handler);
    }

    /**
     * Déclare une route POST (jeton CSRF vérifié par dispatch()).
     *
     * @param string $route   Motif FastRoute.
     * @param string $handler « Contrôleur@méthode ».
     */
    public function post(string $route, string $handler): void
    {
        $this->addRoute('POST', $route, $handler);
    }

    /**
     * Déclare une route PUT (jeton CSRF vérifié par dispatch()).
     *
     * @param string $route   Motif FastRoute.
     * @param string $handler « Contrôleur@méthode ».
     */
    public function put(string $route, string $handler): void
    {
        $this->addRoute('PUT', $route, $handler);
    }

    /**
     * Déclare une route DELETE (jeton CSRF vérifié par dispatch()).
     *
     * @param string $route   Motif FastRoute.
     * @param string $handler « Contrôleur@méthode ».
     */
    public function delete(string $route, string $handler): void
    {
        $this->addRoute('DELETE', $route, $handler);
    }

    private function addRoute(string $method, string $route, string $handler): void
    {
        $this->routes[] = [$method, $route, $handler];
    }

    /**
     * Trouve la route, vérifie la session et le jeton CSRF, puis appelle le contrôleur.
     *
     * Route inconnue : 404 ; méthode non permise : 405 ; route privée sans session :
     * redirection vers la connexion ; mutation sans jeton valide : 403.
     *
     * @param string $method Méthode HTTP.
     * @param string $uri    URI demandée (la chaîne de requête est ignorée).
     */
    public function dispatch(string $method, string $uri): void
    {
        // Nettoyer l'URI
        $uri = $this->cleanUri($uri);

        $dispatcher = \FastRoute\simpleDispatcher(function (RouteCollector $r) {
            foreach ($this->routes as $route) {
                $r->addRoute($route[0], $route[1], $route[2]);
            }
        });

        $routeInfo = $dispatcher->dispatch($method, $uri);

        switch ($routeInfo[0]) {
            case Dispatcher::NOT_FOUND:
                $this->handleNotFound();
                break;
            case Dispatcher::METHOD_NOT_ALLOWED:
                $this->handleMethodNotAllowed($routeInfo[1]);
                break;
            case Dispatcher::FOUND:
                $handler = $routeInfo[1];
                $vars = $routeInfo[2];
                $this->callHandler($handler, $vars);
                break;
        }
    }

    private function cleanUri(string $uri): string
    {
        // Supprimer la query string
        if (false !== $pos = strpos($uri, '?')) {
            $uri = substr($uri, 0, $pos);
        }

        return rawurldecode($uri);
    }

    private function callHandler(string $handler, array $vars): void
    {
        // Vérifier l'authentification pour les routes protégées
        if (!$this->isPublicRoute($handler)) {
            if (!Session::isAuthenticated()) {
                $this->redirectToLogin();
                return;
            }
        }

        if (
            in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['POST', 'PUT', 'PATCH', 'DELETE'], true)
            && $handler !== 'AuthController@login'
        ) {
            $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? '');
            if (!is_string($token) || !Session::verifyCSRFToken($token)) {
                http_response_code(403);
                header('Content-Type: application/json; charset=UTF-8');
                echo json_encode(['success' => false, 'error' => 'Jeton de sécurité invalide']);
                return;
            }
        }

        [$controllerName, $method] = explode('@', $handler);
        $controllerClass = "Freddy\\Webmail\\Controllers\\{$controllerName}";

        if (!class_exists($controllerClass)) {
            throw new \Exception("Contrôleur non trouvé: {$controllerClass}");
        }

        $controller = new $controllerClass();

        if (!method_exists($controller, $method)) {
            throw new \Exception("Méthode non trouvée: {$method} dans {$controllerClass}");
        }

        // Appeler la méthode avec les paramètres
        // Convertir le tableau associatif en tableau indexé pour call_user_func_array
        call_user_func_array([$controller, $method], array_values($vars));
    }

    private function isPublicRoute(string $handler): bool
    {
        $publicRoutes = [
            'AuthController@showLogin',
            'AuthController@login',
            'ThemeController@css',
        ];

        return in_array($handler, $publicRoutes);
    }

    private function redirectToLogin(): void
    {
        header('Location: /');
        exit;
    }

    private function handleNotFound(): void
    {
        (new Controllers\ErrorController())->pageNotFound();
    }

    private function handleMethodNotAllowed(array $allowedMethods): void
    {
        http_response_code(405);
        header('Allow: ' . implode(', ', $allowedMethods));
        echo '405 - Méthode non autorisée';
    }
}
