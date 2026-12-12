<?php
declare(strict_types=1);

namespace App\Services;

use App\Repositories\ApartmentRepository;
use App\Repositories\CashRepository;
use App\Repositories\DashboardRepository;
use App\Repositories\ReportRepository;
use App\Repositories\SettingRepository;
use App\Support\Money;

/**
 * Construit les rapports sous forme d'un modèle neutre (blocs de tableaux) rendu ensuite en HTML, PDF, CSV et Excel :
 * un seul calcul, donc exactement les mêmes chiffres dans tous les formats. Montants en centimes (entiers).
 *
 * Colonnes : [libellé, type] avec type ∈ text | date (Y-m-d) | money (centimes) | int.
 * Recettes et dépenses sont NETTES des annulations (comme le tableau de bord) et sortent du journal de caisse.
 */
final class ReportService
{
    private const METHODS = ['cash' => 'Espèces', 'bank_transfer' => 'Virement', 'other' => 'Autre'];
    private const SHORT   = [1 => 'Janv.', 'Févr.', 'Mars', 'Avr.', 'Mai', 'Juin', 'Juil.', 'Août', 'Sept.', 'Oct.', 'Nov.', 'Déc.'];

    public function __construct(
        private ReportRepository $reports,
        private DashboardRepository $dashboard,
        private CashRepository $cash,
        private CashService $cashService,
        private ApartmentRepository $apartments,
        private SettingRepository $settings,
    ) {}

    /** Année valide (2000–2100) ou année courante. */
    public static function year(mixed $v): int
    {
        $y = filter_var($v, FILTER_VALIDATE_INT);
        return ($y !== false && $y >= 2000 && $y <= 2100) ? $y : (int)date('Y');
    }

    public function monthly(int $year, int $month): array
    {
        $from = sprintf('%04d-%02d-01', $year, $month);
        $to   = date('Y-m-t', strtotime($from));
        $next = date('Y-m-d', strtotime($from . ' +1 month'));

        $opening = Money::fromDb($this->cash->balanceBefore($from));
        $closing = Money::fromDb($this->cash->balanceBefore($next));

        $payRows = []; $income = 0;
        foreach ($this->reports->flowRows($from, $to, 'payment') as $r) {
            $amt = $this->signed($r);
            $income += $amt;
            $ref = (string)$r['payment_reference'];
            $payRows[] = [$r['transaction_date'], ($r['source_type'] === 'reversal' ? 'Annulation paiement ' : 'Paiement ') . $ref,
                          $r['apartment_number'] !== null ? 'Appt ' . $r['apartment_number'] : '', $amt];
        }
        $expRows = []; $expense = 0; $byCat = [];
        foreach ($this->reports->flowRows($from, $to, 'expense') as $r) {
            $amt = $this->signed($r);
            $expense += $amt;
            $label = (string)$r['expense_label'];
            $expRows[] = [$r['transaction_date'], ($r['source_type'] === 'reversal' ? 'Annulation — ' : '') . $label,
                          (string)$r['category_name'], $this->typeLabel((string)$r['category_type']), $amt];
            $k = $r['category_name'] . '|' . $r['category_type'];
            $byCat[$k] = ($byCat[$k] ?? 0) + $amt;
        }
        $adj = $closing - $opening - $income + $expense; // solde initial / correction éventuels

        $summary = [['Solde d\'ouverture', $opening], ['Recettes (cotisations encaissées, nettes)', $income], ['Dépenses payées (nettes)', -$expense]];
        if ($adj !== 0) $summary[] = ['Solde initial / correction', $adj];

        $contrib = [];
        $due = $paid = 0;
        foreach ($this->reports->contributions($year) as $r) {
            if ((int)$r['period_month'] !== $month) continue;
            $d = Money::fromDb($r['due']); $p = Money::fromDb($r['paid']);
            $due += $d; $paid += $p;
            $contrib[] = ['Appt ' . $r['apartment_number'], (string)$r['owner_name'], $d, $p, max(0, $d - $p), $this->statusLabel($d, $p)];
        }

        return [
            'title'    => 'Rapport mensuel — ' . DashboardService::MONTHS_LONG[$month] . ' ' . $year,
            'subtitle' => 'Du ' . date('d/m/Y', strtotime($from)) . ' au ' . date('d/m/Y', strtotime($to)),
            'slug'     => sprintf('rapport-mensuel-%04d-%02d', $year, $month),
            'landscape' => false,
            'notes'    => ['« Encaissé » = paiements valides affectés aux cotisations du mois ; il peut différer des recettes de caisse du mois (paiements en avance ou en retard).'],
            'blocks'   => [
                $this->block('Synthèse de caisse', [['Libellé', 'text'], ['Montant (DH)', 'money']], $summary, ['Solde de clôture', $closing]),
                $this->block('Recettes du mois', [['Date', 'date'], ['Libellé', 'text'], ['Appartement', 'text'], ['Montant (DH)', 'money']], $payRows, ['Total des recettes', '', '', $income], 'Aucune recette ce mois-ci.'),
                $this->block('Dépenses du mois', [['Date', 'date'], ['Libellé', 'text'], ['Catégorie', 'text'], ['Type', 'text'], ['Montant (DH)', 'money']], $expRows, ['Total des dépenses', '', '', '', $expense], 'Aucune dépense payée ce mois-ci.'),
                $this->categoryBlock($byCat, $expense),
                $this->block('Cotisations du mois par appartement', [['Appartement', 'text'], ['Propriétaire', 'text'], ['Attendu (DH)', 'money'], ['Encaissé (DH)', 'money'], ['Reste (DH)', 'money'], ['Statut', 'text']],
                    $contrib, ['Total', '', $due, $paid, max(0, $due - $paid), ''], 'Aucune cotisation générée pour ce mois.'),
            ],
        ] + $this->meta();
    }

    public function annual(int $year): array
    {
        $from = "$year-01-01"; $to = "$year-12-31";
        $flows = $this->dashboard->monthlyFlows($from, $to);
        $closings = $this->cashService->closingByMonth();

        $prev = Money::fromDb($this->cash->balanceBefore($from));
        $first = $prev; $tInc = $tExp = $tAdj = 0; $rows = [];
        for ($m = 1; $m <= 12; $m++) {
            $ym  = sprintf('%04d-%02d', $year, $m);
            $inc = Money::fromDb($flows[$ym]['income'] ?? '0');
            $exp = Money::fromDb($flows[$ym]['expense'] ?? '0');
            $close = $closings[$ym] ?? $prev;           // mois sans écriture : le solde se reporte
            $adj = $close - $prev - $inc + $exp;
            $rows[] = [DashboardService::MONTHS_LONG[$m], $prev, $inc, $exp, $adj, $close];
            $tInc += $inc; $tExp += $exp; $tAdj += $adj; $prev = $close;
        }

        $byCat = [];
        foreach ($this->reports->flowRows($from, $to, 'expense') as $r) {
            $k = $r['category_name'] . '|' . $r['category_type'];
            $byCat[$k] = ($byCat[$k] ?? 0) + $this->signed($r);
        }

        // Cotisations : une ligne par appartement, le payé de chaque mois puis les totaux de l'année.
        $apts = [];
        foreach ($this->reports->contributions($year) as $r) {
            $a = &$apts[$r['apartment_id']];
            $a ??= ['label' => 'Appt ' . $r['apartment_number'], 'm' => array_fill(1, 12, 0), 'due' => 0, 'paid' => 0];
            $d = Money::fromDb($r['due']); $p = Money::fromDb($r['paid']);
            $a['m'][(int)$r['period_month']] = $p; $a['due'] += $d; $a['paid'] += $p;
            unset($a);
        }
        $cols = [['Appartement', 'text']];
        for ($m = 1; $m <= 12; $m++) $cols[] = [self::SHORT[$m], 'money'];
        array_push($cols, ['Attendu', 'money'], ['Encaissé', 'money'], ['Reste', 'money']);
        $cRows = []; $totM = array_fill(1, 12, 0); $tDue = $tPaid = 0;
        foreach ($apts as $a) {
            $cRows[] = array_merge([$a['label']], array_values($a['m']), [$a['due'], $a['paid'], max(0, $a['due'] - $a['paid'])]);
            foreach ($a['m'] as $m => $v) $totM[$m] += $v;
            $tDue += $a['due']; $tPaid += $a['paid'];
        }
        $rate = $tDue > 0 ? (int)round($tPaid * 100 / $tDue) : 0;

        return [
            'title'    => 'Rapport annuel — ' . $year,
            'subtitle' => 'Du 01/01/' . $year . ' au 31/12/' . $year,
            'slug'     => 'rapport-annuel-' . $year,
            'landscape' => true,
            'notes'    => ['Recettes et dépenses nettes des annulations. Dans le tableau des cotisations, chaque mois indique le montant encaissé ; « Attendu » et « Reste » portent sur l\'année.'],
            'blocks'   => [
                $this->block('Évolution mensuelle de la caisse', [['Mois', 'text'], ['Ouverture (DH)', 'money'], ['Recettes (DH)', 'money'], ['Dépenses (DH)', 'money'], ['Solde initial / correction (DH)', 'money'], ['Clôture (DH)', 'money']],
                    $rows, ['Année ' . $year, $first, $tInc, $tExp, $tAdj, $prev]),
                $this->categoryBlock($byCat, array_sum($byCat)),
                $this->block('Cotisations par appartement', $cols, $cRows, array_merge(['Total'], array_values($totM), [$tDue, $tPaid, max(0, $tDue - $tPaid)]), 'Aucune cotisation générée cette année.'),
                $this->block('Recouvrement', [['Indicateur', 'text'], ['Valeur', 'text']],
                    [['Taux de recouvrement des cotisations', $rate . ' %']], null),
            ],
        ] + $this->meta();
    }

    /** @return array|null null si l'appartement n'existe pas */
    public function apartment(int $apartmentId, int $year): ?array
    {
        $apt = $this->apartments->find($apartmentId);
        if (!$apt) return null;

        $before = $this->reports->arrearsBefore($apartmentId, $year);
        $arrears = max(0, Money::fromDb($before['due']) - Money::fromDb($before['paid']));

        $rows = []; $due = $paid = 0;
        foreach ($this->reports->contributions($year, $apartmentId) as $r) {
            $d = Money::fromDb($r['due']); $p = Money::fromDb($r['paid']);
            $due += $d; $paid += $p;
            $rows[] = [DashboardService::MONTHS_LONG[(int)$r['period_month']], $d, $p, max(0, $d - $p), $this->statusLabel($d, $p)];
        }
        $remaining = max(0, $due - $paid);

        $pay = []; $total = 0;
        foreach ($this->reports->apartmentPayments($apartmentId, "$year-01-01", "$year-12-31") as $r) {
            $amt = Money::fromDb($r['amount']);
            $valid = $r['status'] === 'valid';
            if ($valid) $total += $amt;
            $pay[] = [$r['payment_date'], $r['payment_reference'], self::METHODS[$r['payment_method']] ?? '', $amt, $valid ? 'Valide' : 'Annulé'];
        }

        return [
            'title'    => 'Relevé de l\'appartement ' . $apt['apartment_number'] . ' — ' . $year,
            'subtitle' => 'Propriétaire : ' . $apt['owner_name'],
            'slug'     => 'releve-appartement-' . (preg_replace('/[^A-Za-z0-9]+/', '-', (string)$apt['apartment_number']) ?: $apartmentId) . '-' . $year,
            'landscape' => false,
            'notes'    => ['Les paiements annulés sont listés pour mémoire et ne sont pas comptés dans le total.'],
            'blocks'   => [
                $this->block('Situation', [['Libellé', 'text'], ['Montant (DH)', 'money']],
                    [['Arriérés avant ' . $year, $arrears], ['Cotisations de ' . $year, $due], ['Encaissé sur ' . $year, $paid]],
                    ['Total dû (arriérés inclus)', $arrears + $remaining]),
                $this->block('Cotisations de l\'année', [['Mois', 'text'], ['Attendu (DH)', 'money'], ['Encaissé (DH)', 'money'], ['Reste (DH)', 'money'], ['Statut', 'text']],
                    $rows, ['Total', $due, $paid, $remaining, ''], 'Aucune cotisation générée pour cette année.'),
                $this->block('Paiements de l\'année', [['Date', 'date'], ['Référence', 'text'], ['Mode', 'text'], ['Montant (DH)', 'money'], ['Statut', 'text']],
                    $pay, ['Total des paiements valides', '', '', $total, ''], 'Aucun paiement cette année.'),
            ],
        ] + $this->meta();
    }

    private function categoryBlock(array $byCat, int $total): array
    {
        ksort($byCat);
        $rows = [];
        foreach ($byCat as $k => $v) {
            [$name, $type] = explode('|', $k, 2);
            $rows[] = [$name, $this->typeLabel($type), $v];
        }
        return $this->block('Dépenses par catégorie', [['Catégorie', 'text'], ['Type', 'text'], ['Montant (DH)', 'money']], $rows, ['Total', '', $total], 'Aucune dépense payée.');
    }

    private function block(string $title, array $columns, array $rows, ?array $total, string $empty = ''): array
    {
        return ['title' => $title, 'columns' => $columns, 'rows' => $rows, 'total' => $total, 'empty' => $empty];
    }

    private function meta(): array
    {
        return ['building' => $this->settings->get('building_name', 'Immeuble'), 'generated_at' => date('d/m/Y H:i')];
    }

    private function signed(array $r): int
    {
        $a = Money::fromDb($r['amount']);
        return $r['source_type'] === 'reversal' ? -$a : $a;
    }

    private function typeLabel(string $t): string
    {
        return $t === 'fixed' ? 'Fixe' : 'Variable';
    }

    private function statusLabel(int $due, int $paid): string
    {
        return $paid >= $due ? 'Payée' : ($paid > 0 ? 'Partielle' : 'Impayée');
    }
}
