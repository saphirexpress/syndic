<?php
declare(strict_types=1);

namespace App\Services;

use App\Repositories\ReconciliationRepository;

/** Rapprochement : détecte toute incohérence entre le journal de caisse et les documents sources. */
final class ReconciliationService
{
    private const MESSAGES = [
        'payment_missing_entry'           => 'Paiement sans écriture de caisse',
        'payment_entry_mismatch'          => 'Écriture de caisse différente du paiement (montant ou date)',
        'payment_allocation_mismatch'     => 'Total des affectations différent du montant du paiement',
        'payment_cancel_missing_reversal' => 'Paiement annulé sans écriture inverse correspondante',
        'payment_valid_but_reversed'      => 'Paiement valide alors que son écriture est annulée',
        'expense_paid_missing_entry'      => 'Dépense payée sans sortie de caisse',
        'expense_entry_mismatch'          => 'Écriture de caisse différente de la dépense (montant ou date)',
        'expense_pending_has_entry'       => 'Dépense en attente ayant une écriture de caisse',
        'expense_cancel_missing_reversal' => 'Dépense annulée sans écriture inverse correspondante',
        'entry_orphan_payment'            => 'Écriture référençant un paiement inexistant',
        'entry_orphan_expense'            => 'Écriture référençant une dépense inexistante',
        'entry_orphan_reversal'           => 'Annulation référençant une écriture inexistante',
        'reversal_mismatch'               => 'Annulation incohérente avec l\'écriture annulée (montant, sens ou chaînage)',
        'opening_multiple'                => 'Plusieurs soldes initiaux en vigueur',
        'contribution_status_mismatch'    => 'Statut de cotisation différent des paiements affectés',
        'contribution_overpaid'           => 'Cotisation payée au-delà de son montant',
    ];

    public function __construct(private ReconciliationRepository $repo) {}

    /** @return list<array{code:string,message:string,id:int,ref:string,expected:?string,found:?string}> */
    public function run(): array
    {
        $issues = [];
        foreach ($this->repo->checks() as $code => $rows) {
            foreach ($rows as $r) {
                $issues[] = [
                    'code' => $code, 'message' => self::MESSAGES[$code] ?? $code, 'id' => (int)$r['id'],
                    'ref' => (string)($r['ref'] ?? ''), 'expected' => $r['expected'] ?? null, 'found' => $r['found'] ?? null,
                ];
            }
        }
        return $issues;
    }
}
