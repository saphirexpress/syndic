<?php
declare(strict_types=1);

namespace App\Support;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Slim\Exception\HttpException;
use Slim\Views\Twig;
use Throwable;

/**
 * Pages d'erreur de l'application. Jamais de trace, de chemin ni de message SQL côté visiteur :
 * le détail technique n'est écrit que dans le journal du serveur.
 */
final class ErrorResponder
{
    private const TITLES = [
        403 => ['Accès refusé', null],                       // le message métier (en français) est conservé
        404 => ['Page introuvable', 'La page demandée n\'existe pas.'],
        405 => ['Méthode non autorisée', 'Cette action n\'est pas disponible de cette manière.'],
        429 => ['Trop de requêtes', 'Veuillez patienter avant de réessayer.'],
    ];

    public function __construct(private Twig $view, private ResponseFactoryInterface $responses) {}

    /** Erreurs HTTP prévues (403, 404, 405…) : les messages métier sont déjà rédigés pour l'utilisateur. */
    public function http(HttpException $e): ResponseInterface
    {
        $code = $e->getCode() >= 400 && $e->getCode() < 600 ? $e->getCode() : 500;
        [$title, $msg] = self::TITLES[$code] ?? ['Erreur', null];
        return $this->view->render($this->responses->createResponse($code), 'errors/error.twig', [
            'code' => $code, 'title' => $title, 'message' => $msg ?? $e->getMessage(),
        ]);
    }

    /** Toute autre exception : journalisée, jamais affichée. */
    public function unexpected(Throwable $e): ResponseInterface
    {
        error_log(sprintf('[syndic] %s: %s in %s:%d', $e::class, $e->getMessage(), $e->getFile(), $e->getLine()));
        return $this->view->render($this->responses->createResponse(500), 'errors/error.twig', [
            'code' => 500, 'title' => 'Erreur interne', 'message' => 'Une erreur est survenue. Réessayez ; si le problème persiste, contactez le syndic.',
        ]);
    }
}
