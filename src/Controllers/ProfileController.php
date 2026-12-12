<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Repositories\AuditLogRepository;
use App\Repositories\UserRepository;
use App\Services\AuthService;
use App\Support\Session;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

final class ProfileController extends BaseController
{
    public function __construct(
        Twig $view,
        private UserRepository $users,
        private AuthService $auth,
        private AuditLogRepository $audit,
        private Session $session,
    ) {
        parent::__construct($view);
    }

    public function show(Request $request, Response $response): Response
    {
        return $this->render($response, 'profile/show.twig', ['errors' => [], 'pwError' => null]);
    }

    public function update(Request $request, Response $response): Response
    {
        $user = $request->getAttribute('user');
        $b     = (array)$request->getParsedBody();
        $first = trim((string)($b['first_name'] ?? ''));
        $last  = trim((string)($b['last_name'] ?? ''));
        $phone = trim((string)($b['phone'] ?? ''));
        $e = [];
        if ($first === '' || mb_strlen($first) > 100) $e['first_name'] = 'Prénom obligatoire (100 caractères max).';
        if ($last === ''  || mb_strlen($last) > 100)  $e['last_name']  = 'Nom obligatoire (100 caractères max).';
        if ($phone !== '' && !preg_match('/^[0-9+\s().-]{6,30}$/', $phone)) $e['phone'] = 'Numéro de téléphone invalide.';

        if ($e) {
            return $this->render($response, 'profile/show.twig', ['errors' => $e, 'pwError' => null, 'form' => $b], 422);
        }
        $this->users->updateProfile((int)$user['id'], $first, $last, $phone !== '' ? $phone : null);
        $this->audit->log((int)$user['id'], 'profile_updated', 'user', (int)$user['id']);
        $this->session->flash('success', 'Profil mis à jour.');
        return $this->redirect($response, '/profile');
    }

    public function password(Request $request, Response $response): Response
    {
        $user = $request->getAttribute('user');
        $b    = (array)$request->getParsedBody();
        $err  = $this->auth->changePassword($user, (string)($b['current_password'] ?? ''),
            (string)($b['new_password'] ?? ''), (string)($b['confirm_password'] ?? ''));

        if ($err) {
            return $this->render($response, 'profile/show.twig', ['errors' => [], 'pwError' => $err], 422);
        }
        $this->session->flash('success', 'Mot de passe modifié.');
        return $this->redirect($response, '/profile');
    }
}
