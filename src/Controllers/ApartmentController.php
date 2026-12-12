<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Repositories\ApartmentRepository;
use App\Services\ApartmentService;
use App\Support\Session;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpNotFoundException;
use Slim\Views\Twig;

final class ApartmentController extends BaseController
{
    public function __construct(
        Twig $view,
        private ApartmentRepository $apartments,
        private ApartmentService $service,
        private Session $session,
    ) {
        parent::__construct($view);
    }

    /** Admin : liste de tous les appartements. */
    public function index(Request $request, Response $response): Response
    {
        return $this->render($response, 'apartments/index.twig', ['apartments' => $this->apartments->allWithBalance()]);
    }

    /** Admin : tout ; résident : uniquement son appartement. */
    public function show(Request $request, Response $response, array $args): Response
    {
        $user = $request->getAttribute('user');
        $id   = (int)$args['id'];

        // Autorisation AVANT toute lecture : un résident ne voit que son appartement.
        if ($user['role'] !== 'admin' && (int)$user['apartment_id'] !== $id) {
            throw new HttpForbiddenException($request, 'Vous n\'avez pas accès à cet appartement.');
        }
        $apt = $this->apartments->find($id);
        if (!$apt) throw new HttpNotFoundException($request);

        $contributions = $this->apartments->contributions($id);
        $isAdmin = $user['role'] === 'admin';
        return $this->render($response, 'apartments/show.twig', [
            'apartment'     => $apt,
            'contributions' => $contributions,
            'payments'      => $this->apartments->payments($id),
            'summary'       => $this->service->summary($contributions),
            'users'         => $isAdmin ? $this->apartments->users($id) : [],
            'has_ops'       => $isAdmin ? $this->apartments->hasFinancialOperations($id) : false,
        ]);
    }

    public function create(Request $request, Response $response): Response
    {
        return $this->form($response, [], [], null);
    }

    public function store(Request $request, Response $response): Response
    {
        $in = (array)$request->getParsedBody();
        $v  = $this->service->validate($in, null);
        if ($v['errors']) return $this->form($response, $in, $v['errors'], null, 422);

        $id = $this->service->create($v['data'], (int)$request->getAttribute('user')['id']);
        $this->session->flash('success', 'Appartement créé.');
        return $this->redirect($response, '/apartments/' . $id);
    }

    public function edit(Request $request, Response $response, array $args): Response
    {
        $apt = $this->findOrFail((int)$args['id'], $request);
        return $this->form($response, $apt, [], $apt);
    }

    public function update(Request $request, Response $response, array $args): Response
    {
        $apt = $this->findOrFail((int)$args['id'], $request);
        $in  = (array)$request->getParsedBody();
        $v   = $this->service->validate($in, (int)$apt['id']);
        if ($v['errors']) return $this->form($response, $in, $v['errors'], $apt, 422);

        $this->service->update((int)$apt['id'], $v['data'], (int)$request->getAttribute('user')['id']);
        $this->session->flash('success', 'Appartement mis à jour.');
        return $this->redirect($response, '/apartments/' . $apt['id']);
    }

    public function toggle(Request $request, Response $response, array $args): Response
    {
        $this->findOrFail((int)$args['id'], $request);
        $err = $this->service->toggleActive((int)$args['id'], (int)$request->getAttribute('user')['id']);
        $this->session->flash($err ? 'danger' : 'success', $err ?? 'Statut de l\'appartement modifié.');
        return $this->redirect($response, '/apartments/' . $args['id']);
    }

    private function findOrFail(int $id, Request $request): array
    {
        return $this->apartments->find($id) ?? throw new HttpNotFoundException($request);
    }

    private function form(Response $response, array $values, array $errors, ?array $editing, int $status = 200): Response
    {
        return $this->render($response, 'apartments/form.twig', ['v' => $values, 'errors' => $errors, 'editing' => $editing], $status);
    }
}
