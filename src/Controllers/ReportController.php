<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Repositories\ApartmentRepository;
use App\Repositories\AuditLogRepository;
use App\Services\DashboardService;
use App\Services\ReportPdf;
use App\Services\ReportService;
use App\Support\ReportExport;
use App\Support\Xlsx;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpNotFoundException;
use Slim\Views\Twig;

/**
 * Rapports : mensuel et annuel (administrateur), relevé d'appartement (administrateur : tous ; résident : le sien).
 * Formats : page HTML (défaut), PDF, Excel (xlsx) et CSV, tous issus du même modèle de ReportService.
 */
final class ReportController extends BaseController
{
    private const FORMATS = ['html', 'pdf', 'xlsx', 'csv'];

    public function __construct(
        Twig $view,
        private ReportService $service,
        private ReportPdf $pdf,
        private ApartmentRepository $apartments,
        private AuditLogRepository $audit,
    ) {
        parent::__construct($view);
    }

    public function index(Request $request, Response $response): Response
    {
        $user = $request->getAttribute('user');
        $y = (int)date('Y');
        return $this->render($response, 'reports/index.twig', [
            'is_admin' => $user['role'] === 'admin',
            'apartments' => $user['role'] === 'admin' ? $this->apartments->allActive() : [],
            'own_apartment' => (int)($user['apartment_id'] ?? 0),
            'years' => range($y + 1, max(2000, $y - 8)), 'year' => $y, 'month' => (int)date('n'),
        ]);
    }

    public function monthly(Request $request, Response $response): Response
    {
        $q = $request->getQueryParams();
        [$y, $m] = DashboardService::period($q['year'] ?? null, $q['month'] ?? null);
        return $this->output($request, $response, $this->service->monthly($y, $m), '/reports/monthly', ['year' => $y, 'month' => $m]);
    }

    public function annual(Request $request, Response $response): Response
    {
        $y = ReportService::year($request->getQueryParams()['year'] ?? null);
        return $this->output($request, $response, $this->service->annual($y), '/reports/annual', ['year' => $y]);
    }

    public function apartment(Request $request, Response $response): Response
    {
        $user = $request->getAttribute('user');
        $q = $request->getQueryParams();
        if ($user['role'] === 'admin') {
            $id = (int)($q['apartment_id'] ?? 0);
        } else {
            // Un résident n'accède qu'à son propre relevé, même s'il fournit un autre identifiant.
            $id = (int)($user['apartment_id'] ?? 0);
            if ($id === 0 || (isset($q['apartment_id']) && (int)$q['apartment_id'] !== $id)) {
                throw new HttpForbiddenException($request, 'Vous n\'avez pas accès à ce relevé.');
            }
        }
        $y = ReportService::year($q['year'] ?? null);
        $report = $this->service->apartment($id, $y) ?? throw new HttpNotFoundException($request);
        return $this->output($request, $response, $report, '/reports/apartment', ['apartment_id' => $id, 'year' => $y]);
    }

    private function output(Request $request, Response $response, array $report, string $path, array $params): Response
    {
        $f = $request->getQueryParams()['format'] ?? 'html';
        $format = in_array($f, self::FORMATS, true) ? $f : 'html';

        if ($format === 'html') {
            return $this->render($response, 'reports/show.twig', ['r' => $report, 'path' => $path, 'query' => http_build_query($params)])
                ->withHeader('Cache-Control', 'no-store');
        }

        [$body, $mime] = match ($format) {
            'pdf'  => [$this->pdf->render($report), 'application/pdf'],
            'xlsx' => [Xlsx::build($report), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
            'csv'  => [ReportExport::csv($report), 'text/csv; charset=UTF-8'],
        };
        $this->audit->log((int)$request->getAttribute('user')['id'], 'report_exported', 'report', null, ['report' => $report['slug'], 'format' => $format]);
        $response->getBody()->write($body);
        return $response
            ->withHeader('Content-Type', $mime)
            ->withHeader('Content-Disposition', 'attachment; filename="' . $report['slug'] . '.' . $format . '"')
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }
}
