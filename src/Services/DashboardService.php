<?php
declare(strict_types=1);

namespace App\Services;

use App\Repositories\ApartmentRepository;
use App\Repositories\DashboardRepository;
use App\Support\Money;

/** Construit les données du tableau de bord (KPI, graphiques, dernières opérations) selon le rôle. */
final class DashboardService
{
    public const MONTHS_LONG  = [1 => 'Janvier', 'Février', 'Mars', 'Avril', 'Mai', 'Juin', 'Juillet', 'Août', 'Septembre', 'Octobre', 'Novembre', 'Décembre'];
    private const MONTHS_SHORT = [1 => 'Janv.', 'Févr.', 'Mars', 'Avr.', 'Mai', 'Juin', 'Juil.', 'Août', 'Sept.', 'Oct.', 'Nov.', 'Déc.'];

    public function __construct(
        private DashboardRepository $repo,
        private CashService $cash,
        private ApartmentRepository $apartments,
        private ApartmentService $apartmentService,
    ) {}

    /** Période valide (mois 1-12, année 2000-2100), sinon mois courant. @return array{0:int,1:int} */
    public static function period(mixed $year, mixed $month): array
    {
        $y = (int)$year; $m = (int)$month;
        return ($m >= 1 && $m <= 12 && $y >= 2000 && $y <= 2100) ? [$y, $m] : [(int)date('Y'), (int)date('n')];
    }

    public function build(array $user, int $year, int $month): array
    {
        $isAdmin = $user['role'] === 'admin';
        $end   = new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month));
        $start = $end->modify('-11 months');
        $from  = $start->format('Y-m-d');
        $to    = $end->modify('last day of this month')->format('Y-m-d');
        $fromYm = (int)$start->format('Y') * 12 + (int)$start->format('n');
        $toYm   = $year * 12 + $month;

        $months = [];                                   // 12 mois de la fenêtre
        for ($i = 0; $i < 12; $i++) {
            $d = $start->modify("+$i months");
            $months[] = ['ym' => $d->format('Y-m'), 'label' => self::MONTHS_SHORT[(int)$d->format('n')] . ' ' . $d->format('Y')];
        }

        // --- KPI ---
        $flows   = $this->repo->monthlyFlows($from, $to);
        $cur     = $flows[$end->format('Y-m')] ?? ['income' => '0', 'expense' => '0'];
        $contrib = $this->repo->contributionTotals($year, $month);
        $expected  = Money::fromDb($contrib['expected']);
        $collected = Money::fromDb($contrib['collected']);
        $kpis = [
            'balance'   => $this->cash->summary()['balance'] / 100,
            'income'    => Money::fromDb($cur['income']) / 100,
            'expense'   => Money::fromDb($cur['expense']) / 100,
            'expected'  => $expected / 100,
            'collected' => $collected / 100,
            'remaining' => max(0, $expected - $collected) / 100,
            'rate'      => $expected > 0 ? (int)round($collected * 100 / $expected) : 0,
        ];
        if (!$isAdmin) {   // le taux de recouvrement de l'immeuble et les retards des voisins ne sont pas exposés aux résidents
            unset($kpis['expected'], $kpis['collected'], $kpis['remaining'], $kpis['rate']);
        }
        if ($isAdmin) {
            $late = $this->repo->lateApartments($year, $month);
            $kpis['apartments_total'] = (int)$late['total'];
            $kpis['apartments_late']  = (int)$late['late'];
            $kpis['apartments_ok']    = (int)$late['total'] - (int)$late['late'];
        }

        // --- Graphique 1 : recettes / dépenses sur 12 mois ---
        $chartFlows = ['labels' => array_column($months, 'label'), 'income' => [], 'expense' => []];
        foreach ($months as $m) {
            $chartFlows['income'][]  = Money::fromDb($flows[$m['ym']]['income'] ?? '0') / 100;
            $chartFlows['expense'][] = Money::fromDb($flows[$m['ym']]['expense'] ?? '0') / 100;
        }

        // --- Graphique 2 : dépenses fixes / variables (12 mois, nettes des annulations) ---
        $split = $this->repo->expenseSplit($from, $to);
        $chartSplit = ['labels' => ['Dépenses fixes', 'Dépenses variables'],
            'values' => [Money::fromDb($split['fixed'] ?? '0') / 100, Money::fromDb($split['variable'] ?? '0') / 100]];

        // --- Graphique 3 : évolution du solde (report d'un mois sur l'autre) ---
        $closing = $this->cash->closingByMonth();
        $carry = 0;
        foreach ($closing as $ym => $c) { if ($ym < $months[0]['ym']) $carry = $c; else break; }
        $chartBalance = ['labels' => array_column($months, 'label'), 'values' => []];
        foreach ($months as $m) {
            if (isset($closing[$m['ym']])) $carry = $closing[$m['ym']];
            $chartBalance['values'][] = $carry / 100;
        }

        // --- Graphique 4 : suivi des cotisations ---
        if ($isAdmin) {
            $rows = $this->repo->byApartment($fromYm, $toYm);
            $chartContrib = ['title' => 'Cotisations par appartement (12 mois)', 'labels' => [], 'paid' => [], 'remaining' => []];
            foreach ($rows as $r) {
                $due = Money::fromDb($r['due']); $paid = Money::fromDb($r['paid']);
                $chartContrib['labels'][] = 'Appt ' . $r['label'];
                $chartContrib['paid'][] = min($paid, $due) / 100;
                $chartContrib['remaining'][] = max(0, $due - $paid) / 100;
            }
        } else {
            $byMonth = $user['apartment_id'] ? $this->repo->byMonthForApartment((int)$user['apartment_id'], $fromYm, $toYm) : [];
            $chartContrib = ['title' => 'Mes cotisations (12 mois)', 'labels' => array_column($months, 'label'), 'paid' => [], 'remaining' => []];
            foreach ($months as $m) {
                $due = Money::fromDb($byMonth[$m['ym']]['due'] ?? '0'); $paid = Money::fromDb($byMonth[$m['ym']]['paid'] ?? '0');
                $chartContrib['paid'][] = min($paid, $due) / 100;
                $chartContrib['remaining'][] = max(0, $due - $paid) / 100;
            }
        }

        // --- Dernières opérations ---
        $latest = [];
        foreach ($this->repo->latest(10) as $r) {
            if (!$isAdmin) $r = CashService::anonymizeRow($r);
            $latest[] = [
                'id' => (int)$r['id'], 'date' => date('d/m/Y', strtotime($r['transaction_date'])), 'label' => $r['label'],
                'context' => $isAdmin ? ($r['apartment_number'] !== null ? 'Appt ' . $r['apartment_number'] : ($r['category_name'] ?? '')) : ($r['category_name'] ?? ''),
                'type' => $r['transaction_type'], 'amount' => (float)$r['amount'],
            ];
        }

        $data = [
            'role' => $user['role'],
            'period' => ['year' => $year, 'month' => $month, 'label' => self::MONTHS_LONG[$month] . ' ' . $year],
            'kpis' => $kpis,
            'charts' => ['flows' => $chartFlows, 'split' => $chartSplit, 'balance' => $chartBalance, 'contrib' => $chartContrib],
            'latest' => $latest,
        ];
        if (!$isAdmin && $user['apartment_id']) $data['mine'] = $this->mine((int)$user['apartment_id'], $year, $month);
        return $data;
    }

    /** Situation du résident : son appartement uniquement. */
    private function mine(int $apartmentId, int $year, int $month): array
    {
        $apt = $this->apartments->find($apartmentId);
        $contributions = $this->apartments->contributions($apartmentId);
        $s = $this->apartmentService->summary($contributions);
        $period = null;
        foreach ($contributions as $c) {
            if ((int)$c['period_year'] === $year && (int)$c['period_month'] === $month) {
                $period = ['amount' => (float)$c['amount'], 'paid' => (float)$c['paid'], 'status' => $c['status']];
            }
        }
        return [
            'apartment_id' => $apartmentId, 'apartment_number' => $apt['apartment_number'] ?? '',
            'up_to_date' => $s['up_to_date'], 'overdue_count' => $s['overdue_count'],
            'remaining' => $s['remaining'], 'period' => $period,
        ];
    }
}
