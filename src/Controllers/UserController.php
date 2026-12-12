<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Repositories\ApartmentRepository;
use App\Repositories\UserRepository;
use App\Services\UserService;
use App\Support\Session;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpNotFoundException;
use Slim\Views\Twig;

final class UserController extends BaseController
{
    public function __construct(
        Twig $view,
        private UserRepository $users,
        private ApartmentRepository $apartments,
        private UserService $service,
        private Session $session,
    ) {
        parent::__construct($view);
    }

    public function index(Request $request, Response $response): Response
    {
        return $this->render($response, 'users/index.twig', ['users' => $this->users->all()]);
    }

    public function create(Request $request, Response $response): Response
    {
        return $this->form($response, ['role' => 'resident', 'is_active' => 1], [], null);
    }

    public function store(Request $request, Response $response): Response
    {
        $actor = (int)$request->getAttribute('user')['id'];
        $in    = (array)$request->getParsedBody();
        $v     = $this->service->validate($in, null, $actor);
        if ($v['errors']) {
            return $this->form($response, $in, $v['errors'], null, 422);
        }
        $this->service->create($v['data'], $actor);
        $this->session->flash('success', 'Utilisateur créé.');
        return $this->redirect($response, '/users');
    }

    public function edit(Request $request, Response $response, array $args): Response
    {
        $u = $this->find((int)$args['id'], $request);
        return $this->form($response, $u, [], $u);
    }

    public function update(Request $request, Response $response, array $args): Response
    {
        $u     = $this->find((int)$args['id'], $request);
        $actor = (int)$request->getAttribute('user')['id'];
        $in    = (array)$request->getParsedBody();
        $v     = $this->service->validate($in, $u, $actor);
        if ($v['errors']) {
            return $this->form($response, $in, $v['errors'], $u, 422);
        }
        $this->service->update((int)$u['id'], $v['data'], $actor);
        $this->session->flash('success', 'Utilisateur mis à jour.');
        return $this->redirect($response, '/users');
    }

    public function toggle(Request $request, Response $response, array $args): Response
    {
        $this->find((int)$args['id'], $request);
        $err = $this->service->toggleActive((int)$args['id'], (int)$request->getAttribute('user')['id']);
        $this->session->flash($err ? 'danger' : 'success', $err ?? 'Statut de l\'utilisateur modifié.');
        return $this->redirect($response, '/users');
    }

    private function find(int $id, Request $request): array
    {
        $u = $this->users->find($id);
        if (!$u) throw new HttpNotFoundException($request);
        unset($u['password']);
        return $u;
    }

    private function form(Response $response, array $values, array $errors, ?array $editing, int $status = 200): Response
    {
        return $this->render($response, 'users/form.twig', [
            'v' => $values, 'errors' => $errors, 'editing' => $editing,
            'apartments' => $this->apartments->allActive(),
        ], $status);
    }
}
