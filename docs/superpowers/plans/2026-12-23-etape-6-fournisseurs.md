# Étape 6 — Fournisseurs : plan d'implémentation

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Suivre ce que chaque boutique doit à chaque fournisseur (arrivages à crédit, paiements en caisse ou hors caisse, avoirs) et gérer le renvoi d'articles défectueux.

**Architecture:** Un grand livre en ajout seul (`supplier_ledger_entries`), écrit uniquement par `App\Support\SupplierAccount`, donne tous les soldes par somme. Chaque paiement est un document `supplier_payments`, relié à une ligne de caisse s'il vient de la caisse ; il remplace `PaySupplier`. Les retours vivent dans la boutique qui renvoie, leur effet d'argent dans le compte de la boutique qui a acheté.

**Tech Stack:** Laravel 13, PHP 8.3, MySQL 8.4, Blade + Alpine 3 + Tailwind 4, spatie/laravel-permission 8, spatie/laravel-activitylog 4.12.

**Spec:** [docs/superpowers/specs/2026-12-23-etape-6-fournisseurs-design.md](../specs/2026-12-23-etape-6-fournisseurs-design.md) (et SPEC.md, CLAUDE.md)

## Global Constraints

- Montants : entiers FCFA. `supplier_ledger_entries.amount` signé (+ la boutique doit plus), jamais 0. `supplier_payments.amount` > 0.
- `supplier_ledger_entries` et `supplier_payments` refusent `updating`/`deleting` (`LogicException`). Jamais `saveQuietly`, `createQuietly`, `insert`, `upsert` sur un modèle `BelongsToShop`.
- Invariants après chaque écriture : reste dû de chaque arrivage ≥ 0 ; jamais un reste dû et un avoir disponible ensemble sur un compte (boutique + fournisseur) ; paiement de source caisse = exactement une ligne de caisse de même montant signé, hors caisse = aucune.
- `purchases.total` ne change jamais après l'enregistrement.
- Ordre des verrous : boutiques par id croissant (retour et comptes), puis fournisseur, retour, arrivages, articles. Les soldes se lisent après le verrou.
- `BelongsToShop` force la boutique d'un gérant : toute écriture dans le compte d'une **autre** boutique est réservée au patron (envoi, réponse ou annulation d'un retour qui contient un article acheté ailleurs).
- Hors caisse, annulation de paiement, correction de compte, archivage : patron seul. Le coffre demande `caisse.coffre` en plus.
- Moyens : espèces et mobile money (`CashBucket`), référence obligatoire en mobile money, hors caisse compris. Pas de banque.
- Montants visibles avec `marges.voir` ou `fournisseurs.payer` ; prix ligne par ligne avec `marges.voir` seulement.
- À un non-patron, ne jamais nommer la boutique qui a acheté un appareil.
- Règles refusées : `StockRuleViolation` (champ => message), converties en erreurs de validation par les contrôleurs. Droits : `allowed()` statique par action, pas de policy.
- Texte affiché : « facture fournisseur » (ou « facture »), jamais « arrivage » ; code, tables, routes et URL gardent `purchase` / `arrivages`. Les tâches 1 à 5 l'appliquent aux textes qu'elles écrivent, la tâche 6 renomme le reste.
- Interface en français, mobile d'abord, composants existants, pagination 25, `fcfa()`.
- Tests MySQL : `source .superpowers/env.sh && php artisan test` ; format : `php vendor/bin/pint` avant chaque commit. Commits terminés par `Co-Authored-By: Claude Opus 5.6 <noreply@anthropic.com>`.

## Review Focus

1. Double tap sur une réponse partielle (« 1 chargeur en avoir » sur 5) : une seule réponse, 4 pièces encore en attente (Task 8, `test_reponse_partielle_double_envoi`).
2. Arrivage dont la date limite est aujourd'hui : « à payer », pas « en retard » ; en retard demain (Task 2, `test_etat_de_l_arrivage`).
3. Écran de paiement ouvert avant qu'un autre paiement passe : le second, devenu trop élevé, est refusé avec le reste réel (Task 2, `test_paiement_perime_refuse`).
4. Nom de fournisseur identique aux accents, majuscules ou espaces près : message de validation, jamais une erreur 500 (Task 1, `test_nom_deja_pris_malgre_accents_et_espaces`).
5. IMEI de remplacement déjà en stock dans une autre boutique : refusé, sans rien écrire ni nommer la boutique à un gérant (Task 8, `test_remplacement_imei_deja_en_stock`).

---

### Task 1: Fiches fournisseurs et droits

**Files:**
- Create: migrations `2026_12_23_060000_create_suppliers_table.php`, `2026_12_23_060001_grant_supplier_permissions.php` ; `app/Models/Supplier.php` ; `database/factories/SupplierFactory.php` ; `app/Support/SupplierAccess.php` ; `app/Http/Requests/SupplierRequest.php` ; `app/Http/Controllers/SupplierController.php` ; `resources/views/suppliers/{index,form,show}.blade.php`
- Modify: `config/nonke_permissions.php`, `routes/web.php`, `app/Support/Navigation.php`, `app/Support/ActivityPresenter.php` (nom `fournisseur` « Fournisseurs » et champs), `app/Providers/AppServiceProvider.php` (morph `supplier`)
- Test: `tests/Feature/SupplierTest.php`

**Interfaces:**
- Produces:
  - `suppliers` : `name` (120, unique), `contact_name` (120), `phone`, `phone2` (char 10, index sur `phone`), `city` (80), `address` (255), `payment_terms_days`, `warranty_days` (unsigned small, défaut 0), `note` (text), `archived_at`, timestamps ; tout nullable sauf nom et délais.
  - `Supplier` (sans `BelongsToShop`) : `scopeActive`, `isArchived()`, `purchases(): HasMany` ; journal `fournisseur`, `shop_id` null, comme `Customer`.
  - `SupplierAccess::seesSuppliers(User): bool` (`stock.acheter`, `fournisseurs.gerer|payer|retourner` ou `marges.voir`) ; `SupplierAccess::seesAmounts(User): bool` (`marges.voir` ou `fournisseurs.payer`).
  - Droits : `fournisseurs.gerer` « Créer et modifier les fiches fournisseurs », `fournisseurs.payer` « Payer un fournisseur depuis la caisse de sa boutique », `fournisseurs.retourner` « Renvoyer un article au fournisseur et noter sa réponse », groupe « Stock et SAV » ; seul `fournisseurs.retourner` dans `defaults.gerant`.
  - Routes `/fournisseurs` : `fournisseurs.index|create|store|show|edit|update`, `fournisseurs.archive|restore` (PATCH, patron). `store` accepte `fournisseurs.gerer` ou `stock.acheter` et répond en JSON 201 `{id, name, payment_terms_days, warranty_days}` si `expectsJson()`.

- [ ] **Step 1: Tests**
  - `test_gerer_cree_et_modifie_une_fiche` : numéros normalisés à 10 chiffres ; ligne de journal `fournisseur` avec `shop_id` null.
  - `test_stock_acheter_cree_en_json_mais_ne_modifie_pas` : POST JSON 201 ; PUT 403.
  - `test_nom_deja_pris_malgre_accents_et_espaces` : « Grossiste Adjamé » existe ; « grossiste  adjame » → erreur sur `name`, même avec `confirm_similar`.
  - `test_nom_proche_demande_confirmation` : « Grossiste Adjamee » → erreur ; accepté avec `confirm_similar=1`.
  - `test_delais_invalides_refuses` : −1, 1.5, 400 pour `payment_terms_days` ; même chose pour `warranty_days` avec 1000 (max 365 et 730).
  - `test_archivage_reserve_au_patron` et `test_reactivation`.
  - `test_acces_liste` : vendeur sans droit → 403 ; gérant (droit `retourner` par défaut) → 200 ; entrée de menu visible selon `seesSuppliers`.
  - `test_migration_des_droits` : un gérant avec `stock.acheter` et sans droit fournisseur, puis `(require database_path('migrations/2026_12_23_060001_grant_supplier_permissions.php'))->up()` → il a `fournisseurs.payer` et `fournisseurs.retourner` ; un vendeur avec `stock.acheter` a `payer` seulement ; un vendeur simple n'a rien.
- [ ] **Step 2: Run** `php artisan test --filter=SupplierTest` — Expected: FAIL.
- [ ] **Step 3: Implement.** `SupplierRequest` reprend `PhoneModelRequest` (espaces réduits, `Rule::unique`, `SimilarName`) ; doublon simultané (erreur MySQL 1062) → même message, comme `CustomerController::savingUniquePhone`. La migration des droits crée les permissions absentes (`firstOrCreate`) puis vide le cache Spatie.
- [ ] **Step 4: Run** le filtre puis toute la suite — Expected: PASS.
- [ ] **Step 5: Commit** `Étape 6 : fiches fournisseurs et droits`.

### Task 2: Compte fournisseur et paiements

**Files:**
- Create: migration `2026_12_23_060002_create_supplier_accounts.php` ; `app/Enums/{SupplierEntryType,SupplierPaymentKind,SupplierPaymentSource,PurchaseState}.php` ; `app/Models/{SupplierLedgerEntry,SupplierPayment}.php` ; `app/Support/SupplierAccount.php` ; `app/Actions/Suppliers/RecordSupplierPayment.php` ; `app/Actions/Suppliers/Concerns/WritesSupplierPayment.php` ; `tests/Feature/Concerns/BuildsSuppliers.php`
- Modify: `app/Actions/Stock/RecordPurchase.php`, `app/Models/{Purchase,Device}.php`, `app/Enums/CashMovementType.php`, `app/Http/Requests/PurchaseRequest.php`, `app/Http/Controllers/PurchaseController.php`, `routes/web.php`, `resources/views/purchases/{create,show}.blade.php`, `resources/js/purchase-form.js`, `resources/views/cash/_movements.blade.php`, `app/Providers/AppServiceProvider.php` (morphs `supplier_payment`, `supplier_ledger_entry`), `PurchaseFactory`, `DemoSeeder`, et les tests qui passent `'supplier' =>` à `RecordPurchase`
- Delete: `app/Actions/Cash/PaySupplier.php`
- Test: `tests/Feature/SupplierAccountTest.php`, `tests/Feature/SupplierPaymentTest.php` (réécrit)

**Interfaces:**
- Consumes: `Supplier`, `SupplierAccess` (Task 1) ; `Cash::write`, `LocksShop`, `ChecksCashEntry`.
- Produces:
  - `purchases` + `supplier_id` (FK nullable), `due_on` (date nullable), `warranty_days` (défaut 0) ; index (`shop_id`,`supplier_id`), (`shop_id`,`due_on`). `devices` + `purchase_id` (FK nullable). Nullable en base pour la reprise ; le code les remplit toujours.
  - `supplier_ledger_entries` : `shop_id`, `supplier_id`, `purchase_id` nullable, `type` (30), `amount` (bigint signé), `reason` (255 nullable), morph `document`, `user_id` nullable, `idempotency_key` (64, unique, nullable), `created_at` ; index (`shop_id`,`supplier_id`), (`purchase_id`).
  - `supplier_payments` : colonnes du design ; `cancels_id` unique ; `note` (255) porte la note ou le motif ; index (`shop_id`,`supplier_id`).
  - `SupplierEntryType` : `achat`, `paiement`, `avoir`, `imputation_avoir`, `correction`, `frais_reparation`, `remboursement_avoir`, `annulation`. `SupplierPaymentKind` : `paiement`, `annulation`, `remboursement_avoir`. `SupplierPaymentSource` : `caisse`, `hors_caisse`. `PurchaseState` : `paye`, `en_retard`, `partiel`, `a_payer`. Tous avec `label()`.
  - `CashMovementType` + `RemboursementFournisseur='remboursement_fournisseur'`, `AnnulationFournisseur='annulation_fournisseur'` (soumis à la règle du solde).
  - `SupplierAccount` (statique, lectures sans portée de boutique ; écritures sous le verrou de la boutique du compte) :
    - `due(int $purchaseId): int`, `credit(int $shopId, int $supplierId): int`, `balance(int $supplierId, ?int $shopId = null): int`
    - `openPurchases(int $shopId, int $supplierId): Collection` d'arrivages avec attribut `due` > 0, triés `due_on`, `id`
    - `charge(Purchase $purchase, SupplierEntryType $type, int $amount, Model $document, ?User $actor, ?string $reason = null, ?string $key = null): SupplierLedgerEntry` — écrit puis `rebalance` ; pour `correction` et `frais_reparation`, si le reste dû était 0 et `amount` > 0, `due_on` = aujourd'hui + `payment_terms_days`
    - `creditEntry(int $shopId, int $supplierId, SupplierEntryType $type, int $amount, Model $document, ?User $actor): SupplierLedgerEntry` — ligne sans arrivage, puis `rebalance`
    - `rebalance(int $shopId, int $supplierId, ?User $actor): void`
  - `WritesSupplierPayment::writePayment(User $actor, Supplier $supplier, int $shopId, SupplierPaymentSource $source, ?CashPlace $place, CashBucket $bucket, int $amount, ?string $reference, string $paidOn, ?string $note, ?Purchase $purchase, ?string $key): SupplierPayment` — à appeler sous verrou.
  - `RecordSupplierPayment::allowed(User $actor, int $shopId, SupplierPaymentSource $source = Caisse, ?CashPlace $place = null): bool` ; `handle(...)` avec les mêmes paramètres que `writePayment`, `$amount` en `mixed`, `$paidOn` nullable (caisse : toujours aujourd'hui), `$key` obligatoire.
  - `Purchase` : `supplierRecord(): BelongsTo` (le texte `supplier` garde son nom), `ledgerEntries()`, `remaining(): int` = `due()`, `paid(): int` = − somme des lignes `paiement` et de leurs `annulation`, `corrections(): int`, `state(): PurchaseState`, `warrantyEndsOn(): ?CarbonInterface`. `Device::purchase(): BelongsTo`, `purchase_id` dans `$fillable`. `cashMovements()` disparaît de `Purchase` ; `SupplierPayment::cashMovement(): MorphOne`.
  - `RecordPurchase::handle` : `supplier_id` remplace `supplier` ; `due_on` et `warranty_days` facultatifs (défaut : ceux du fournisseur). Écrit la ligne `achat` si total > 0.
  - `BuildsSuppliers` (utilise `BuildsCash`) : `supplier(array $attributes = []): Supplier` ; `purchaseOf(Supplier $s, int $cost, array $overrides = [], ?User $actor = null): Purchase` (un appareil d'occasion, IMEI unique, boutique A, patron par défaut) ; `payOutside(Purchase $p, int $amount): SupplierPayment` ; `assertAccountsHold(): void` (les trois invariants des Global Constraints, tous comptes).

Algorithme de `rebalance`, sous verrou :

```php
// 1. Arrivages passés sous 0 : l'excédent devient un avoir disponible.
foreach ($sums->filter(fn ($s) => $s < 0) as $purchaseId => $sum) {
    self::pair($purchaseId, -$sum);   // +|sum| sur l'arrivage, −|sum| sans arrivage
}
// 2. L'avoir disponible règle les restes dus, date limite puis id.
$credit = self::credit($shopId, $supplierId);
foreach (self::openPurchases($shopId, $supplierId) as $purchase) {
    if ($credit === 0) break;
    $used = min($credit, $purchase->due);
    self::pair($purchase->id, -$used); // −used sur l'arrivage, +used sans arrivage
    $credit -= $used;
}
```

- [ ] **Step 1: Tests**
  - `SupplierAccountTest` (date figée au 2026-12-23) :
    - `test_arrivage_a_credit_cree_la_dette` : 2 × 200 000 + 10 × 1 500 → `total` 415 000, `remaining()` 415 000, `due_on` = achat + 30 si délai 30, `purchase_id` rempli sur les deux appareils.
    - `test_arrivage_fournisseur_archive_ou_absent_refuse` ; `test_date_limite_avant_l_achat_refusee`.
    - `test_double_envoi_une_seule_dette`.
    - `test_etat_de_l_arrivage` : limite aujourd'hui → `a_payer` ; `travel(1)->days()` → `en_retard` ; après un paiement partiel, limite future → `partiel` ; soldé → `paye`.
    - `test_avoir_regle_la_limite_la_plus_ancienne` : dettes 50 000 (limite 10/01) et 80 000 (limite 05/01) ; `creditEntry` −100 000 → restes 30 000 et 0.
    - `test_avoir_sans_dette_reste_disponible_puis_sert_au_prochain_arrivage` : avoir 100 000 ; arrivage 150 000 → reste 50 000, avoir 0.
    - `test_correction_sous_zero_devient_un_avoir` : arrivage 100 000 payé, `charge` −20 000 → reste 0, avoir 20 000.
    - `test_correction_rouvre_avec_une_nouvelle_limite` : arrivage soldé, délai 15, `charge` +10 000 → `due_on` = 2027-01-07.
    - `test_lignes_non_modifiables` : entrée et paiement, update et delete.
  - `SupplierPaymentTest` :
    - `test_paiement_caisse_partiel` : coffre 300 000 → sortie −300 000, type `fournisseur`, motif « Paiement fournisseur Grossiste Adjamé », source = le paiement, reste 115 000.
    - `test_paiement_reparti_sur_trois_arrivages` : 3 × 100 000, paiement 250 000 → restes 0, 0, 50 000 ; trois lignes de grand livre, une ligne de caisse.
    - `test_paiement_sur_un_arrivage_choisi` : le plus récent réglé, l'ancien intact ; montant supérieur à son reste refusé.
    - `test_paiement_perime_refuse` : dette 100 000, 60 000 payés, puis 50 000 → erreur `amount` « Reste à payer : 40 000 FCFA. » ; aucune ligne écrite.
    - `test_hors_caisse_reserve_au_patron_sans_ligne_de_caisse` : date passée acceptée, future refusée ; gérant → `AuthorizationException`.
    - `test_argent_insuffisant` ; `test_mobile_money_sans_reference` (caisse et hors caisse) ; `test_coffre_exige_caisse_coffre` ; `test_double_envoi`.
    - `test_payer_sans_caisse_sortie` : `fournisseurs.payer` suffit ; `stock.acheter` seul → refus.
    - `test_paiement_permis_pendant_un_inventaire`.
    - `test_ecran_arrivage` : gérant avec `payer` voit le formulaire ; `stock.acheter` seul ne voit aucun montant ; vendeur POST → 403.
  - Chaque test d'écriture finit par `assertAccountsHold()`.
- [ ] **Step 2: Run** `php artisan test --filter="SupplierAccountTest|SupplierPaymentTest"` — Expected: FAIL.
- [ ] **Step 3: Implement.** `RecordPurchase` prend un `sharedLock` sur le fournisseur après la boutique et revérifie qu'il est actif. L'archivage (Task 1) verrouille le fournisseur et refuse si `balance` ou `credit` ≠ 0 dans une boutique quelconque ; ajouter `test_archivage_refuse_avec_une_dette_ou_un_avoir` à `SupplierTest`. La route `arrivages.pay` passe sous `can:fournisseurs.payer`. Formulaire d'arrivage : liste des fournisseurs actifs, création rapide (même fenêtre que les modèles, `kind: 'supplier'`), date limite et garantie proposées ; le bloc Règlement vient Task 5. Paiements : journal `fournisseur` « Fournisseur payé » (`shop_id` du compte).
- [ ] **Step 4: Run** toute la suite, `npm run build` — Expected: PASS.
- [ ] **Step 5: Commit** `Étape 6 : compte fournisseur et paiements`.

### Task 3: Reprise des arrivages et paiements existants

**Files:**
- Create: `app/Support/SupplierBackfill.php`, migration `2026_12_23_060003_backfill_suppliers.php`
- Test: `tests/Feature/SupplierBackfillTest.php`

**Interfaces:**
- Produces: `SupplierBackfill::run(): void` (rejouable : ignore un arrivage qui a déjà un `supplier_id`) et `SupplierBackfill::revert(): void` (remet la source des lignes de caisse sur l'arrivage) ; la migration les appelle dans `up()` et `down()`.

- [ ] **Step 1: Tests**, avec des arrivages « ancien format » insérés par `DB::table` et des lignes de caisse `source_type='purchase'` :
  - `test_un_fournisseur_par_nom` : « Grossiste Adjamé », « grossiste  adjame », « Ets Koné » → 2 fiches ; `supplier` recopié depuis la fiche.
  - `test_restes_et_soldes_identiques` : arrivages de 100 000 payé, 415 000 payé 150 000 et 80 000 impayé → restes 0, 265 000, 80 000 ; `Cash::balances` identiques avant et après ; montant, lieu, moyen, type, motif et `created_at` des lignes de caisse inchangés ; source = `supplier_payment`.
  - `test_paiement_repris` : montant, réseau, référence, auteur, `paid_on` = date de la ligne de caisse.
  - `test_appareils_rattaches_au_dernier_achat` : appareil acheté deux fois → second arrivage ; troc → null.
  - `test_rejouer_n_ecrit_rien` ; `test_revert_remet_la_source`.
- [ ] **Step 2: Run** `php artisan test --filter=SupplierBackfillTest` — Expected: FAIL.
- [ ] **Step 3: Implement.** Regroupement des noms : `Str::ascii`, minuscules, espaces réduits. `due_on` = `purchased_on`, `warranty_days` = 0. La source de la ligne de caisse se change par `DB::table`, seule exception documentée en commentaire.
- [ ] **Step 4: Run** la suite, puis sur une base de démonstration de `main` : noter `Cash::balances` et les restes, `php artisan migrate`, comparer ; `php artisan migrate:rollback --step=4` puis `migrate` — Expected: valeurs identiques, aucune erreur. Travailler sur une base jetable `nonke_reprise` (`DB_DATABASE=nonke_reprise`), jamais sur la base locale.
- [ ] **Step 5: Commit** `Étape 6 : reprise des arrivages et paiements`.

### Task 4: Annulation, avoir remboursé, corrections

**Files:**
- Create: `app/Actions/Suppliers/{CancelSupplierPayment,RefundSupplierCredit,CorrectSupplierAccount}.php`
- Modify: `app/Actions/Stock/CorrectDevice.php`
- Test: `tests/Feature/SupplierCorrectionTest.php`

**Interfaces:**
- Consumes: `SupplierAccount`, `WritesSupplierPayment`.
- Produces:
  - `CancelSupplierPayment::allowed(User, SupplierPayment): bool` (patron, `kind` ≠ `annulation`, pas déjà annulé) ; `handle(User $actor, SupplierPayment $payment, ?string $reason, ?CashPlace $place = null): SupplierPayment` (lieu d'origine par défaut).
  - `RefundSupplierCredit::handle(User $actor, Supplier $supplier, int $shopId, SupplierPaymentSource $source, ?CashPlace $place, CashBucket $bucket, mixed $amount, ?string $reference, ?string $paidOn, ?string $note, string $key): SupplierPayment` ; `allowed` identique à `RecordSupplierPayment`.
  - `CorrectSupplierAccount::allowed(User): bool` ; `handle(User $actor, Purchase $purchase, mixed $amount, ?string $reason, string $key): SupplierLedgerEntry`.

- [ ] **Step 1: Tests**
  - `test_annulation_caisse_rentre_l_argent` : paiement 100 000 du coffre, annulé vers le tiroir → tiroir +100 000 type `annulation_fournisseur`, reste dû rétabli, `due_on` inchangée ; seconde annulation et annulation d'une annulation refusées ; motif vide refusé ; gérant refusé.
  - `test_annulation_apres_cloture` : paiement, journée comptée, vérifiée, clôturée, puis annulation → entrée dans la période en cours, `expected` et `counted` de la clôture inchangés.
  - `test_annulation_hors_caisse_sans_ligne_de_caisse`.
  - `test_avoir_rembourse` : avoir 50 000, remboursé 30 000 en caisse → +30 000 type `remboursement_fournisseur`, avoir 20 000 ; 25 000 de plus refusé.
  - `test_annulation_d_un_avoir_rembourse` : l'argent ressort, avoir rétabli ; refusée si le lieu est vide.
  - `test_correction_du_prix_d_un_appareil` : 200 000 → 150 000, arrivage payé → `total` inchangé, avoir 50 000, journal `stock` et `fournisseur` ; appareil transféré en B → compte de A corrigé ; appareil de troc → aucune ligne.
  - `test_correction_de_compte` : +20 000 et −20 000 avec motif ; 0, décimal, motif vide refusés ; double envoi → une ligne ; gérant refusé ; caisse et mouvements de stock inchangés.
  - `test_correction_apres_un_avoir_note_a_tort` : dette 100 000, avoir 60 000 (reste 40 000), correction +60 000 → reste 100 000.
- [ ] **Step 2: Run** `php artisan test --filter=SupplierCorrectionTest` — Expected: FAIL.
- [ ] **Step 3: Implement.** `CorrectDevice` verrouille d'abord la boutique de l'appareil et celle de l'arrivage, par id. L'annulation recopie en sens inverse les lignes de grand livre du paiement, sur les mêmes arrivages, puis `rebalance`.
- [ ] **Step 4: Run** toute la suite — Expected: PASS.
- [ ] **Step 5: Commit** `Étape 6 : annulations et corrections du compte`.

### Task 5: Règlement à l'arrivage

**Files:**
- Modify: `app/Actions/Stock/RecordPurchase.php`, `app/Http/Requests/PurchaseRequest.php`, `app/Http/Controllers/PurchaseController.php`, `resources/views/purchases/create.blade.php`, `resources/js/purchase-form.js`
- Test: `tests/Feature/PurchaseSettlementTest.php`, `tests/Feature/PurchaseScreenTest.php` (ajouts)

**Interfaces:**
- Produces: `RecordPurchase` accepte `settlement` : `array{mode: 'entier'|'partiel'|'credit', source?: string, place?: ?string, bucket?: string, amount?: int, reference?: ?string, paid_on?: ?string}` ; absent = `credit`.

- [ ] **Step 1: Tests**
  - `test_paye_en_entier` → reste 0, une ligne de caisse ; `test_paye_en_partie` : 415 000 dont 150 000 → reste 265 000.
  - `test_montant_superieur_au_total_refuse_sans_rien_ecrire` : ni arrivage, ni appareil, ni mouvement ; idem `test_caisse_insuffisante_n_enregistre_rien`.
  - `test_avoir_utilise_avant_le_paiement` : avoir 100 000, arrivage 150 000 « en entier » → paiement 50 000 ; avoir 200 000 → aucun paiement, avoir 50 000 restant.
  - `test_sans_droit_de_payer_a_credit_seulement` : `stock.acheter` seul avec `entier` → erreur sur `settlement.mode`.
  - `test_hors_caisse_a_l_arrivage_patron_seul`.
  - `test_double_envoi_un_seul_paiement`.
  - Écran : l'avoir disponible n'est dans la page que si `seesAmounts`.
- [ ] **Step 2: Run** `php artisan test --filter=PurchaseSettlementTest` — Expected: FAIL.
- [ ] **Step 3: Implement.** Le paiement vise cet arrivage, `idempotency_key` null (le jeton de l'arrivage protège). Avoirs transmis au formulaire par boutique puis fournisseur. Total, avoir utilisé et reste à payer affichés en direct.
- [ ] **Step 4: Run** toute la suite, `npm run build` — Expected: PASS.
- [ ] **Step 5: Commit** `Étape 6 : règlement à l'arrivage`.

### Task 6: Écrans du compte fournisseur

**Files:**
- Create: `resources/views/purchases/index.blade.php` ; `app/Http/Controllers/SupplierPaymentController.php` ; `resources/views/suppliers/{pay,refund}.blade.php`, `resources/views/supplier-payments/show.blade.php`
- Modify: `SupplierController`, `PurchaseController`, `resources/views/suppliers/{index,show}.blade.php`, `resources/views/purchases/show.blade.php`, `resources/views/cash/_movements.blade.php`, `resources/views/stock/_tabs.blade.php`, `routes/web.php`, et tout texte affiché « arrivage » dans `resources/`, `app/` (messages, `StockHistory`, `ActivityPresenter`, `InventoryGuard`) avec les tests qui le vérifient
- Test: `tests/Feature/SupplierScreenTest.php`, `tests/Feature/PurchaseIndexTest.php`

**Interfaces:**
- Consumes: actions des Tasks 2 et 4.
- Produces: routes `fournisseurs.paiements.create|store`, `fournisseurs.avoir.create|store`, `paiements-fournisseur.show`, `paiements-fournisseur.cancel` (PATCH), `arrivages.correction` (POST), `arrivages.index` (GET `/arrivages`, `seesSuppliers` ; paramètres `q`, `etat` = valeur de `PurchaseState`). `Purchase::displayNumber(): string` (« F-001 » ou « Sans numéro (n° 12) »).

- [ ] **Step 1: Tests**
  - `test_liste_solde_et_retard` : solde de la boutique consultée ; total du réseau pour le patron en vue « toutes » ; tris `solde` et `retard` ; nombre de requêtes constant entre 3 et 25 fournisseurs.
  - `test_montants_caches` : gérant sans droit → ni solde, ni reste, ni paiement sur la liste, la fiche et l'arrivage.
  - `test_payer_voit_le_reste_pas_les_prix_ligne` : gérant avec `payer` sans `marges.voir` → reste affiché, prix d'achat de l'appareil absent.
  - `test_cloisonnement` : gérant A ne voit ni l'arrivage ni le paiement de B (404) ; solde de A seulement.
  - `test_payer_depuis_l_ecran` : montant proposé = reste dû ; aperçu des arrivages réglés ; en vue « toutes », boutique obligatoire.
  - `test_erreur_rendue_sur_le_champ` : caisse vide → erreur `amount`, saisie conservée.
  - `test_fiche_paiement_et_annulation` : bouton Annuler au patron seul ; annulé → mention et lien.
  - `PurchaseIndexTest` : `test_liste_de_la_boutique` (celles de B absentes, récentes d'abord, 25 par page) ; `test_recherche_par_numero_et_fournisseur` ; `test_filtre_par_etat` (une facture par état, limite aujourd'hui = « à payer ») ; `test_montants_et_etat_caches` (`stock.acheter` seul : ni total, ni reste, ni état ; `etat` ignoré) ; `test_acces` (vendeur sans droit → 403, onglet absent) ; `test_nombre_de_requetes_constant`.
  - `test_le_mot_arrivage_a_disparu` : accueil, stock, nouvelle facture, fiche facture, historique d'un appareil → `assertDontSee('arrivage', false)` sur le texte visible (`strip_tags`).
  - `test_correction_ne_descend_pas_sous_zero` (dans `SupplierCorrectionTest`) : facture 100 000 : −200 000 et −100 001 refusés sur `amount` « La correction dépasse le montant de la facture. », rien d'écrit ; −100 000 accepté ; puis −1 refusé ; facture 100 000 payée, −20 000 → avoir 20 000 ; après une correction de compte à 0, baisser le prix d'un appareil est refusé sur `acquisition_cost`, fiche inchangée.
  - `test_correction_depuis_l_arrivage` ; `test_lien_depuis_la_caisse` vers le paiement, si `seesAmounts`.
- [ ] **Step 2: Run** `php artisan test --filter="SupplierScreenTest|PurchaseIndexTest"` — Expected: FAIL.
- [ ] **Step 3: Implement.** Plancher de correction dans `Concerns/WritesSupplierCorrection` (`total + corrections() + montant ≥ 0`, relu sous le verrou), pour `CorrectSupplierAccount` et `CorrectDevice`. L'écran de correction montre le reste dû et l'avoir avant et après. Boutons Appeler (`tel:`) et WhatsApp (`https://wa.me/225{numéro}`). L'aperçu d'imputation se calcule dans la page à partir des arrivages ouverts envoyés dans l'ordre du serveur.
- [ ] **Step 4: Run** toute la suite, `npm run build` ; parcourir les écrans en largeur 390 px — Expected: PASS, aucun débordement.
- [ ] **Step 5: Commit** `Étape 6 : écrans du compte fournisseur`.

### Task 7: Envoi et annulation d'un retour

**Files:**
- Create: migration `2026_12_23_060004_create_supplier_returns.php` ; `app/Enums/{SupplierReturnStatus,SupplierReturnOutcome}.php` ; `app/Models/{SupplierReturn,SupplierReturnLine}.php` ; `app/Actions/Suppliers/{SendSupplierReturn,CancelSupplierReturn}.php` ; `app/Actions/Suppliers/Concerns/WritesReturnStock.php`
- Modify: `app/Enums/{DeviceStatus,MovementType}.php`, `app/Support/Settings.php` (`retour_fournisseur_alerte_jours` => 14), `StockController::NOT_IN_STOCK`, `DashboardController`, `CorrectDevice`, `SetDevicePrice`, `RecordPurchase`, `SupplierController::archive`, morphs `supplier_return`
- Test: `tests/Feature/SupplierReturnTest.php`

**Interfaces:**
- Produces:
  - `DeviceStatus::RetourFournisseur='retour_fournisseur'` « Chez le fournisseur », `Rendu='rendu'` « Rendu au fournisseur » ; `DeviceStatus::reopenable(): [Vendu, Rendu]`. `MovementType::RetourFournisseur` « Retour fournisseur », `RemplacementFournisseur='remplacement_fournisseur'` « Remplacement fournisseur ».
  - `SupplierReturnStatus` : `envoye`, `clos`, `annule`. `SupplierReturnOutcome` : `avoir`, `remplacement`, `repare`, `refuse`.
  - `supplier_returns` et `supplier_return_lines` : colonnes du design ; lignes + `idempotency_key` (unique, nullable). `SupplierReturn` : `BelongsToShop`, `lines()`, `isAlert()`, `scopeAlert()`. `SupplierReturnLine` : `isDevice()`, `isPending()`, `item()`, `purchase()`.
  - `SendSupplierReturn::allowed(User, ?int $shopId = null): bool` ; `handle(User $actor, array{shop_id: int, supplier_id: int, reason: string, idempotency_key: string, imeis?: list<string>, accessories?: list<array{purchase_id: int, product_id: int, quantity: int}>}): SupplierReturn` ; `static returnable(Purchase $purchase, Product $product): int` ; `static warnings(SupplierReturn): list<string>` (« {IMEI} : hors garantie depuis le … » ou « sans garantie fournisseur »).
  - `CancelSupplierReturn::allowed(User, SupplierReturn): bool` ; `handle(User, SupplierReturn): SupplierReturn`.
  - `WritesReturnStock::returnMovement(User $actor, SupplierReturn $return, SupplierReturnLine $line, MovementType $type, int $quantity, ?string $reason = null): void` et `backInStock(User $actor, SupplierReturn $return, SupplierReturnLine $line, ?DeviceStatus $status, ?string $reason): void`.

- [ ] **Step 1: Tests**
  - `test_envoi_d_un_appareil` : `retour_fournisseur`, mouvement −1, numéro `ABG-R0001` puis `ABG-R0002`, `previous_status` et `unit_cost` gardés ; absent du stock par défaut, non vendable, non transférable, prix et correction refusés.
  - `test_appareil_refuse` (fournisseur de données) : vendu, réservé, en transit, perdu, déjà chez le fournisseur, troc, autre fournisseur, introuvable, saisi deux fois.
  - `test_appareil_transfere` : acheté en A, en B → gérant B refusé avec « Cet appareil doit être renvoyé par le patron. », sans « Ville Alpha » ; patron accepté, retour en B, `purchase_id` de A.
  - `test_appareil_d_une_autre_boutique` : gérant A avec un IMEI en B → « IMEI introuvable dans le stock de cette boutique. »
  - `test_accessoire` : 10 achetés, 4 vendus → 7 refusé, 5 accepté, stock 1 ; puis 6 refusé même après réapprovisionnement par un autre arrivage ; arrivage d'une autre boutique refusé.
  - `test_garantie_depassee_avertit_sans_bloquer` ; dernier jour de garantie → aucun avertissement.
  - `test_annulation` : statut d'avant, quantité et coût moyen rétablis, IMEI de nouveau renvoyable.
  - `test_double_envoi` ; `test_retour_vide_refuse` ; `test_motif_obligatoire`.
  - `test_inventaire_ouvert_bloque_envoi_et_annulation`.
  - `test_alerte_apres_le_delai` : 14 jours → alerte ; 13 → non.
  - `test_archivage_du_fournisseur_refuse_avec_un_retour_en_cours`.
  - `test_imei_rendu_rouvert_par_un_arrivage` (statut `rendu` posé par la fabrique).
- [ ] **Step 2: Run** `php artisan test --filter=SupplierReturnTest` — Expected: FAIL.
- [ ] **Step 3: Implement.** Lire les arrivages des articles avant la transaction pour connaître les boutiques à verrouiller, tout relire après. `InventoryGuard::ensureNoOpenInventory` sur la seule boutique du retour. Numéro : plus grand numéro de la boutique + 1, comme `assignNumber`. Le retour en stock d'un accessoire ne change pas le coût moyen, comme `putBack`.
- [ ] **Step 4: Run** toute la suite — Expected: PASS.
- [ ] **Step 5: Commit** `Étape 6 : envoi des retours fournisseur`.

### Task 8: Réponses du fournisseur

**Files:**
- Create: `app/Actions/Suppliers/AnswerSupplierReturnLine.php` ; `app/Actions/Stock/Concerns/EntersDevice.php` (extrait de `RecordPurchase::addDevice`)
- Modify: `app/Actions/Stock/RecordPurchase.php`
- Test: `tests/Feature/SupplierAnswerTest.php`

**Interfaces:**
- Consumes: `SupplierAccount::charge`, `creditEntry` ; `WritesReturnStock`.
- Produces:
  - `EntersDevice::enterDevice(User $actor, int $shopId, int $purchaseId, string $imei, array $attributes, string $errorKey): Device` — verrouille l'IMEI dans tout le réseau, refuse s'il est en stock (boutique nommée au patron seulement), rouvre `DeviceStatus::reopenable()`, sinon crée.
  - `AnswerSupplierReturnLine::allowed(User, SupplierReturnLine): bool` (droit, boutique, ligne en attente ; patron si l'arrivage est d'une autre boutique) ; `handle(User $actor, SupplierReturnLine $line, SupplierReturnOutcome $outcome, array{idempotency_key: string, quantity?: int, credit_amount?: ?int, imei?: string, condition?: string, repair_fee?: int, scrapped?: bool, note?: ?string}): SupplierReturnLine` ; `credit_amount` null = montant entier.

- [ ] **Step 1: Tests**
  - `test_avoir_entier` : dette 100 000 → 0 ; appareil `rendu` ; aucun nouveau mouvement ; retour `clos`.
  - `test_avoir_partiel_et_limites` : 80 000 sur 100 000 accepté ; 0 et 100 001 refusés ; message « Montant supérieur au prix d'achat. » sans chiffre.
  - `test_avoir_d_un_appareil_transfere_credite_la_boutique_d_achat` : acheté en A à crédit, renvoyé de B par le patron → dette de A réduite, aucune ligne en B ; gérant B ne peut pas répondre et ne lit pas la boutique A sur l'écran du retour (assertion d'écran ajoutée Task 9).
  - `test_remplacement_meme_etat` : occasion 250 000 → nouvel appareil `en_stock`, même modèle, coût, prix, `purchase_id`, fin de garantie de l'arrivage ; mouvement `remplacement_fournisseur` +1 ; ancien `rendu` ; grand livre inchangé.
  - `test_remplacement_neuf_apres_sav` : appareil `a_reparer`, occasion, sans prix → remplaçant `neuf` sans prix, non vendable jusqu'au prix du patron.
  - `test_remplacement_imei_deja_en_stock` : IMEI en B, gérant A → refus sans nom de boutique, aucune écriture ; IMEI `vendu` → rouvert ; même IMEI que l'appareil renvoyé → « C'est le même appareil : choisissez Réparé. »
  - `test_repare` : `a_reparer` → `pret_a_vendre` ; `en_stock` → `en_stock` ; frais 15 000 → `repair_cost` +15 000, dette +15 000 ; frais 0 → aucune ligne ; frais négatifs refusés.
  - `test_refuse` : appareil `a_reparer`, non vendable ; accessoire remis en stock (+n) ou jeté (mouvement `perte` quantité 0, stock inchangé).
  - `test_repare_refuse_pour_un_accessoire`.
  - `test_reponse_partielle` : 5 chargeurs à 1 500, 3 en avoir (4 500), 2 refusés → deux lignes, retour clos, stock +2.
  - `test_reponse_partielle_double_envoi` : même jeton, quantité 1 sur 5 → une réponse, 4 en attente.
  - `test_quantite_de_nouveau_renvoyable` : après refus remis en stock, oui ; après avoir ou jeté, non.
  - `test_reponse_deja_donnee_refusee` ; `test_annulation_refusee_apres_une_reponse`.
  - `test_inventaire_ouvert` : avoir accepté ; remplacement, réparé, refusé bloqués.
  - Fin de chaque test : `assertAccountsHold()` et `assertQuantitiesMatchMovements()`.
- [ ] **Step 2: Run** `php artisan test --filter=SupplierAnswerTest` — Expected: FAIL.
- [ ] **Step 3: Implement.** Réponse partielle : la ligne d'origine garde le reste en attente, une nouvelle ligne porte la réponse et le jeton. Le jeton est relu sous le verrou, avant tout contrôle.
- [ ] **Step 4: Run** toute la suite — Expected: PASS.
- [ ] **Step 5: Commit** `Étape 6 : réponses du fournisseur`.

### Task 9: Écrans des retours, fiche appareil et réglage

**Files:**
- Create: `app/Http/Controllers/SupplierReturnController.php` ; `resources/views/supplier-returns/{index,create,show}.blade.php` ; `resources/js/supplier-return-form.js`
- Modify: `resources/js/app.js`, `routes/web.php`, `resources/views/stock/{_tabs,device}.blade.php`, `DeviceController`, `resources/views/suppliers/show.blade.php`, `app/Support/StockHistory.php`, `SettingsRequest`, `resources/views/settings/edit.blade.php`, `ActivityPresenter`
- Test: `tests/Feature/SupplierReturnScreenTest.php`

**Interfaces:**
- Produces: routes `retours-fournisseur.index|create|store|show`, `retours-fournisseur.lookup` (GET JSON : `{imei, model, supplier_id, supplier, warranty}` ou 422 avec le message de l'action), `retours-fournisseur.answer` (POST, par ligne), `retours-fournisseur.cancel` (PATCH).

- [ ] **Step 1: Tests**
  - `test_parcours_complet_par_l_ecran` : envoi, réponse avoir, retour clos.
  - `test_lookup` : fournisseur trouvé ; IMEI d'une autre boutique → message sans fuite ; second IMEI d'un autre fournisseur refusé.
  - `test_gerant_sans_marges_note_un_avoir_entier` : aucun montant d'achat dans la page ; l'option « montant entier » crédite le bon montant.
  - `test_ecran_sans_nom_de_la_boutique_d_achat` pour le gérant B.
  - `test_cloisonnement` : gérant A sur un retour de B → 404 ; vendeur → 403.
  - `test_fiche_appareil` : fournisseur, fin de garantie, bouton « Renvoyer au fournisseur » pour `en_stock`, `pret_a_vendre`, `a_reparer` (même revenu d'un SAV) ; absent pour `vendu`, un troc, ou un gérant si l'appareil a été acheté ailleurs.
  - `test_historique` : mouvements de retour et de remplacement liés au retour pour qui a `fournisseurs.retourner`.
  - `test_reglage_du_delai` : 1 à 365.
- [ ] **Step 2: Run** `php artisan test --filter=SupplierReturnScreenTest` — Expected: FAIL.
- [ ] **Step 3: Implement.** Formulaire sur le modèle de `transfer-form.js` : brouillon `nonke.retour.{userId}`, vidé après envoi.
- [ ] **Step 4: Run** toute la suite, `npm run build` ; parcourir les écrans en 390 px — Expected: PASS.
- [ ] **Step 5: Commit** `Étape 6 : écrans des retours fournisseur`.

### Task 10: Inventaire, accueil et journal

**Files:**
- Modify: `app/Actions/Stock/ReviewInventory.php`, `DashboardController`, `resources/views/dashboard.blade.php`, `app/Support/ActivityPresenter.php` (`supplierRows`)
- Test: `tests/Feature/InventoryDuringSalesTest.php`, `DashboardTest.php`, `ActivityLogScreenTest.php` (ajouts)

- [ ] **Step 1: Tests**
  - `test_appareil_chez_le_fournisseur_lu_est_sorti` : libellé « Chez le fournisseur : ABG-R0001 », aucun écart ; non lu → absent des lignes, jamais `perdu`.
  - `test_inventaire_s_ouvre_avec_un_retour_en_cours`.
  - `test_accueil` : « À payer dans les 7 jours » (aujourd'hui à J+7) et « Fournisseurs en retard » avec `seesAmounts` ; « Retours fournisseur en alerte » avec `fournisseurs.retourner` ; rien des autres boutiques.
  - `test_journal_fournisseur` : paiement, annulation, avoir, remplacement, correction affichés en français, montants avec `fcfa()`, aucune clé brute.
- [ ] **Step 2: Run** les trois filtres — Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** toute la suite — Expected: PASS.
- [ ] **Step 5: Commit** `Étape 6 : inventaire, accueil et journal`.

### Task 11: Scénario de fin d'étape, données d'essai, documents

**Files:**
- Create: `tests/Feature/SupplierScenarioTest.php`
- Modify: `database/seeders/DemoSeeder.php`, `CLAUDE.md`, `SPEC.md`

- [ ] **Step 1: Test** `test_un_credit_paye_en_deux_fois_puis_un_avoir` : arrivage à crédit de 4 appareils à 100 000 et 10 accessoires à 1 500 (415 000) ; 150 000 depuis le tiroir par un gérant autorisé, 165 000 hors caisse par le patron → reste 100 000 ; vente d'un appareil 130 000 en espèces ; un appareil renvoyé, avoir entier → reste 0, avoir 0. Le même jour : tiroir = fonds + 130 000 − 150 000, comptage sans écart, vérification, clôture ; 2 appareils en stock, 1 `vendu`, 1 `rendu` ; tous les invariants.
- [ ] **Step 2: Run** `php artisan test --filter=SupplierScenarioTest` — Expected: PASS (sinon corriger la tâche fautive).
- [ ] **Step 3: DemoSeeder** : trois fournisseurs, un arrivage comptant, un à crédit en retard, un payé en partie depuis la caisse, un retour clos par un avoir, un retour en cours, tout par les actions. Vérifier `migrate:fresh --seed` puis `db:seed --class=DemoSeeder` sur la base jetable `nonke_reprise`.
- [ ] **Step 4: Documents.** CLAUDE.md : section « How stage 6 implemented suppliers », ligne des données d'essai, correction des phrases de l'étape 5 devenues fausses (`PaySupplier`, `CorrectDevice`). SPEC.md : décisions 2 et 4 à 9 du design, visibilité des montants, choix du builder.
- [ ] **Step 5: Run** `php vendor/bin/pint --test`, toute la suite, `npm run build` — Expected: PASS.
- [ ] **Step 6: Commit** `Étape 6 : scénario de fin d'étape et données d'essai`.
