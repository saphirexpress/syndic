<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Repositories\AuditLogRepository;
use App\Repositories\CashRepository;
use App\Services\CashService;
use App\Services\ReconciliationService;
use App\Support\Csv;
use App\Support\Money;
use App\Support\Session;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpNotFoundException;
use Slim\Views\Twig;

final class CashController extends BaseController
{
    private const SOURCES = ['payment', 'expense', 'opening_balance', 'reversal'];

    public function __construct(
        Twig $view,
        private CashRepository $cash,
        private CashService $service,
        private ReconciliationService $reconciliation,
        private AuditLogRepository $audit,
        private Session $session,
    ) {
        parent::__construct($view);
    }

    /** Admin : journal complet. Résident : solde, récapitulatif et journal sans le détail des paiements. */
    public function index(Request $request, Response $response): Response
    {
        $isAdmin = $request->getAttribute('user')['role'] === 'admin';
        $f    = $this->filters($request->getQueryParams());
        $page = max(1, (int)($request->getQueryParams()['page'] ?? 1));
        $total = $this->cash->count($f);
        $pages = max(1, (int)ceil($total / CashService::PER_PAGE));
        $page  = min($page, $pages);
        $rows  = $this->cash->journal($f, CashService::PER_PAGE, ($page - 1) * CashService::PER_PAGE);
        if (!$isAdmin) $rows = array_map([$this, 'anonymize'], $rows);

        $s = $this->service->summary();
        return $this->render($response, 'cash/index.twig', [
            'rows' => $rows, 'f' => $f, 'page' => $page, 'pages' => $pages, 'total' => $total,
            'summary' => array_map(fn(int $c) => $c / 100, $s),
            'monthly' => $this->service->monthly(),
            'query'   => http_build_query(array_filter($f)),
        ]);
    }

    public function show(Request $request, Response $response, array $args): Response
    {
        $t = $this->cash->find((int)$args['id']) ?? throw new HttpNotFoundException($request);
        return $this->render($response, 'cash/show.twig', ['t' => $t, 'reversal' => $this->cash->reversalOf((int)$t['id'])]);
    }

    public function export(Request $request, Response $response): Response
    {
        $f = $this->filters($request->getQueryParams());
        $src = ['payment' => 'Paiement', 'expense' => 'Dépense', 'opening_balance' => 'Solde initial', 'reversal' => 'Annulation'];
        $rows = [];
        foreach ($this->cash->journalAll($f) as $r) {
            $rows[] = [
                date('d/m/Y', strtotime($r['transaction_date'])), $r['id'], $r['transaction_type'] === 'income' ? 'Entrée' : 'Sortie',
                $src[$r['source_type']] ?? $r['source_type'], $r['label'],
                str_replace('.', ',', $r['amount']), str_replace('.', ',', Money::toDb(Money::fromDb($r['running']))),
            ];
        }
        $csv = Csv::render(['Date', 'N° écriture', 'Type', 'Source', 'Libellé', 'Montant (DH)', 'Solde cumulé (DH)'], $rows);
        $this->audit->log((int)$request->getAttribute('user')['id'], 'cash_journal_exported', 'transaction', null, ['rows' => count($rows)] + array_filter($f));
        $response->getBody()->write($csv);
        return $response
            ->withHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->withHeader('Content-Disposition', 'attachment; filename="journal-caisse-' . date('Ymd') . '.csv"')
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }

    public function openingForm(Request $request, Response $response): Response
    {
        return $this->openingView($response, [], null);
    }

    public function openingSave(Request $request, Response $response): Response
    {
        $in = (array)$request->getParsedBody();
        if (!$this->session->consumeFormToken((string)($in['form_token'] ?? ''))) {
            $this->session->flash('warning', 'Ce formulaire a déjà été envoyé ou a expiré.');
            return $this->redirect($response, '/cash');
        }
        $raw = trim((string)($in['amount'] ?? ''));
        $neg = str_starts_with($raw, '-');
        $c   = Money::parse(ltrim($raw, '-'));
        if ($c === null) return $this->openingView($response, $in, 'Montant invalide (nombre, 2 décimales max ; négatif autorisé).', 422);

        $r = $this->service->setOpeningBalance($neg ? -$c : $c, (string)($in['date'] ?? ''), (int)$request->getAttribute('user')['id']);
        if (isset($r['error'])) return $this->openingView($response, $in, $r['error'], 422);

        $this->session->flash('success', 'Solde initial enregistré.');
        return $this->redirect($response, '/cash');
    }

    public function reconciliation(Request $request, Response $response): Response
    {
        return $this->render($response, 'cash/reconciliation.twig', ['issues' => $this->reconciliation->run(), 'summary' => array_map(fn(int $c) => $c / 100, $this->service->summary())]);
    }

    private function openingView(Response $response, array $v, ?string $error, int $status = 200): Response
    {
        $cur = $this->cash->currentOpening();
        return $this->render($response, 'cash/opening.twig', [
            'v' => $v + ['date' => date('Y-m-d')], 'error' => $error, 'current' => $cur,
            'form_token' => $this->session->issueFormToken(),
        ], $status);
    }

    /** Masque, pour un résident, l'identité des paiements (appartement, référence) et les motifs d'annulation. */
    private function anonymize(array $r): array
    {
        return CashService::anonymizeRow($r);
    }

    private function filters(array $q): array
    {
        $date = fn($v) => is_string($v) && ($d = \DateTimeImmutable::createFromFormat('!Y-m-d', $v)) && $d->format('Y-m-d') === $v ? $v : null;
        return [
            'from'   => $date($q['from'] ?? null),
            'to'     => $date($q['to'] ?? null),
            'type'   => in_array($q['type'] ?? '', ['income', 'expense'], true) ? $q['type'] : null,
            'source' => in_array($q['source'] ?? '', self::SOURCES, true) ? $q['source'] : null,
        ];
    }
}
