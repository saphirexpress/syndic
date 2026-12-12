<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Support\Session;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;
use Slim\Exception\HttpForbiddenException;

/** Rejette toute requête modifiante sans jeton CSRF valide. */
final class CsrfMiddleware implements MiddlewareInterface
{
    public function __construct(private Session $session) {}

    public function process(Request $request, Handler $handler): Response
    {
        if (!in_array($request->getMethod(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return $handler->handle($request);
        }
        $body  = $request->getParsedBody();
        $token = is_array($body) ? (string)($body['_csrf'] ?? '') : '';
        if ($token === '') {
            $token = $request->getHeaderLine('X-CSRF-Token');
        }
        if (!hash_equals($this->session->csrfToken(), $token)) {
            throw new HttpForbiddenException($request, 'Jeton de sécurité invalide ou expiré. Rechargez la page et réessayez.');
        }
        return $handler->handle($request);
    }
}
