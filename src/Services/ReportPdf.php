<?php
declare(strict_types=1);

namespace App\Services;

use Dompdf\Dompdf;
use Dompdf\Options;
use Slim\Views\Twig;

/** Rend un rapport (modèle de ReportService) en PDF A4 avec Dompdf (aucune ressource distante). */
final class ReportPdf
{
    public function __construct(private Twig $view, private string $cacheDir) {}

    public function render(array $report): string
    {
        $html = $this->view->fetch('reports/pdf.twig', ['r' => $report]);

        $o = new Options();
        $o->set('isRemoteEnabled', false);
        $o->set('defaultFont', 'DejaVu Sans');
        $o->set('fontDir', $this->cacheDir);
        $o->set('fontCache', $this->cacheDir);
        $o->set('tempDir', $this->cacheDir);
        $o->set('chroot', dirname($this->cacheDir));

        $pdf = new Dompdf($o);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('A4', $report['landscape'] ? 'landscape' : 'portrait');
        $pdf->render();
        return $pdf->output();
    }
}
