<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Repositories\ApartmentRepository;
use App\Repositories\ContributionRepository;
use App\Repositories\PaymentRepository;
use App\Services\PaymentService;
use App\Services\ReceiptService;
use App\Support\Session;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpNotFoundException;
use Slim\Views\Twig;

final class PaymentController extends BaseController
{
    public function __construct(
        Twig $view,
        private PaymentRepository $payments,
        private ContributionRepository $contributions,
        private ApartmentRepository $apartments,
        private PaymentService $service,
        private ReceiptService $receipts,
        private Session $session,
    ) {
        parent::__construct($view);
    }

    /** Admin : liste filtrable. */
    public function index(Request $request, Response $response): Response
    {
        $q = $request->getQueryParams();
        $f = [
            'year' => (int)($q['year'] ?? 0) ?: null, 'month' => (int)($q['month'] ?? 0) ?: null,
            'apartment_id' => (int)($q['apartment_id'] ?? 0) ?: null,
            'status' => in_array($q['status'] ?? '', ['valid', 'cancelled'], true) ? $q['status'] : null,
        ];
        return $this->render($response, 'payments/index.twig', [
            'payments' => $this->payments->search(array_filter($f)), 'f' => $f,
            'apartments' => $this->apartments->allActive(), 'now_year' => (int)date('Y'),
        ]);
    }

    /** Admin : formulaire. L'appartement choisi (GET) détermine les cotisations à répartir. */
    public function create(Request $request, Response $response): Response
    {
        $aptId = (int)($request->getQueryParams()['apartment_id'] ?? 0);
        return $this->form($response, ['apartment_id' => $aptId, 'payment_date' => date('Y-m-d'), 'payment_method' => 'cash'], [], $aptId);
    }

    public function store(Request $request, Response $response): Response
    {
        $in    = (array)$request->getParsedBody();
        $aptId = (int)($in['apartment_id'] ?? 0);

        // Jeton à usage unique : un double clic / rechargement ne crée jamais deux paiements.
        if (!$this->session->consumeFormToken((string)($in['form_token'] ?? ''))) {
            $this->session->flash('warning', 'Ce formulaire a déjà été envoyé ou a expiré. Vérifiez la liste des paiements avant de recommencer.');
            return $this->redirect($response, '/payments');
        }

        $r = $this->service->record($in, (int)$request->getAttribute('user')['id']);
        if ($r['errors']) {
            return $this->form($response, $in, $r['errors'], $aptId, 422);
        }
        $this->session->flash('success', 'Paiement enregistré.');
        return $this->redirect($response, '/payments/' . $r['id']);
    }

    public function show(Request $request, Response $response, array $args): Response
    {
        $p = $this->authorized((int)$args['id'], $request);
        return $this->render($response, 'payments/show.twig', [
            'p' => $p, 'allocs' => $this->payments->allocations((int)$p['id']),
        ]);
    }

    public function receipt(Request $request, Response $response, array $args): Response
    {
        $p   = $this->authorized((int)$args['id'], $request);
        $pdf = $this->receipts->render($p);
        $response->getBody()->write($pdf);
        return $response
            ->withHeader('Content-Type', 'application/pdf')
            ->withHeader('Content-Disposition', 'inline; filename="recu-' . preg_replace('/[^A-Za-z0-9_-]/', '', $p['payment_reference']) . '.pdf"')
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }

    public function cancel(Request $request, Response $response, array $args): Response
    {
        $id = (int)$args['id'];
        if (!$this->payments->find($id)) throw new HttpNotFoundException($request);
        $err = $this->service->cancel($id, (string)(((array)$request->getParsedBody())['reason'] ?? ''),(int)$request->getAttribute('user')['id']);
        $this->session->flash($err ? 'danger' : 'success', $err ?? 'Paiement annulé. Une écriture inverse a été ajoutée à la caisse.');
        return $this->redirect($response, "/payments/$id");
    }

    /** Admin : tout ; résident : paiements de son appartement seulement. */
    private function authorized(int $id, Request $request): array
    {
        $user = $request->getAttribute('user');
        $p    = $this->payments->find($id);
        if ($user['role'] !== 'admin' && (!$p || (int)$p['apartment_id'] !== (int)$user['apartment_id'])) {
            throw new HttpForbiddenException($request, 'Vous n\'avez pas accès à ce paiement.');
        }
        return $p ?? throw new HttpNotFoundException($request);
    }

    private function form(Response $response, array $values, array $errors, int $aptId, int $status = 200): Response
    {
        return $this->render($response, 'payments/form.twig', [
            'v' => $values, 'errors' => $errors,
            'apartments' => $this->apartments->allActive(),
            'open' => $aptId ? $this->contributions->openForApartment($aptId) : [],
            'form_token' => $this->session->issueFormToken(),
        ], $status);
    }
}
