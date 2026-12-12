<?php
declare(strict_types=1);

namespace App\Database;

use PDO;

/** Données initiales idempotentes (peut être relancé sans créer de doublons). */
final class Seeder
{
    public function __construct(private PDO $pdo) {}

    /** Catégories et paramètres : nécessaires dans tous les environnements. */
    public function seedReference(): void
    {
        $cat = $this->pdo->prepare(
            'INSERT IGNORE INTO expense_categories (name, type, description) VALUES (?, ?, ?)'
        );
        foreach ([
            ['Femme de ménage',        'fixed',    'Salaire mensuel de la femme de ménage'],
            ['Électricité',            'fixed',    'Électricité des parties communes'],
            ['Produits de nettoyage',  'variable', 'Détergent, eau de Javel, etc.'],
            ['Consommables',           'variable', 'Sacs-poubelle, ampoules, etc.'],
            ['Réparations',            'variable', 'Réparations des parties communes'],
            ['Interventions techniques','variable','Plombier, électricien, ascensoriste, etc.'],
        ] as $row) {
            $cat->execute($row);
        }

        $set = $this->pdo->prepare('INSERT IGNORE INTO settings (setting_key, setting_value) VALUES (?, ?)');
        foreach ([
            ['monthly_contribution', '100'],
            ['currency',             'MAD'],
            ['building_name',        'Immeuble Syndic'],
        ] as $row) {
            $set->execute($row);
        }
    }

    /** Appartements de démonstration : jamais en production. */
    public function seedDemo(): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT IGNORE INTO apartments (apartment_number, owner_name, resident_name, phone, email)
             VALUES (?, ?, ?, ?, ?)'
        );
        $n = 0;
        foreach ([
            ['1', 'Propriétaire Démo 1', 'Résident Démo 1', '0600000001', 'demo1@example.test'],
            ['2', 'Propriétaire Démo 2', 'Résident Démo 2', '0600000002', 'demo2@example.test'],
            ['3', 'Propriétaire Démo 3', 'Résident Démo 3', '0600000003', 'demo3@example.test'],
            ['4', 'Propriétaire Démo 4', 'Résident Démo 4', '0600000004', 'demo4@example.test'],
            ['5', 'Propriétaire Démo 5', 'Résident Démo 5', '0600000005', 'demo5@example.test'],
        ] as $row) {
            $stmt->execute($row);
            $n += $stmt->rowCount();
        }
        return $n;
    }
}
