<?php
declare(strict_types=1);

namespace App\Support;

use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

/** Fonctions Twig évaluées au moment du rendu (après les middlewares). */
final class TwigExtension extends AbstractExtension
{
    private const MONTHS = [1 => 'Janvier', 'Février', 'Mars', 'Avril', 'Mai', 'Juin', 'Juillet', 'Août',
        'Septembre', 'Octobre', 'Novembre', 'Décembre'];

    public function __construct(private Session $session) {}

    public function getFilters(): array
    {
        return [new TwigFilter('report_cell', fn($v, string $type) => ReportExport::display($v, $type))];
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('csrf_token', fn() => $this->session->csrfToken()),
            new TwigFunction('auth_user', fn() => $this->session->currentUser()),
            new TwigFunction('flash_messages', fn() => $this->session->pullFlash()),
            new TwigFunction('month_name', fn(int $m) => self::MONTHS[$m] ?? ''),
        ];
    }
}
