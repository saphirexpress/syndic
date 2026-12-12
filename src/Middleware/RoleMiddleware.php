<?php
declare(strict_types=1);

namespace App\Middleware;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;
use Slim\Exception\HttpForbiddenException;

/** Autorise uniquement les rôles listés. À placer après AuthMiddleware. */
final class RoleMiddleware implements MiddlewareInterface
{
    /** @var list<string> */
    private array $roles;

    public function __construct(string ...$roles) { $this->roles = array_values($roles); }

    public function process(Request $request, Handler $handler): Response
    {
        $user = $request->getAttribute('user');
        if (!$user || !in_array($user['role'], $this->roles, true)) {
            throw new HttpForbiddenException($request, 'Vous n\'avez pas les droits nécessaires pour accéder à cette page.');
        }
        return $handler->handle($request);
    }
}
