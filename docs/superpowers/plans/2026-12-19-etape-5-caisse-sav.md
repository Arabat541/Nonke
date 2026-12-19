# Étape 5 — Caisse et SAV : plan d'implémentation

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Registre de caisse par boutique (tiroir et coffre, espèces et mobile money par réseau), clôture en trois temps, coffre et collecte du patron, sorties (dépense, fournisseur d'un arrivage, dépenses récurrentes), SAV sous garantie (réparation, échange, remboursement, refus), annulation de vente qui rembourse le net.

**Architecture:** Une table `cash_movements` en ajout seul est la seule source de vérité de l'argent ; chaque `Payment` y écrit sa ligne dans la même transaction via `App\Support\Cash`. Toute écriture passe par des actions (`app/Actions/Cash`, `app/Actions/AfterSales`) : transaction, verrou de la boutique d'abord, `allowed()` statique, `StockRuleViolation` pour les règles. Les soldes sont des sommes ; la clôture fige un repère d'id (`movement_mark`), comme l'inventaire.

**Tech Stack:** Laravel 13, PHP 8.3, MySQL 8.4, Blade + Alpine 3 + Tailwind 4, spatie/laravel-permission 8, spatie/laravel-activitylog 4.12, barryvdh/laravel-dompdf.

**Spec:** [docs/superpowers/specs/2026-12-19-etape-5-caisse-sav-design.md](../specs/2026-12-19-etape-5-caisse-sav-design.md) (et SPEC.md, CLAUDE.md)

## Global Constraints

- Montants : entiers FCFA ; `cash_movements.amount` signé (+ entrée, − sortie), jamais 0 ; montants saisis > 0 (coût de réparation ≥ 0).
- Cinq « poches » par lieu : `especes`, `orange`, `mtn`, `moov`, `wave` (enum `CashBucket`). Mobile money : réseau obligatoire, référence obligatoire pour toute ligne saisie à la main.
- Règle du solde : une sortie d'un lieu est refusée si la poche deviendrait < 0 ; pendant une clôture non terminée, pour le tiroir, seules les lignes d'id > `movement_mark` comptent. Exceptions : `ecart_cloture`, `ecart_collecte`, `ajustement`.
- Toute écriture du registre : dans une transaction qui a verrouillé la ligne `shops` en premier (`Shop::whereKey($id)->lockForUpdate()`), puis les autres lignes (ordre boutique → vente/SAV → lignes), comme `WritesSaleStock`.
- `cash_movements`, `payments`, `stock_movements`, `cash_collections` : refus de `updating`/`deleting` (`LogicException`). Ne jamais écrire un modèle `BelongsToShop` avec `saveQuietly`, `createQuietly`, `insert`, `upsert`.
- Coffre : sortie ou passage coffre → tiroir exige `caisse.coffre` (nouveau, gérant + patron par défaut). Collecte et ajustement : `caisse.collecter`, `caisse.ajuster` (nouveaux, dans `patron_only`).
- Vérificateur ≠ compteur, toujours (y compris le patron).
- Un IMEI d'une autre boutique est refusé avec « IMEI introuvable dans le stock de cette boutique », sans nommer la boutique.
- Coûts (prix de revient, `replacement_cost`) visibles seulement avec `marges.voir` ; jamais sur un reçu.
- Droits par `allowed()` statique sur chaque action, pas de policy (`Gate::before` contournerait les contrôles de statut).
- Interface en français, mobile d'abord (`x-field`, `x-number-field`, `x-page-header`, `x-icon`, `btn-*`), URLs en français, pagination 25, `fcfa()`.
- Tests sur MySQL `nonke_test` : `source .superpowers/env.sh && php artisan test` ; format : `php vendor/bin/pint`.
- Commits terminés par `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.

## Review Focus

1. Double tap sur « Clôturer », « Rembourser », « Échanger », « Payer le fournisseur » : une seule écriture (Task 2 `test_cloturer_deux_fois_est_sans_effet`, Task 8 `test_decision_deux_fois_est_sans_effet`, Task 5 `test_paiement_fournisseur_double_envoi`).
2. Deux sorties simultanées qui, ensemble, videraient la poche sous 0 : la seconde est refusée grâce au verrou de la boutique (Task 1 `test_la_regle_du_solde_relit_sous_verrou` : solde relu après `lockShop`, pas avant).
3. Montants saisis décimaux, négatifs, vides, mobile money sans référence, poche inconnue : erreur de validation sur le bon champ (Task 4 `test_montants_invalides_refuses`).
4. SAV ouvert le dernier jour de garantie (fin de garantie = aujourd'hui) : accepté ; le lendemain : refusé (Task 7 `test_garantie_dernier_jour`).
5. Vente annulée après un remboursement SAV partiel payé en deux moyens : rembourse le net par poche, jamais plus que l'encaissé (Task 10 `test_annulation_rembourse_le_net_par_poche`).

---

### Task 1: Registre de caisse et ventes reportées

**Files:**
- Create: migration `create_cash_movements_table` (avec reprise des paiements existants) ; `app/Enums/{CashPlace,CashBucket,CashMovementType}.php` ; `app/Models/CashMovement.php` ; `app/Support/Cash.php`
- Modify: `app/Actions/Sales/Concerns/WritesSaleStock.php` (`writePayments`), `app/Providers/AppServiceProvider.php` (morphs `payment`, `cash_movement`), `config/nonke_permissions.php`
- Test: `tests/Feature/CashLedgerTest.php`, `tests/Feature/Concerns/BuildsCash.php`

**Interfaces:**
- Produces:
  - `CashPlace` : `Tiroir='tiroir'` « Tiroir », `Coffre='coffre'` « Coffre ».
  - `CashBucket` : `Especes='especes'`, `Orange='orange'`, `Mtn='mtn'`, `Moov='moov'`, `Wave='wave'` ; `label()` (« Espèces », « Orange Money »…, labels de `MobileNetwork`) ; `method(): PaymentMethod` ; `network(): ?MobileNetwork` ; `static of(PaymentMethod $m, ?MobileNetwork $n): self`.
  - `CashMovementType` : `Vente`, `Remboursement`, `ComplementSav='complement_sav'`, `Fournisseur`, `Depense`, `ReparationSav='reparation_sav'`, `VersCoffre='vers_coffre'`, `DepuisTiroir='depuis_tiroir'`, `VersTiroir='vers_tiroir'`, `DepuisCoffre='depuis_coffre'`, `EcartCloture='ecart_cloture'`, `Collecte`, `EcartCollecte='ecart_collecte'`, `Ajustement` (valeurs snake_case) ; `label()` ; `bypassesBalance(): bool` (true pour les deux écarts et l'ajustement).
  - `cash_movements` : `id`, `shop_id`, `place` (string 10), `method` (20), `network` (20 nullable), `reference` (100 nullable), `amount` (integer signé), `type` (30), `reason` (255 nullable), `source_type`/`source_id` (nullable morph), `user_id` (nullable FK), `created_at` ; index (`shop_id`,`place`,`id`), (`shop_id`,`created_at`), (`source_type`,`source_id`). La migration crée une ligne `tiroir` par paiement existant (encaissement → `vente` +montant ; remboursement → `remboursement` −montant), `created_at` du paiement, via `CashMovement::create` dans une boucle (jamais `insert`).
  - `CashMovement` : `BelongsToShop`, `UPDATED_AT = null`, casts (`place`, `type`, `method`, `network` enums ; `bucket()` accesseur → `CashBucket`), `source()` morphTo, `user()`.
  - `App\Support\Cash` (méthodes statiques, à appeler dans une transaction qui a verrouillé la boutique) :
    - `balances(int $shopId, CashPlace $place, ?int $afterId = null): array<string,int>` — clés = valeurs de `CashBucket`, toutes présentes (0 par défaut).
    - `available(int $shopId, CashPlace $place, CashBucket $bucket): int` — pour le tiroir avec une clôture non terminée, somme des lignes d'id > son `movement_mark` (la table `cash_closings` vient Task 2 : `available` la consulte si elle existe ; Task 2 ajoute le test).
    - `write(int $shopId, CashPlace $place, CashBucket $bucket, int $amount, CashMovementType $type, ?User $actor, ?Model $source = null, ?string $reason = null, ?string $reference = null): CashMovement` — refuse `amount === 0` ; si `amount < 0` et `! $type->bypassesBalance()` et `available + amount < 0` → `StockRuleViolation(['amount' => "Il n'y a que {fcfa} en {poche} dans le {lieu}. …"])` (texte du design).
    - `recordPayment(Payment $payment, CashPlace $place, ?CashMovementType $type = null): CashMovement` — encaissement → +montant, type `Vente` par défaut ; remboursement → −montant, type `Remboursement` ; reprend méthode, réseau, référence ; source = le paiement.
  - `WritesSaleStock::writePayments(User $actor, Sale $sale, array $parts, PaymentKind $kind, CashPlace $place = CashPlace::Tiroir): void` — chaque `Payment::create` suivi de `Cash::recordPayment($payment, $place)`.
  - `config/nonke_permissions.php` : labels `caisse.coffre` « Sortir de l'argent du coffre », `caisse.collecter` « Collecter le coffre », `caisse.ajuster` « Corriger la caisse (ajustement) », dans le groupe `Caisse` ; `caisse.coffre` dans `defaults.gerant` ; `patron_only` gagne `caisse.collecter`, `caisse.ajuster`.
  - `BuildsCash` (trait de test, utilise `BuildsSales`) : `cashIn(Shop $shop, CashPlace $place, CashBucket $bucket, int $amount): void` (écrit une ligne `ajustement` sous verrou) ; `drawer(Shop $shop): array` et `safe(Shop $shop): array` (= `Cash::balances`).
- [ ] **Step 1: Tests** (`CashLedgerTest`)
  - `test_une_vente_payee_ecrit_une_ligne_de_caisse_par_paiement` : vente 250 000 en 200 000 espèces + 50 000 Wave → tiroir `especes` 200 000, `wave` 50 000 ; 2 lignes type `vente`, source = paiement.
  - `test_une_annulation_ecrit_des_remboursements_dans_le_tiroir` : vente puis `CancelSale` → tiroir à 0 par poche (lieu par défaut tiroir ; Task 10 ajoute le choix).
  - `test_invariant_paiements_lignes_de_caisse` : après plusieurs ventes, encaissements, abandons et annulations, chaque paiement a exactement une ligne de caisse de même montant signé, même poche.
  - `test_une_ligne_de_caisse_ne_se_modifie_ni_ne_se_supprime`.
  - `test_sortie_refusee_si_la_poche_passerait_sous_zero` : tiroir espèces 20 000, `Cash::write(... -50000, Depense ...)` → `StockRuleViolation` ; Wave vide, sortie Wave refusée même si les espèces suffisent.
  - `test_la_regle_du_solde_relit_sous_verrou` : le solde est lu dans `write` (après le verrou de l'appelant), pas passé en argument — deux `write` successifs de −15 000 sur 20 000 : le second refusé.
  - `test_un_ecart_peut_rendre_un_solde_negatif` : `EcartCloture` −5 000 sur un tiroir vide accepté.
  - `test_nouveaux_droits` : gérant créé a `caisse.coffre` ; `caisse.collecter` non cochable pour un gérant (page des droits filtre `patron_only`).
  - `test_un_vendeur_de_a_ne_lit_pas_la_caisse_de_b` : `CashMovement::count()` sous le vendeur A ne voit rien de B.
- [ ] **Step 2: Run** `php artisan test --filter=CashLedgerTest` — Expected: FAIL.
- [ ] **Step 3: Implement** enums, migration (avec reprise), modèle, `Cash`, `writePayments`, config, morph map ; relancer `RolesAndPermissionsSeeder` en test via `BuildsSales`.
- [ ] **Step 4: Run** le filtre puis toute la suite — Expected: PASS.
- [ ] **Step 5: Commit** `Étape 5 : registre de caisse`.

### Task 2: Clôture en trois temps (actions)

**Files:**
- Create: migration `create_cash_closings_table` ; `app/Enums/CashClosingStatus.php` ; `app/Models/CashClosing.php` ; `app/Actions/Cash/{CountCash,ReviewCashCount,CloseCash}.php` ; `app/Actions/Cash/Concerns/LocksShop.php` (`lockShop(int): Shop`, `logCash(User, ?Model, int $shopId, string, array)`, journal `caisse`)
- Modify: `app/Support/Cash.php` (`available` et repère), morph `cash_closing`
- Test: `tests/Feature/CashClosingTest.php`

**Interfaces:**
- Produces:
  - `CashClosingStatus` : `Comptee='comptee'` « Comptée, à vérifier », `ARecompter='a_recompter'` « À recompter », `Verifiee='verifiee'` « Vérifiée, à clôturer », `Cloturee='cloturee'` « Clôturée » ; `isOpen()` (les trois premiers).
  - `cash_closings` : colonnes du design ; `expected`, `counted`, `differences` JSON (clés `CashBucket`, poches présentes seulement si calculé ≠ 0 ou compté ≠ 0) ; `note`, `recount_note` (255 nullable) ; FK `counted_by`, `verified_by`, `closed_by` ; index (`shop_id`, `status`).
  - `CashClosing` : `BelongsToShop` ; `static open(int $shopId): ?self` (non terminée de la boutique) ; `static lastClosedMark(int $shopId): int` (repère de la dernière clôturée, 0 sinon).
  - `CountCash::allowed(User $actor, int $shopId): bool` (`caisse.compter_cloturer`, sa boutique ou patron, pas de clôture `comptee`/`verifiee` ouverte) ; `handle(User $actor, int $shopId, array $counted, ?string $note): CashClosing` — `$counted` : `array<string,int>` (poches), valeurs entières ≥ 0 ; crée ou met à jour la clôture `a_recompter` ; `movement_mark` = max id `cash_movements` de la boutique ; `expected` = `Cash::balances(tiroir, afterId: lastClosedMark)` jusqu'au repère ; écart non nul sans note → `StockRuleViolation(['note' => …])`.
  - `ReviewCashCount::allowed(User $actor, CashClosing $c): bool` (`caisse.verifier`, sa boutique ou patron, statut `comptee`, `$actor->id !== counted_by`) ; `handle(User $actor, CashClosing $c, bool $approve, ?string $note): CashClosing` — renvoi exige une note.
  - `CloseCash::allowed(User $actor, CashClosing $c): bool` (`caisse.compter_cloturer`, statut `verifiee`) ; `handle(User $actor, CashClosing $c): CashClosing` — par poche : `EcartCloture` (compté − calculé) si ≠ 0, puis `VersCoffre` (tiroir, −compté) et `DepuisTiroir` (coffre, +compté) si compté > 0 ; source = la clôture ; statut `cloturee`. Déjà clôturée → renvoie sans écrire.
  - `Cash::available(…, Tiroir, …)` : si `CashClosing::open($shopId)` a un `movement_mark` → somme des lignes tiroir d'id > repère ; sinon solde total du tiroir.
- [ ] **Step 1: Tests** (`CashClosingTest`)
  - `test_le_gerant_ne_compte_pas` ; `test_le_compteur_ne_verifie_pas_son_comptage` (même le patron) ; `test_clore_avant_verification_refuse`.
  - `test_comptage_juste_verification_cloture` : ventes 300 000 espèces + 40 000 Orange ; compté identique ; vérifié par le gérant ; clôturé par le vendeur → tiroir tout à 0, coffre `especes` 300 000, `orange` 40 000.
  - `test_ecart_exige_une_note_et_est_ecrit` : compté 295 000 → note obligatoire ; après clôture, ligne `ecart_cloture` −5 000, coffre 295 000, tiroir 0.
  - `test_renvoi_au_recomptage` : note obligatoire ; statut `a_recompter` ; nouveau comptage remplace `counted` et `movement_mark`.
  - `test_vente_apres_le_comptage_va_dans_la_periode_suivante` : vente 10 000 après le comptage ; après clôture, tiroir `especes` = 10 000 ; coffre = compté.
  - `test_sortie_du_tiroir_entre_comptage_et_cloture_limitee_a_l_apres_repere` : 100 000 comptés, puis sortie tiroir de 20 000 refusée ; après une vente de 30 000, sortie de 20 000 acceptée ; après clôture, tiroir = 10 000.
  - `test_cloturer_deux_fois_est_sans_effet` ; `test_une_seule_cloture_ouverte_par_boutique`.
  - `test_journal_caisse` : comptage, renvoi, vérification, clôture journalisés sous la boutique.
- [ ] **Step 2: Run** `php artisan test --filter=CashClosingTest` — Expected: FAIL.
- [ ] **Step 3: Implement** migration, enum, modèle, actions, `Cash::available`.
- [ ] **Step 4: Run** le filtre puis toute la suite — Expected: PASS.
- [ ] **Step 5: Commit** `Étape 5 : clôture de caisse en trois temps`.

### Task 3: Coffre, collecte, dépense libre, ajustement (actions)

**Files:**
- Create: migration `create_cash_collections_table` ; `app/Models/CashCollection.php` ; `app/Actions/Cash/{MoveSafeToDrawer,CollectSafe,RecordExpense,AdjustCash}.php`
- Test: `tests/Feature/CashSafeTest.php`

**Interfaces:**
- Consumes: `Cash::write`, `LocksShop`.
- Produces:
  - `cash_collections` : `id`, `shop_id`, `expected` JSON, `collected` JSON, `note` (255 nullable), `user_id`, `created_at` ; ajout seul.
  - `MoveSafeToDrawer::handle(User $actor, int $shopId, CashBucket $bucket, int $amount, ?string $reason, ?string $reference): void` — `caisse.coffre` ; paire `DepuisCoffre` (−) / `VersTiroir` (+).
  - `CollectSafe::handle(User $actor, int $shopId, array $collected, ?string $note): CashCollection` — `caisse.collecter` ; `expected` = `Cash::balances(coffre)` ; par poche : `EcartCollecte` (collecté − attendu) si ≠ 0, `Collecte` (−collecté) si > 0 ; note obligatoire si un écart ; source = la collecte.
  - `RecordExpense::handle(User $actor, int $shopId, CashPlace $place, CashBucket $bucket, int $amount, string $reason, ?string $reference): CashMovement` — `caisse.sortie` (+ `caisse.coffre` si coffre) ; motif obligatoire (≤ 255) ; type `Depense`.
  - `AdjustCash::handle(User $actor, int $shopId, CashPlace $place, CashBucket $bucket, int $signedAmount, string $reason): CashMovement` — `caisse.ajuster` ; motif obligatoire ; type `Ajustement`.
  - Chaque action : `static allowed(User $actor, int $shopId, …): bool`, journal `caisse` avec montants, lieu, poche.
- [ ] **Step 1: Tests**
  - `test_le_vendeur_ne_touche_pas_au_coffre` (dépense depuis le coffre et passage refusés même avec `caisse.sortie` accordé, sans `caisse.coffre`).
  - `test_passage_coffre_vers_tiroir` : coffre 50 000 → passage 20 000 → coffre 30 000, tiroir 20 000 ; passage de 60 000 refusé.
  - `test_collecte_par_le_patron_seul_vide_le_coffre` ; `test_collecte_avec_ecart_exige_une_note` (coffre 100 000, collecté 98 000 → `ecart_collecte` −2 000, coffre 0).
  - `test_depense_libre_patron_motif_obligatoire` ; gérant sans `caisse.sortie` refusé.
  - `test_ajustement_patron_seul_peut_rendre_negatif`.
- [ ] **Step 2: Run** `php artisan test --filter=CashSafeTest` — Expected: FAIL.
- [ ] **Step 3: Implement** migration, modèle, actions.
- [ ] **Step 4: Run** le filtre puis toute la suite — Expected: PASS.
- [ ] **Step 5: Commit** `Étape 5 : coffre, collecte et dépenses`.

### Task 4: Écrans de caisse

**Files:**
- Create: `app/Http/Controllers/CashController.php` (page caisse, comptage, vérification, clôture, historique) ; `app/Http/Controllers/CashOperationController.php` (dépense, coffre → tiroir, collecte, ajustement) ; `app/Http/Requests/CashAmountsRequest.php` ; vues `resources/views/cash/{index,count,review,expense,safe-move,collect,adjust,closing}.blade.php` ; partiel `cash/_buckets.blade.php` (un champ par poche)
- Modify: `routes/web.php`, `app/Support/Navigation.php` (« Caisse », icône `cash` à ajouter à `x-icon`), `app/Http/Controllers/DashboardController.php` + vue (« Caisse à vérifier », « Caisse vérifiée à clôturer »), `app/Support/ActivityPresenter.php` (rendu du log `caisse`)
- Test: `tests/Feature/CashScreenTest.php`

**Interfaces:**
- Consumes: actions Tasks 2–3.
- Produces: routes `caisse.index` `GET /caisse` ; `caisse.count` `GET|POST /caisse/comptage` ; `caisse.review` `GET|POST /caisse/clotures/{closing}/verification` ; `caisse.close` `POST /caisse/clotures/{closing}/cloture` ; `caisse.closings.show` `GET /caisse/clotures/{closing}` ; `caisse.expense` `GET|POST /caisse/depense` ; `caisse.safe-move` `GET|POST /caisse/coffre-vers-tiroir` ; `caisse.collect` `GET|POST /caisse/collecte` ; `caisse.adjust` `GET|POST /caisse/ajustement`. Accès à `/caisse` : un des droits `caisse.compter_cloturer|caisse.verifier|caisse.sortie|depenses.approuver` (middleware `can:` en OR via `Gate::any` dans le contrôleur). Patron en vue « toutes » : message « Choisissez une boutique » (comme `ventes.create`).
- `CashController::index` montre : soldes tiroir et coffre par poche, seulement si `$user->canAny(['caisse.verifier', 'caisse.sortie', 'caisse.collecter'])` (simplification du design : le vendeur ne voit jamais les soldes calculés ; il voit calculé et écarts sur la fiche d'une clôture une fois son comptage saisi), mouvements de la période (pagination 25, lien vers la source : vente, arrivage, SAV, clôture), boutons selon `allowed()`, 10 dernières clôtures et collectes.
- [ ] **Step 1: Tests**
  - `test_le_vendeur_voit_les_mouvements_mais_pas_les_soldes` : `assertSee` d'un montant de ligne, `assertDontSee` du libellé « Solde du tiroir ».
  - `test_le_comptage_n_affiche_pas_le_calcule` : la page comptage ne contient pas le solde attendu.
  - `test_parcours_comptage_verification_cloture_http` (vendeur → gérant → vendeur, redirections et statuts).
  - `test_montants_invalides_refuses` : `-5`, `12.5`, `''`, `abc` dans une poche → erreur sur `counted.especes` ; Wave sans référence pour une dépense → erreur `reference`.
  - `test_patron_vue_toutes_doit_choisir_une_boutique`.
  - `test_accueil_signale_la_caisse_a_verifier` (gérant) et `à clôturer` (vendeur).
  - `test_un_vendeur_de_a_n_ouvre_pas_une_cloture_de_b` → 404.
- [ ] **Step 2: Run** `php artisan test --filter=CashScreenTest` — Expected: FAIL.
- [ ] **Step 3: Implement** contrôleurs, requête, vues (mobile d'abord, champs `x-number-field` par poche, poches mobile money avec référence), routes, menu, accueil, présentation du journal.
- [ ] **Step 4: Run** le filtre puis toute la suite ; `npm run build` — Expected: PASS.
- [ ] **Step 5: Commit** `Étape 5 : écrans de caisse`.

### Task 5: Paiement des fournisseurs d'un arrivage

**Files:**
- Create: migration `add_total_to_purchases_table` (colonne + remplissage) ; `app/Actions/Cash/PaySupplier.php`
- Modify: `app/Actions/Stock/RecordPurchase.php` (calcule `total`), `app/Models/Purchase.php` (`cashMovements()`, `paid(): int`, `remaining(): int`), `app/Http/Controllers/PurchaseController.php` + `resources/views/purchases/show.blade.php` (total, payé, reste, liste, formulaire), `routes/web.php`
- Test: `tests/Feature/SupplierPaymentTest.php`

**Interfaces:**
- Produces:
  - `purchases.total` (unsigned integer, défaut 0) = Σ `acquisition_cost` des appareils + Σ `quantity × unit_cost` des accessoires, figé par `RecordPurchase` ; la migration remplit les existants avec Σ `quantity × unit_cost` des mouvements `achat` de l'arrivage.
  - `PaySupplier::allowed(User $actor, Purchase $p): bool` (`stock.acheter`, boutique de l'arrivage ou patron) ; `handle(User $actor, Purchase $p, CashPlace $place, CashBucket $bucket, int $amount, ?string $reference, string $idempotencyKey): CashMovement` — coffre → `caisse.coffre` ; verrou boutique puis arrivage ; `paid + amount ≤ total` sinon `StockRuleViolation(['amount' => 'Reste à payer : …'])` ; type `Fournisseur`, motif « Arrivage n° {id} – {fournisseur} – facture {n°|sans numéro} », source = l'arrivage ; la migration de cette tâche ajoute `cash_movements.idempotency_key` (string 64, nullable, unique) : jeton déjà vu → renvoie la ligne existante sans écrire. Pas de contrôle `InventoryGuard`.
  - Route `arrivages.pay` `POST /arrivages/{purchase}/paiements` (`can:stock.acheter`).
- [ ] **Step 1: Tests**
  - `test_total_fige_a_l_enregistrement` : 2 appareils 200 000 + 10 coques × 1 500 → 415 000 ; `CorrectDevice` d'un coût ensuite → total inchangé.
  - `test_paiements_partiels_et_reste` : 300 000 espèces depuis le coffre puis 115 000 Orange depuis le tiroir → reste 0 ; un franc de plus refusé.
  - `test_vendeur_sans_stock_acheter_refuse` ; `test_coffre_exige_caisse_coffre`.
  - `test_paiement_fournisseur_double_envoi` : même jeton deux fois → une ligne.
  - `test_paiement_permis_pendant_un_inventaire`.
- [ ] **Step 2: Run** `php artisan test --filter=SupplierPaymentTest` — Expected: FAIL.
- [ ] **Step 3: Implement** migration, `RecordPurchase`, modèle, action, écran.
- [ ] **Step 4: Run** le filtre puis toute la suite — Expected: PASS.
- [ ] **Step 5: Commit** `Étape 5 : paiement des fournisseurs`.

### Task 6: Dépenses récurrentes

**Files:**
- Create: migration `create_recurring_expenses_table` ; `app/Enums/ExpenseRhythm.php` ; `app/Models/RecurringExpense.php` ; `app/Actions/Cash/{ApproveRecurringExpense,SkipRecurringExpense}.php` ; `app/Http/Controllers/RecurringExpenseController.php` ; vues `recurring-expenses/{form,approve}.blade.php`
- Modify: `resources/views/shops/show.blade.php` (liste et ajout, patron), `resources/views/cash/index.blade.php` (« Dépenses à approuver »), accueil, `routes/web.php`, morph `recurring_expense`
- Test: `tests/Feature/RecurringExpenseTest.php`

**Interfaces:**
- Produces:
  - `ExpenseRhythm` : `Hebdomadaire='hebdomadaire'`, `Mensuel='mensuel'` ; `next(CarbonImmutable $d): CarbonImmutable` (`addWeek` / `addMonthNoOverflow`).
  - `recurring_expenses` : colonnes du design ; `RecurringExpense` (`BelongsToShop`, `LogsActivity` log `caisse` sur création/modification) ; scope `due()` (`active` et `next_due_on <= today()`).
  - `ApproveRecurringExpense::allowed(User $actor, RecurringExpense $e): bool` (patron, ou `depenses.approuver` + sa boutique + `approvable_by_manager`) ; `handle(User $actor, RecurringExpense $e, CashPlace $place, CashBucket $bucket, int $amount, ?string $reference): CashMovement` — non-patron : `amount === planned_amount` sinon `StockRuleViolation(['amount' => 'Le gérant approuve au montant prévu ({fcfa}). Pour un autre montant, demandez au patron.'])` ; verrou boutique puis la dépense ; refuse si `next_due_on > today` ; type `Depense`, motif « {libellé} – échéance du {date} » ; `next_due_on` avance d'un rythme.
  - `SkipRecurringExpense::handle(User $actor, RecurringExpense $e, string $note): void` — patron ; avance sans sortie ; journal.
  - Routes (patron) `boutiques.depenses.{create,store,edit,update}` sous `/boutiques/{shop}/depenses` ; `depenses.approve` `GET|POST /depenses/{expense}/approbation` ; `depenses.skip` `POST /depenses/{expense}/saut`.
- [ ] **Step 1: Tests**
  - `test_a_approuver_a_l_echeance` : `next_due_on` = demain → absente ; aujourd'hui → présente (`travelTo`).
  - `test_gerant_approuve_au_montant_prevu` → ligne `depense` −50 000 auteur gérant, `next_due_on` +1 mois ; autre montant refusé au gérant, accepté du patron.
  - `test_non_approuvable_par_le_gerant` → gérant refusé, patron accepté.
  - `test_fin_de_mois` : 31 janvier mensuel → 28 février (ou 29).
  - `test_echeances_en_retard_une_par_une` : deux mois de retard → deux approbations successives, motifs avec les deux dates.
  - `test_saut_par_le_patron_note_obligatoire`.
  - `test_vendeur_ne_peut_pas_approuver`.
- [ ] **Step 2: Run** `php artisan test --filter=RecurringExpenseTest` — Expected: FAIL.
- [ ] **Step 3: Implement**.
- [ ] **Step 4: Run** le filtre puis toute la suite — Expected: PASS.
- [ ] **Step 5: Commit** `Étape 5 : dépenses récurrentes`.

### Task 7: SAV — données et ouverture

**Files:**
- Create: migration `create_after_sales_table` (+ `payments.after_sale_id` nullable FK, `sale_items.after_sale_id` nullable FK + `returned_at` nullable) ; `app/Enums/{AfterSaleStatus,AfterSaleDecision}.php` ; `app/Models/AfterSale.php` ; `app/Actions/AfterSales/OpenAfterSale.php` ; `database/factories/AfterSaleFactory.php` (si utile)
- Modify: `app/Models/{Payment,SaleItem,Sale,Device}.php` (relations), morph `after_sale`
- Test: `tests/Feature/AfterSaleOpenTest.php`

**Interfaces:**
- Produces:
  - `AfterSaleStatus` : `Ouvert='ouvert'` « À décider », `EnReparation='en_reparation'` « En réparation », `Refuse='refuse'` « Refusé », `Termine='termine'` « Terminé ». `AfterSaleDecision` : `Reparation`, `Echange`, `Remboursement`, `Refus` (valeurs minuscules).
  - `after_sales` : colonnes du design ; `number` unique `{receipt_prefix}-S0001` (suite du max de la boutique, comme `assignNumber`).
  - `AfterSale` : `BelongsToShop` ; `sale()`, `saleItem()`, `device()`, `replacement()`, `previous()` ; `warrantyEndsAt(): ?Carbon` (de la vente d'origine) ; `refundableAmount(): int` = `saleItem.line_total` + Σ `complement` de la chaîne `previous`.
  - `Device::openAfterSale(): ?AfterSale` (ouvert ou en réparation).
  - `OpenAfterSale::allowed(User $actor, Sale $sale): bool` (`ventes.vendre`, boutique de la vente) ; `handle(User $actor, Device $device, string $reason, string $idempotencyKey): AfterSale` — retrouve la vente : la ligne de vente de l'appareil sans `returned_at` dans une vente `payee`, sinon le dernier SAV `termine` par `Echange` dont `replacement_device_id` = l'appareil (alors `previous_after_sale_id`, même `sale_id`/`sale_item_id`) ; refus : appareil d'une autre boutique (« IMEI introuvable… »), pas `vendu`, garantie 0 ou `warrantyEndsAt()->endOfDay() < now()` (« Garantie terminée le {date} »), SAV déjà ouvert ; motif obligatoire ; journal `sav` « SAV ouvert ».
- [ ] **Step 1: Tests**
  - `test_ouverture_sous_garantie` : vente 30 jours, J+10 → SAV `ouvert`, numéro `ABG-S0001`.
  - `test_garantie_dernier_jour` : J+30 accepté, J+31 refusé.
  - `test_garantie_zero_refusee` ; `test_double_sav_refuse` ; `test_appareil_d_une_autre_boutique_sans_fuite` ; `test_vente_annulee_refusee`.
  - `test_sav_sur_un_remplacant_rattache_au_sav_d_origine` (préparé avec un SAV échange en base : factory ou action Task 8 — test placé Task 8 si plus simple).
- [ ] **Step 2: Run** `php artisan test --filter=AfterSaleOpenTest` — Expected: FAIL.
- [ ] **Step 3: Implement**.
- [ ] **Step 4: Run** le filtre puis toute la suite — Expected: PASS.
- [ ] **Step 5: Commit** `Étape 5 : ouverture d'un SAV`.

### Task 8: SAV — décisions

**Files:**
- Create: `app/Actions/AfterSales/{StartRepair,FinishRepair,ExchangeDevice,RefundAfterSale,RefuseAfterSale}.php` ; `app/Actions/AfterSales/Concerns/ReturnsDevice.php`
- Test: `tests/Feature/AfterSaleDecisionTest.php`

**Interfaces:**
- Consumes: `Cash::write`, `Cash::recordPayment`, `WritesSaleStock::checkPayments` (extraire en `App\Support\PaymentParts::check(int $total, array $parts): array` si le trait ne s'y prête pas).
- Produces (chacune : `static allowed(User $actor, AfterSale $a): bool` = `sav.valider` + boutique ou patron + statut attendu ; verrou boutique → SAV → appareils ; journal `sav` avec avant/après) :
  - `StartRepair::handle(User, AfterSale, ?string $note)` : `ouvert` → `en_reparation`, `decision` `reparation`.
  - `FinishRepair::handle(User, AfterSale, int $cost, ?CashPlace $place, ?CashBucket $bucket, ?string $reference)` : `en_reparation` → `termine` ; coût > 0 → `Cash::write(-cost, ReparationSav, source SAV, motif « SAV n° … – réparation »)` (coffre → `caisse.coffre`).
  - `ExchangeDevice::handle(User, AfterSale, string $imei, array $payments, string $idempotencyKey)` : remplaçant de la boutique, `sellable()`, `sale_price` non nul ; `sale_price >= saleItem.unit_price` sinon `StockRuleViolation(['imei' => "Le remplaçant doit coûter au moins {fcfa}. Sinon, remboursez le client."])` ; complément = différence ; parts de paiement = complément exactement → `Payment` (encaissement, `sale_id` null, `after_sale_id`) + `Cash::recordPayment($p, Tiroir, ComplementSav)` ; `ReturnsDevice::takeBack()` sur l'appareil retourné ; remplaçant → `vendu`, mouvement `sav` −1 (`unit_cost` = prix de revient, document = SAV) ; copie `replacement_price`, `replacement_cost`, `complement` ; ligne de vente `returned_at`, `after_sale_id` (première fois seulement : pour un remplaçant, la ligne est déjà marquée).
  - `RefundAfterSale::handle(User, AfterSale, CashPlace $place, CashBucket $bucket, ?string $reference)` : montant = `refundableAmount()` ; `Payment` remboursement (`sale_id` de la vente, `after_sale_id`) + `Cash::recordPayment($p, $place)` (règle du solde) ; `takeBack()` ; ligne `returned_at`.
  - `RefuseAfterSale::handle(User, AfterSale, string $note)` : note obligatoire ; `refuse`.
  - `ReturnsDevice::takeBack(User $actor, AfterSale $a, Device $device)` : statut `a_reparer`, `condition` `occasion`, `sale_price` null, mouvement `sav` +1 (`unit_cost` = prix de revient, document = SAV, motif « Retour SAV n° … »).
- [ ] **Step 1: Tests**
  - `test_reparation_coût_sorti_de_la_caisse` : coût 15 000 depuis le tiroir espèces → ligne `reparation_sav` −15 000 ; appareil reste `vendu` ; coût 0 → aucune ligne.
  - `test_echange_meme_prix_sans_complement` ; `test_echange_plus_cher_avec_complement` (250 000 → 280 000 : complément 30 000 encaissé, tiroir +30 000 `complement_sav`).
  - `test_echange_moins_cher_refuse` ; `test_remplacant_non_vendable_ou_autre_boutique_refuse_sans_fuite` ; `test_remplacant_sans_prix_refuse`.
  - `test_la_remise_d_origine_n_est_pas_reprise` : ligne `unit_price` 250 000, `line_total` 240 000, remplaçant 250 000 → complément 0.
  - `test_appareil_retourne_a_reparer_occasion_sans_prix` (mouvement `sav` +1, quantité de stock cohérente).
  - `test_remboursement_egal_a_la_ligne_apres_remise` : vente de 2 lignes avec remise répartie → rembourse `line_total` de l'appareil seulement ; `Sale::netPaid()` baisse d'autant ; l'accessoire reste vendu.
  - `test_remboursement_refuse_si_la_poche_est_vide` puis accepté depuis le coffre (avec `caisse.coffre`).
  - `test_remboursement_d_un_remplacant_inclut_les_complements` ; `test_sav_sur_un_remplacant_rattache_au_sav_d_origine` (même date de fin de garantie).
  - `test_refus_note_obligatoire` ; `test_vendeur_ne_decide_pas` ; `test_gerant_de_b_ne_decide_pas`.
  - `test_decision_deux_fois_est_sans_effet` (deuxième appel → statut déjà `termine` : `StockRuleViolation` « Ce SAV est déjà traité. », aucune écriture).
- [ ] **Step 2: Run** `php artisan test --filter=AfterSaleDecisionTest` — Expected: FAIL.
- [ ] **Step 3: Implement**.
- [ ] **Step 4: Run** le filtre puis toute la suite — Expected: PASS.
- [ ] **Step 5: Commit** `Étape 5 : décisions de SAV`.

### Task 9: SAV — écrans et reçus

**Files:**
- Create: `app/Http/Controllers/AfterSaleController.php` ; vues `after-sales/{index,create,show,ticket}.blade.php` (+ `pdf` si le gabarit A5 des ventes se réutilise simplement)
- Modify: `routes/web.php`, `app/Support/Navigation.php` (« SAV », icône `wrench`), fiche vente (bouton « Ouvrir un SAV » sur une ligne d'appareil sous garantie, SAV liés), fiche appareil (SAV ouvert), `app/Support/StockHistory.php` (mouvements `sav` → lien `sav.show`), `app/Support/ActivityPresenter.php` (log `sav`), accueil (« SAV à décider »)
- Test: `tests/Feature/AfterSaleScreenTest.php`

**Interfaces:**
- Produces: routes `sav.index` `GET /sav?statut=` ; `sav.create` `GET /sav/nouveau?imei=` ; `sav.store` `POST /sav` ; `sav.show` `GET /sav/{afterSale}` ; `sav.repair.start|sav.repair.finish|sav.exchange|sav.refund|sav.refuse` (POST, `/sav/{afterSale}/…`) ; `sav.ticket` `GET /sav/{afterSale}/ticket`. Middleware `can:ventes.vendre` pour lire et ouvrir ; décisions contrôlées par `allowed()`.
- [ ] **Step 1: Tests**
  - `test_parcours_http_ouverture_puis_remboursement`.
  - `test_ticket_echange_montre_les_deux_imei_le_complement_et_la_garantie` ; `test_le_ticket_ne_montre_aucun_cout`.
  - `test_fiche_vente_propose_le_sav_sous_garantie_seulement`.
  - `test_historique_appareil_lie_le_sav`.
  - `test_un_vendeur_de_a_ne_lit_pas_les_sav_de_b` → 404 et liste vide.
- [ ] **Step 2: Run** `php artisan test --filter=AfterSaleScreenTest` — Expected: FAIL.
- [ ] **Step 3: Implement**.
- [ ] **Step 4: Run** le filtre puis toute la suite ; `npm run build` — Expected: PASS.
- [ ] **Step 5: Commit** `Étape 5 : écrans et reçus SAV`.

### Task 10: Annulation qui rembourse le net

**Files:**
- Modify: `app/Actions/Sales/CancelSale.php` (signature), `app/Actions/Sales/Concerns/WritesSaleStock.php` (`putBack` saute les lignes `returned_at`), `app/Http/Controllers/SaleWorkflowController.php` + fiche vente (choix du lieu)
- Test: `tests/Feature/CancelSaleTest.php` (ajouts)

**Interfaces:**
- Produces: `CancelSale::handle(User $actor, Sale $sale, string $reason, CashPlace $place = CashPlace::Tiroir): Sale` — refuse si un SAV de la vente est `ouvert`/`en_reparation` (« Cette vente a un SAV en cours : traitez-le d'abord. ») ou `termine` par `echange` (« Un appareil de cette vente a été échangé : elle ne peut plus être annulée. ») ; rembourse par poche `encaissé − remboursé` (> 0), référence = celle du premier encaissement de la poche ; coffre → `caisse.coffre` ; règle du solde.
- [ ] **Step 1: Tests**
  - `test_annulation_rembourse_le_net_par_poche` : vente 260 000 (appareil 250 000 + accessoire 10 000), payée 200 000 espèces + 60 000 Orange ; SAV de l'appareil remboursé 250 000 en espèces (depuis le coffre) ; annulation → un seul remboursement de 10 000 en Orange (le net espèces est négatif, donc rien en espèces) ; `netPaid()` = 0 ; aucun montant négatif.
  - `test_annulation_ne_remet_pas_en_stock_la_ligne_rendue`.
  - `test_annulation_refusee_avec_un_sav_ouvert` ; `test_annulation_refusee_apres_un_echange`.
  - `test_annulation_depuis_le_coffre` et `test_annulation_refusee_si_le_tiroir_est_vide`.
- [ ] **Step 2: Run** `php artisan test --filter=CancelSaleTest` — Expected: FAIL.
- [ ] **Step 3: Implement** : net global = `netPaid()` ; par poche dans l'ordre `CashBucket::cases()`, montant = min(net de la poche si > 0, net global restant).
- [ ] **Step 4: Run** le filtre puis toute la suite — Expected: PASS.
- [ ] **Step 5: Commit** `Étape 5 : annulation au net`.

### Task 11: Inventaire et SAV

**Files:**
- Modify: `app/Actions/Stock/ReviewInventory.php` (`salesOf` reconnaît aussi un remplaçant sorti par SAV : libellé « Échangé en SAV : {numéro} »)
- Test: `tests/Feature/InventoryDuringSalesTest.php` (ajouts)

**Interfaces:**
- Consumes: mouvements `sav` (Task 8).
- [ ] **Step 1: Tests**
  - `test_remplacant_lu_puis_sorti_en_sav_est_sorti` (pas « inconnu »).
  - `test_appareil_retourne_apres_ouverture_lu_est_present` (pas d'écart).
  - `test_appareil_retourne_apres_ouverture_non_lu_est_non_verifie` (jamais `perdu`).
- [ ] **Step 2: Run** `php artisan test --filter=InventoryDuringSalesTest` — Expected: FAIL sur le premier.
- [ ] **Step 3: Implement**.
- [ ] **Step 4: Run** le filtre puis toute la suite — Expected: PASS.
- [ ] **Step 5: Commit** `Étape 5 : inventaire et SAV`.

### Task 12: Scénario de fin d'étape, données d'essai, CLAUDE.md

**Files:**
- Create: `tests/Feature/CashDayScenarioTest.php`
- Modify: `database/seeders/DemoSeeder.php`, `CLAUDE.md` (section « How stage 5 implemented cash and after-sales », ligne Commands sur les données d'essai)
- [ ] **Step 1: Test** `test_une_journee_d_essai_tombe_juste` : dans la boutique A, ventes espèces et Wave, une annulation (depuis le tiroir), un paiement fournisseur depuis le coffre (après un passage préalable alimenté par une clôture précédente), une dépense récurrente approuvée, un SAV remboursé, un échange avec complément ; comptage = calculé par poche ; vérification par le gérant ; clôture ; assertions : tiroir 0 partout, coffre = clôture précédente − fournisseur + compté ; collecte du patron → coffre 0 ; invariant paiements ↔ lignes de caisse ; quantité de chaque accessoire = somme de ses mouvements.
- [ ] **Step 2: Run** — Expected: PASS (sinon corriger dans la tâche fautive).
- [ ] **Step 3: DemoSeeder** : une clôture terminée et une clôture comptée à vérifier (boutique 1), deux dépenses récurrentes dont une à approuver, un arrivage partiellement payé, un SAV par décision (réparation, échange, remboursement), tout via les actions ; vérifier `php artisan migrate:fresh --seed && php artisan db:seed --class=DemoSeeder`.
- [ ] **Step 4: CLAUDE.md** mis à jour ; `php vendor/bin/pint` ; suite complète verte.
- [ ] **Step 5: Commit** `Étape 5 : scénario de fin d'étape et données d'essai`.
