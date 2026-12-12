<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Repositories\ExpenseCategoryRepository;
use App\Repositories\ExpenseRepository;
use App\Services\ExpenseService;
use App\Support\ReceiptStorage;
use App\Support\Session;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpNotFoundException;
use Slim\Views\Twig;

final class ExpenseController extends BaseController
{
    public function __construct(
        Twig $view,
        private ExpenseRepository $expenses,
        private ExpenseCategoryRepository $categories,
        private ExpenseService $service,
        private ReceiptStorage $storage,
        private Session $session,
    ) {
        parent::__construct($view);
    }

    /** Admin : toutes les dépenses ; résident : dépenses payées uniquement. */
    public function index(Request $request, Response $response): Response
    {
        $isAdmin = $request->getAttribute('user')['role'] === 'admin';
        $q = $request->getQueryParams();
        $f = [
            'category_id' => (int)($q['category_id'] ?? 0) ?: null,
            'type'   => in_array($q['type'] ?? '', ['fixed', 'variable'], true) ? $q['type'] : null,
            'status' => $isAdmin && in_array($q['status'] ?? '', ['pending', 'paid', 'cancelled'], true) ? $q['status'] : ($isAdmin ? null : 'paid'),
            'year'   => (int)($q['year'] ?? 0) ?: null,
            'month'  => (int)($q['month'] ?? 0) ?: null,
        ];
        $filters = array_filter($f);
        $totals = $this->expenses->monthlyTotals($filters);
        if (!$isAdmin) {  // les résidents ne voient pas les montants en attente
            foreach ($totals as &$t) $t['pending_total'] = '0.00';
            unset($t);
        }
        return $this->render($response, 'expenses/index.twig', [
            'expenses' => $this->expenses->search($filters), 'f' => $f, 'totals' => $totals,
            'categories' => $this->categories->all(),
        ]);
    }

    public function show(Request $request, Response $response, array $args): Response
    {
        return $this->render($response, 'expenses/show.twig', ['x' => $this->visible((int)$args['id'], $request)]);
    }

    /** Justificatif : droit d'accès contrôlé, jamais servi par le serveur web directement. */
    public function receipt(Request $request, Response $response, array $args): Response
    {
        $x    = $this->visible((int)$args['id'], $request);
        $path = $x['receipt_path'] ? $this->storage->path($x['receipt_path']) : null;
        if (!$path) throw new HttpNotFoundException($request, 'Justificatif introuvable.');

        $mime = in_array($x['receipt_mime'], array_keys(ReceiptStorage::MIMES), true) ? $x['receipt_mime'] : 'application/octet-stream';
        $ext  = ReceiptStorage::MIMES[$mime] ?? 'bin';
        $response->getBody()->write((string)file_get_contents($path));
        return $response
            ->withHeader('Content-Type', $mime)
            ->withHeader('Content-Disposition', 'inline; filename="justificatif-' . (int)$x['id'] . '.' . $ext . '"')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Content-Security-Policy', "default-src 'none'; sandbox")
            ->withHeader('Cache-Control', 'private, no-store');
    }

    public function create(Request $request, Response $response): Response
    {
        return $this->form($response, ['expense_date' => date('Y-m-d'), 'pay_now' => 1], [], null);
    }

    public function store(Request $request, Response $response): Response
    {
        $in   = (array)$request->getParsedBody();
        $file = $request->getUploadedFiles()['receipt'] ?? null;
        $v    = $this->service->validate($in, $file);
        if ($v['errors']) return $this->form($response, $in, $v['errors'], null, 422);

        $id = $this->service->create($v['data'], $file, $v['mime'], !empty($in['pay_now']), (int)$request->getAttribute('user')['id']);
        $this->session->flash('success', !empty($in['pay_now']) ? 'Dépense enregistrée et payée (sortie de caisse ajoutée).' : 'Dépense enregistrée (en attente de paiement).');
        return $this->redirect($response, "/expenses/$id");
    }

    public function edit(Request $request, Response $response, array $args): Response
    {
        $x = $this->find((int)$args['id'], $request);
        if ($x['status'] !== 'pending') {
            $this->session->flash('warning', 'Seule une dépense en attente peut être modifiée.');
            return $this->redirect($response, '/expenses/' . $x['id']);
        }
        return $this->form($response, $x, [], $x);
    }

    public function update(Request $request, Response $response, array $args): Response
    {
        $x    = $this->find((int)$args['id'], $request);
        $in   = (array)$request->getParsedBody();
        $file = $request->getUploadedFiles()['receipt'] ?? null;
        $v    = $this->service->validate($in, $file);
        if ($v['errors']) return $this->form($response, $in, $v['errors'], $x, 422);

        $err = $this->service->update((int)$x['id'], $v['data'], $file, $v['mime'], (int)$request->getAttribute('user')['id']);
        $this->session->flash($err ? 'danger' : 'success', $err ?? 'Dépense mise à jour.');
        return $this->redirect($response, '/expenses/' . $x['id']);
    }

    public function pay(Request $request, Response $response, array $args): Response
    {
        $this->find((int)$args['id'], $request);
        $b   = (array)$request->getParsedBody();
        $err = $this->service->markPaid((int)$args['id'], (string)($b['paid_at'] ?? ''), (int)$request->getAttribute('user')['id']);
        $this->session->flash($err ? 'danger' : 'success', $err ?? 'Dépense payée : sortie de caisse enregistrée.');
        return $this->redirect($response, '/expenses/' . $args['id']);
    }

    public function cancel(Request $request, Response $response, array $args): Response
    {
        $this->find((int)$args['id'], $request);
        $b   = (array)$request->getParsedBody();
        $err = $this->service->cancel((int)$args['id'], (string)($b['reason'] ?? ''), (int)$request->getAttribute('user')['id']);
        $this->session->flash($err ? 'danger' : 'success', $err ?? 'Dépense annulée (tracée).');
        return $this->redirect($response, '/expenses/' . $args['id']);
    }

    private function find(int $id, Request $request): array
    {
        return $this->expenses->find($id) ?? throw new HttpNotFoundException($request);
    }

    /** Admin : tout. Résident : uniquement les dépenses payées (les autres n'existent pas pour lui). */
    private function visible(int $id, Request $request): array
    {
        $x = $this->expenses->find($id);
        $isAdmin = $request->getAttribute('user')['role'] === 'admin';
        if (!$isAdmin && (!$x || $x['status'] !== 'paid')) {
            throw new HttpForbiddenException($request, 'Cette dépense n\'est pas consultable.');
        }
        return $x ?? throw new HttpNotFoundException($request);
    }

    private function form(Response $response, array $values, array $errors, ?array $editing, int $status = 200): Response
    {
        return $this->render($response, 'expenses/form.twig', [
            'v' => $values, 'errors' => $errors, 'editing' => $editing, 'categories' => $this->categories->allActive(),
        ], $status);
    }
}
