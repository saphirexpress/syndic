<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Repositories\UserRepository;
use App\Support\Session;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;
use Slim\Psr7\Response as SlimResponse;

/**
 * Exige une session authentifiée. L'utilisateur est rechargé en base à chaque requête :
 * un compte désactivé ou un rôle modifié prend effet immédiatement.
 */
final class AuthMiddleware implements MiddlewareInterface
{
    public function __construct(private Session $session, private UserRepository $users) {}

    public function process(Request $request, Handler $handler): Response
    {
        $id   = $this->session->userId();
        $user = $id !== null ? $this->users->find($id) : null;

        if ($user === null || !(int)$user['is_active']) {
            if ($id !== null) {
                $this->session->destroy();
                $this->session->start();
                $this->session->flash('danger', 'Votre compte n\'est plus actif.');
            }
            return (new SlimResponse())->withHeader('Location', '/login')->withStatus(302);
        }

        unset($user['password']);
        $this->session->setCurrentUser($user);
        return $handler->handle($request->withAttribute('user', $user));
    }
}
