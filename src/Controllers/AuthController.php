<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Services\AuthService;
use App\Support\ClientIp;
use App\Support\Session;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

final class AuthController extends BaseController
{
    /** @param list<string> $trustedProxies reverse proxys dont on croit X-Forwarded-For (vide = REMOTE_ADDR seul) */
    public function __construct(Twig $view, private AuthService $auth, private Session $session, private array $trustedProxies = [])
    {
        parent::__construct($view);
    }

    public function showLogin(Request $request, Response $response): Response
    {
        if ($this->session->userId() !== null) {
            return $this->redirect($response, '/');
        }
        return $this->render($response, 'auth/login.twig', ['email' => '']);
    }

    public function login(Request $request, Response $response): Response
    {
        $b  = (array)$request->getParsedBody();
        $ip = ClientIp::resolve((string)($request->getServerParams()['REMOTE_ADDR'] ?? ''), $request->getHeaderLine('X-Forwarded-For'), $this->trustedProxies);
        $r  = $this->auth->login((string)($b['email'] ?? ''), (string)($b['password'] ?? ''), $ip);

        if (!$r['ok']) {
            return $this->render($response, 'auth/login.twig', [
                'email' => (string)($b['email'] ?? ''), 'error' => $r['error'],
            ], str_contains($r['error'], 'Trop de') ? 429 : 401);
        }
        return $this->redirect($response, '/');
    }

    public function logout(Request $request, Response $response): Response
    {
        $user = $request->getAttribute('user');
        $this->auth->logout($user ? (int)$user['id'] : null);
        $this->session->start();
        $this->session->flash('success', 'Vous êtes déconnecté.');
        return $this->redirect($response, '/login');
    }
}
