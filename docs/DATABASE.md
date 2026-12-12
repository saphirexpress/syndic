# Base de données — modèle relationnel

MySQL 8, InnoDB, utf8mb4. Montants en `DECIMAL(12,2)`. Schéma défini par `database/migrations/*.sql`.

## Relations

```
apartments 1──* users                 (users.apartment_id, NULL pour l'admin)
apartments 1──* contributions         (unique appartement+année+mois)
apartments 1──* payments
payments   1──* payment_allocations *──1 contributions   (unique paiement+cotisation)
expense_categories 1──* recurring_expenses
expense_categories 1──* expenses
recurring_expenses 1──* expenses      (unique recurring_expense_id+period)
users      1──* payments / expenses / transactions   (created_by)
users      1──* audit_logs            (user_id, SET NULL à la suppression)
```

Toutes les clés étrangères sont en `ON DELETE RESTRICT` (sauf `audit_logs.user_id`) : aucune donnée financière
ne peut être supprimée en cascade. Les appartements se désactivent (`is_active`), ils ne se suppriment pas.

## Tables

| Table | Rôle | Contraintes notables |
|---|---|---|
| `apartments` | Appartements | `apartment_number` unique |
| `users` | Comptes | `email` unique ; CHECK : un `resident` a obligatoirement un `apartment_id` |
| `contributions` | Cotisations dues | unique (appartement, année, mois) ; mois 1–12 ; montant > 0 |
| `payments` | Paiements encaissés | `payment_reference` unique ; montant > 0 ; `status` valid/cancelled |
| `payment_allocations` | Paiement → cotisation(s) | unique (paiement, cotisation) ; montant > 0 |
| `expense_categories` | Catégories fixes/variables | `name` unique |
| `recurring_expenses` | Modèles récurrents | `end_date` ≥ `start_date` |
| `expenses` | Dépenses réelles | unique (modèle récurrent, `period`) : pas de double génération |
| `transactions` | Journal de caisse | unique (`source_type`, `source_id`, `transaction_type`) : pas de double écriture |
| `settings` | Paramètres clé/valeur | `setting_key` unique |
| `audit_logs` | Historique des opérations sensibles | `details` en JSON |
| `schema_migrations` | Suivi des migrations (créée par le migrateur) | |

## Écarts par rapport à la spécification (justifiés)

- **Ordre des migrations** : `apartments` (001) avant `users` (002), car `users.apartment_id` y fait référence.
- **`payments.status`, `cancelled_at`, `cancelled_by`, `cancel_reason`** : nécessaires pour tracer l'annulation d'un paiement sans le supprimer (Phase 5).
- **`expenses.period`** : premier jour de la période d'une dépense récurrente ; sert à la contrainte d'unicité (Phase 6).
- **`transactions`** : une annulation crée une écriture `source_type='reversal'`, `source_id` = id de la transaction annulée,
  de type opposé. La contrainte unique empêche d'annuler deux fois la même écriture. Le solde initial
  (`opening_balance`) a `source_id` NULL ; son unicité sera garantie par le service (Phase 7).
- **`users.apartment_id`** : FK en `ON UPDATE RESTRICT` (MySQL interdit un CHECK sur une colonne de FK en CASCADE).

## Commandes

```bash
docker compose exec app php bin/migrate.php        # applique les migrations non jouées
docker compose exec app php bin/seed.php           # catégories + paramètres (+ 5 appartements si APP_ENV=local|testing)
docker compose exec app php bin/verify-schema.php  # vérifie moteur, types, FK et contraintes (rollback)
```

Sans Docker (production) : `php bin/migrate.php` puis `php bin/seed.php` (les appartements de démo sont ignorés
hors `local`/`testing`).

Une migration déjà appliquée ne doit **jamais** être modifiée (le migrateur compare un checksum et refuse) :
créer une nouvelle migration `012_…sql`. Écrire une instruction DDL par fichier de préférence (le DDL MySQL n'est pas transactionnel).
