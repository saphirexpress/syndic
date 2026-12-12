<?php
declare(strict_types=1);

namespace App\Services;

use App\Repositories\PaymentRepository;
use App\Repositories\SettingRepository;
use Dompdf\Dompdf;
use Dompdf\Options;
use Slim\Views\Twig;

final class ReceiptService
{
    public function __construct(
        private Twig $view,
        private PaymentRepository $payments,
        private SettingRepository $settings,
        private string $cacheDir,
    ) {}

    /** @return string contenu binaire du PDF */
    public function render(array $payment): string
    {
        $html = $this->view->fetch('receipts/receipt.twig', [
            'p'        => $payment,
            'allocs'   => $this->payments->allocations((int)$payment['id']),
            'building' => $this->settings->get('building_name', 'Immeuble'),
            'currency' => 'DH',
            'generated_at' => new \DateTimeImmutable(),
        ]);

        $o = new Options();
        $o->set('isRemoteEnabled', false);
        $o->set('defaultFont', 'DejaVu Sans');
        $o->set('fontDir', $this->cacheDir);
        $o->set('fontCache', $this->cacheDir);
        $o->set('tempDir', $this->cacheDir);
        $o->set('chroot', dirname($this->cacheDir));

        $pdf = new Dompdf($o);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('A5', 'portrait');
        $pdf->render();
        return $pdf->output();
    }
}
