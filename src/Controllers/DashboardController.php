<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Services\DashboardService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

final class DashboardController extends BaseController
{
    public function __construct(Twig $view, private DashboardService $service)
    {
        parent::__construct($view);
    }

    public function index(Request $request, Response $response): Response
    {
        $q = $request->getQueryParams();
        [$y, $m] = DashboardService::period($q['year'] ?? null, $q['month'] ?? null);
        $data = $this->service->build($request->getAttribute('user'), $y, $m);

        return $this->render($response, 'dashboard/index.twig', [
            'd' => $data, 'message' => 'Syndic App - Application opérationnelle', 'year' => $y, 'month' => $m,
            'years' => $this->years($y),
        ])->withHeader('Cache-Control', 'no-store');
    }

    /** Années proposées : fenêtre récente + l'année sélectionnée si elle en sort (période ouverte par URL). */
    private function years(int $selected): array
    {
        $years = range((int)date('Y') + 1, max(2000, (int)date('Y') - 6));
        if (!in_array($selected, $years, true)) {
            $years[] = $selected;
            rsort($years);
        }
        return $years;
    }

    /** Données JSON (rafraîchissement automatique) : mêmes règles d'accès que la page. */
    public function data(Request $request, Response $response): Response
    {
        $q = $request->getQueryParams();
        [$y, $m] = DashboardService::period($q['year'] ?? null, $q['month'] ?? null);
        $response->getBody()->write(json_encode($this->service->build($request->getAttribute('user'), $y, $m), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        return $response->withHeader('Content-Type', 'application/json; charset=UTF-8')
            ->withHeader('Cache-Control', 'no-store')->withHeader('X-Content-Type-Options', 'nosniff');
    }
}
