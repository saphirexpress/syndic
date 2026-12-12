<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Repositories\ContributionRepository;
use App\Services\ContributionService;
use App\Support\Money;
use App\Support\Session;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

final class ContributionController extends BaseController
{
    public function __construct(
        Twig $view,
        private ContributionRepository $contributions,
        private ContributionService $service,
        private Session $session,
    ) {
        parent::__construct($view);
    }

    public function index(Request $request, Response $response): Response
    {
        $q    = $request->getQueryParams();
        $now  = new \DateTimeImmutable();
        $year = (int)($q['year'] ?? $now->format('Y'));
        $mon  = (int)($q['month'] ?? $now->format('n'));
        if ($mon < 1 || $mon > 12 || $year < 2000 || $year > 2100) { $year = (int)$now->format('Y'); $mon = (int)$now->format('n'); }
        $view = in_array($q['view'] ?? '', ['unpaid', 'partial'], true) ? $q['view'] : 'month';

        $rows = $view === 'month'
            ? $this->contributions->monthOverview($year, $mon)
            : $this->contributions->listOpen($view, (int)$now->format('Y'), (int)$now->format('n'));

        $expected = $paid = 0;
        foreach ($rows as $r) {
            if ($r['amount'] === null) continue;
            $expected += Money::fromDb($r['amount']);
            $paid     += Money::fromDb($r['paid']);
        }
        return $this->render($response, 'contributions/index.twig', [
            'rows' => $rows, 'view' => $view, 'year' => $year, 'month' => $mon,
            'expected' => $expected / 100, 'collected' => $paid / 100, 'remaining' => max(0, $expected - $paid) / 100,
            'monthly_amount' => $this->service->monthlyAmount(),
            'now_year' => (int)$now->format('Y'),
        ]);
    }

    public function generate(Request $request, Response $response): Response
    {
        $b = (array)$request->getParsedBody();
        $year = (int)($b['year'] ?? 0);
        $mon  = (int)($b['month'] ?? 0);
        $r = $this->service->generate($year, $mon, (int)$request->getAttribute('user')['id']);

        if (isset($r['error'])) {
            $this->session->flash('danger', $r['error']);
            return $this->redirect($response, '/contributions');
        }
        $this->session->flash('success', sprintf('%d cotisation(s) créée(s), %d déjà existante(s).', $r['created'], $r['existing']));
        return $this->redirect($response, "/contributions?year=$year&month=$mon");
    }
}
