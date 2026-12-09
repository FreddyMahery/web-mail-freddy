<?php

namespace Freddy\Webmail\Controllers;

/**
 * Pages d'erreur rendues par le routeur (adresse inconnue).
 */
class ErrorController extends BaseController
{
    public function pageNotFound(): void
    {
        http_response_code(404);
        $this->render('error', [
            'title' => 'Page introuvable',
            'message' => 'Cette adresse ne correspond à aucune page du webmail.',
        ]);
    }
}
