<?php
declare(strict_types=1);

namespace App\Services;

use App\Repositories\AuditLogRepository;
use App\Repositories\ContributionRepository;
use App\Repositories\SettingRepository;
use App\Support\Money;

final class ContributionService
{
    public function __construct(
        private ContributionRepository $contributions,
        private SettingRepository $settings,
        private AuditLogRepository $audit,
    ) {}

    /** Montant mensuel (paramètre monthly_contribution, 100 par défaut). */
    public function monthlyAmount(): string
    {
        $c = Money::parse($this->settings->get('monthly_contribution', '100') ?? '100');
        return Money::toDb($c !== null && $c > 0 ? $c : 10000);
    }

    /** Génère les cotisations d'un mois. Idempotent. @return array{error?:string,created?:int,existing?:int} */
    public function generate(int $year, int $month, int $actorId): array
    {
        if ($month < 1 || $month > 12 || $year < 2000 || $year > 2100) {
            return ['error' => 'Période invalide.'];
        }
        $active  = $this->contributions->countActiveApartments();
        $created = $this->contributions->generate($year, $month, $this->monthlyAmount());
        $this->audit->log($actorId, 'contributions_generated', 'contribution', null, [
            'year' => $year, 'month' => $month, 'created' => $created, 'active_apartments' => $active,
        ]);
        return ['created' => $created, 'existing' => max(0, $active - $created)];
    }
}
