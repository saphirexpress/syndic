<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Repositories\ExpenseCategoryRepository;
use App\Repositories\RecurringExpenseRepository;
use App\Services\RecurringExpenseService;
use App\Support\Session;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpNotFoundException;
use Slim\Views\Twig;

final class RecurringExpenseController extends BaseController
{
    public function __construct(
        Twig $view,
        private RecurringExpenseRepository $recurring,
        private ExpenseCategoryRepository $categories,
        private RecurringExpenseService $service,
        private Session $session,
    ) {
        parent::__construct($view);
    }

    public function index(Request $request, Response $response): Response
    {
        return $this->render($response, 'recurring/index.twig', ['items' => $this->recurring->all()]);
    }

    public function create(Request $request, Response $response): Response
    {
        return $this->form($response, ['frequency' => 'monthly', 'start_date' => date('Y-m-01'), 'is_active' => 1], [], null);
    }

    public function store(Request $request, Response $response): Response
    {
        $in = (array)$request->getParsedBody();
        $v  = $this->service->validate($in);
        if ($v['errors']) return $this->form($response, $in, $v['errors'], null, 422);
        $this->service->create($v['data'], (int)$request->getAttribute('user')['id']);
        $this->session->flash('success', 'Dépense récurrente créée.');
        return $this->redirect($response, '/recurring-expenses');
    }

    public function edit(Request $request, Response $response, array $args): Response
    {
        $r = $this->find((int)$args['id'], $request);
        return $this->form($response, $r, [], $r);
    }

    public function update(Request $request, Response $response, array $args): Response
    {
        $r  = $this->find((int)$args['id'], $request);
        $in = (array)$request->getParsedBody();
        $v  = $this->service->validate($in);
        if ($v['errors']) return $this->form($response, $in, $v['errors'], $r, 422);
        $this->service->update((int)$r['id'], $v['data'], (int)$request->getAttribute('user')['id']);
        $this->session->flash('success', 'Dépense récurrente mise à jour (les dépenses déjà générées ne changent pas).');
        return $this->redirect($response, '/recurring-expenses');
    }

    public function toggle(Request $request, Response $response, array $args): Response
    {
        $this->find((int)$args['id'], $request);
        $this->service->toggle((int)$args['id'], (int)$request->getAttribute('user')['id']);
        $this->session->flash('success', 'Statut modifié.');
        return $this->redirect($response, '/recurring-expenses');
    }

    /** Aperçu des dépenses dues pour un mois, à valider par le syndic. */
    public function generateForm(Request $request, Response $response): Response
    {
        $q = $request->getQueryParams();
        [$y, $m] = $this->period((int)($q['year'] ?? 0), (int)($q['month'] ?? 0));
        return $this->render($response, 'recurring/generate.twig', ['year' => $y, 'month' => $m, 'due' => $this->service->dueFor($y, $m)]);
    }

    public function generate(Request $request, Response $response): Response
    {
        $b = (array)$request->getParsedBody();
        [$y, $m] = $this->period((int)($b['year'] ?? 0), (int)($b['month'] ?? 0));
        $ids = array_map('intval', (array)($b['ids'] ?? []));
        $r = $this->service->generate($y, $m, $ids, (int)$request->getAttribute('user')['id']);
        $this->session->flash($r['created'] ? 'success' : 'warning',
            sprintf('%d dépense(s) générée(s) en attente de paiement, %d ignorée(s) (déjà générées ou non dues).', $r['created'], $r['skipped']));
        return $this->redirect($response, $r['created'] ? "/expenses?status=pending&year=$y&month=$m" : "/recurring-expenses/generate?year=$y&month=$m");
    }

    private function period(int $y, int $m): array
    {
        if ($m < 1 || $m > 12 || $y < 2000 || $y > 2100) { return [(int)date('Y'), (int)date('n')]; }
        return [$y, $m];
    }

    private function find(int $id, Request $request): array
    {
        return $this->recurring->find($id) ?? throw new HttpNotFoundException($request);
    }

    private function form(Response $response, array $values, array $errors, ?array $editing, int $status = 200): Response
    {
        return $this->render($response, 'recurring/form.twig', [
            'v' => $values, 'errors' => $errors, 'editing' => $editing, 'categories' => $this->categories->allActive(),
        ], $status);
    }
}
