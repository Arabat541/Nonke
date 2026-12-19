# Étape 4 — Clients et vente comptant : plan d'implémentation

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Fiches clients communes, vente comptant (panier, remise plafonnée avec mise en attente et validation à distance, garantie, paiement complet en plusieurs parts), reçus ticket 58 mm et PDF A5, annulation, et inventaire qui reste juste quand on vend pendant le comptage.

**Architecture:** Nouvelles tables `customers` (commune), `sales`, `sale_items`, `payments` (`BelongsToShop`, `payments` en ajout seul). Toute écriture passe par des actions `App\Actions\Sales\*` (transaction, `lockForUpdate`, un mouvement de stock par ligne, `allowed()` statique), sur le modèle de `App\Actions\Stock\*`. Le stock bouge dès la mise en attente (appareil `reserve`). Les actions d'inventaire de l'étape 3 gagnent des repères d'id de mouvement pour corriger les ventes faites après le comptage.

**Tech Stack:** Laravel 13, PHP 8.3, MySQL 8.4, Blade + Alpine 3 + Tailwind 4, spatie/laravel-permission 8, spatie/laravel-activitylog 4.12, barryvdh/laravel-dompdf (ajouté Task 8).

**Spec:** [docs/superpowers/specs/2026-12-19-etape-4-clients-vente-comptant-design.md](../specs/2026-12-19-etape-4-clients-vente-comptant-design.md) (et SPEC.md)

## Global Constraints

- Montants : entiers FCFA, jamais de décimales ; remise, total, parts de paiement ≥ 0.
- Plafond de remise : `floor(subtotal × app(Settings::class)->get('remise_plafond_pct') / 100)` ; remise > plafond → `en_attente`, sauf auteur avec `remises.valider`.
- Somme des parts de paiement = `total` exactement ; mobile money : `network` ∈ `orange|mtn|moov|wave` et `reference` obligatoires.
- Prix et coût copiés sur `sale_items` à la création ; un changement de prix ultérieur ne touche jamais une vente.
- Quantité d'un accessoire = somme de ses mouvements, toujours ; `quantity` ≥ 0.
- Ne jamais écrire un modèle `BelongsToShop` avec `saveQuietly`, `createQuietly`, `insert`, `upsert` ou un `update(['shop_id'=>…])` en query builder.
- Un IMEI d'une autre boutique est refusé avec le même message qu'un IMEI inconnu (« IMEI introuvable dans le stock de cette boutique »), sans nommer la boutique.
- Coûts et bénéfices affichés seulement avec `marges.voir` (fiche vente, recherche d'articles en JSON, reçus jamais).
- Règles refusées : `throw new StockRuleViolation(['champ' => 'message'])`, transformées en erreurs de validation par les contrôleurs. Droits : `allowed()` statique sur chaque action, pas de policy (`Gate::before` contournerait les contrôles de statut pour le patron).
- Ventes, clients jamais supprimés ; `payments` et `stock_movements` en ajout seul.
- Interface en français, mobile d'abord (composants `x-field`, `x-number-field`, `x-page-header`, `x-icon`, classes `btn-*`), URLs en français, pagination 25, montants via `fcfa()`, téléphones via `Phone::normalize`/`Phone::format`.
- Tests sur MySQL `nonke_test` : `source .superpowers/env.sh && php artisan test` ; format : `php vendor/bin/pint`.
- Commits terminés par `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.

## Review Focus

1. Double tap sur « Encaisser » (vente directe ou vente validée) ou rechargement après coupure : une seule vente, une seule série de paiements (Task 3 `test_jeton_deja_utilise_renvoie_la_meme_vente`, Task 4 `test_encaisser_deux_fois_est_sans_effet`).
2. Le même IMEI deux fois dans le panier, ou vendu par un second vendeur après une première vente : refusé (Task 3 `test_imei_saisi_deux_fois_refuse`, `test_imei_vendu_une_seule_fois`).
3. Montants saisis négatifs, décimaux, vides, remise supérieure au total, part de paiement à 0 : erreurs de validation sur le bon champ (Task 7 `test_montants_invalides_refuses`).
4. Prix changé par le gérant ou le patron pendant qu'une vente attend sa validation : la vente garde le prix de la mise en attente (Task 4 `test_changement_de_prix_pendant_l_attente_sans_effet`).
5. Fuite du prix de revient dans la recherche d'articles (JSON), la fiche vente ou un reçu pour un vendeur : `assertDontSee`/`assertJsonMissingPath` (Task 7 `test_aucun_cout_sans_marges`, Task 8 `test_le_recu_ne_montre_aucun_cout`).

---

### Task 1: Fiches clients

**Files:**
- Create: migration `create_customers_table` ; `app/Models/Customer.php` ; `app/Enums/CustomerLevel.php` ; `database/factories/CustomerFactory.php` ; `app/Http/Controllers/CustomerController.php` ; `app/Http/Requests/CustomerRequest.php` ; vues `resources/views/customers/{index,show,form}.blade.php`
- Modify: `routes/web.php`, `app/Support/Navigation.php`, `app/Providers/AppServiceProvider.php` (morph `customer`)
- Test: `tests/Feature/CustomerTest.php`

**Interfaces:**
- Produces:
  - `customers` : `id`, `name` (string 120), `phone` (char 10, unique), `address` (string 255, nullable), `level` (string 10, défaut `simple`), `origin_shop_id` (FK nullable), `archived_at` (nullable), timestamps ; index `name`.
  - `CustomerLevel` : `Simple='simple'` « Fiche simple », `Complete='complete'` « Fiche complète ».
  - `Customer` (pas de `BelongsToShop`) : `LogsActivity` (log `client`, `logOnly(['name','phone','address','archived_at'])`, `logOnlyDirty`), `tapActivity` met `shop_id` null ; `originShop()`, `sales()` (hasMany, portée de boutique de `Sale` appliquée) ; scope `active()` (`archived_at` null) ; `isArchived(): bool`.
  - Routes (middleware `can:ventes.vendre`) : `clients.index` `GET /clients?q=`, `clients.create`, `clients.store` (`POST /clients`, répond JSON `{id, name, phone}` si `wantsJson`), `clients.show`, `clients.edit`, `clients.update` ; `clients.search` `GET /clients/recherche?q=` → JSON `list<{id, name, phone_formatted}>` (actifs, 10 au plus, par numéro normalisé ou nom) ; `clients.archive` / `clients.restore` (`PATCH`, `role:patron`).
  - `origin_shop_id` = `ShopContext::shopId()` à la création (null pour le patron en vue toutes).
- [ ] **Step 1: Tests**
  - `test_creer_un_client_normalise_le_numero` : POST `phone` « 07 07 12 34 56 » → `0707123456`, `origin_shop_id` = boutique du vendeur.
  - `test_numero_deja_utilise_refuse` : erreur sur `phone` avec le nom du client existant dans le message (« Ce numéro est déjà celui de {nom} »).
  - `test_un_client_est_visible_dans_toutes_les_boutiques` : créé par le vendeur A, lu et modifié par le vendeur B.
  - `test_recherche_par_numero_ou_nom` : `q=0707` et `q=koff` trouvent le client ; client archivé absent.
  - `test_seul_le_patron_archive` : vendeur → 403 ; patron → `archived_at` rempli.
  - `test_modification_journalisee` : changement de nom → activité log `client`, `shop_id` null, avant/après.
  - `test_sans_droit_de_vente_pas_d_acces` : utilisateur sans `ventes.vendre` → 403 sur `/clients`.
- [ ] **Step 2: Run** `php artisan test --filter=CustomerTest` — Expected: FAIL.
- [ ] **Step 3: Implement** migration, modèle, factory (numéros `07` + 8 chiffres), contrôleur, requête (normalisation avant `unique`), vues (liste paginée 25 avec recherche ; fiche : nom, numéro formaté, adresse, boutique d'origine, achats remplis à la Task 7), entrée de menu « Clients » (`icon` `users`, `active` `clients.*`, visible avec `ventes.vendre`).
- [ ] **Step 4: Run** le filtre puis toute la suite — Expected: PASS.
- [ ] **Step 5: Commit** `Étape 4 : fiches clients`.

### Task 2: Données des ventes, statut « réservé », répartition de la remise

**Files:**
- Create: migrations `create_sales_table`, `create_sale_items_table`, `create_payments_table` ; `app/Enums/{SaleStatus,PaymentMethod,MobileNetwork,PaymentKind}.php` ; `app/Models/{Sale,SaleItem,Payment}.php` ; `database/factories/SaleFactory.php` ; `app/Support/DiscountSplit.php`
- Modify: `app/Enums/DeviceStatus.php`, `app/Providers/AppServiceProvider.php` (morph `sale`)
- Test: `tests/Feature/SaleScopingTest.php`, `tests/Unit/DiscountSplitTest.php`

**Interfaces:**
- Produces:
  - `DeviceStatus::Reserve` (`'reserve'`, « Réservé »), hors `sellable()`.
  - `SaleStatus` : `EnAttente='en_attente'` « En attente de validation », `Refusee='refusee'` « Remise refusée », `AEncaisser='a_encaisser'` « À encaisser », `Payee='payee'` « Payée », `Abandonnee='abandonnee'` « Abandonnée », `Annulee='annulee'` « Annulée » ; `isOpen(): bool` (les trois premiers).
  - `PaymentMethod` : `Especes='especes'` « Espèces », `MobileMoney='mobile_money'` « Mobile money ». `MobileNetwork` : `Orange`, `Mtn`, `Moov`, `Wave` (valeurs minuscules, labels « Orange Money », « MTN MoMo », « Moov Money », « Wave »). `PaymentKind` : `Encaissement='encaissement'`, `Remboursement='remboursement'`.
  - `sales`, `sale_items`, `payments` : colonnes exactes du design (section « Données »). `sale_items.previous_status` nullable string 20 ; `sale_items.label` string 160 ; `payments` sans `updated_at`.
  - `Sale` : `BelongsToShop` ; casts enums et dates ; `customer()`, `seller()`, `items()`, `payments()`, `validator()`, `discountAuthor()` ; `discountCap(): int` (plafond du `subtotal`) ; `netPaid(): int` (encaissements − remboursements) ; `displayNumber(): string` (`number` ou « Vente en attente n° {id} ») ; `warrantyEndsAt(): ?Carbon` (null si 0 jour ou pas payée).
  - `SaleItem` : `item()` morphTo, `isDevice(): bool`, cast `previous_status` → `DeviceStatus`, `margin(): int` (`line_total − unit_cost × quantity`).
  - `Payment` : `BelongsToShop` ; `updating`/`deleting` lèvent une `LogicException` (comme `StockMovement`).
  - `DiscountSplit::split(array $lineTotals, int $discount): array` — clés conservées ; part de chaque ligne = `intdiv($total × $discount, $sum)` ; le reste ajouté à la ligne au plus gros total (première en cas d'égalité) ; tableau de zéros si `$discount` = 0.
- [ ] **Step 1: Tests**
  - `DiscountSplitTest` : `[250000, 6000]` avec 10 000 → `[9766, 234]` (somme 10 000) ; `[100, 100, 100]` avec 100 → `[34, 33, 33]` ; remise 0 → zéros ; une ligne → toute la remise.
  - `test_un_vendeur_de_a_ne_lit_ni_les_ventes_ni_les_paiements_de_b` : `Sale::find` et `Payment::count()` sous le vendeur A ne voient rien de B ; patron vue toutes voit tout.
  - `test_un_paiement_ne_se_modifie_ni_ne_se_supprime`.
  - `test_un_appareil_reserve_n_est_pas_vendable_ni_transferable` : `isSellable()` false ; `SendTransfer` refuse (statut hors `SENDABLE`).
- [ ] **Step 2: Run** `php artisan test --filter="SaleScopingTest|DiscountSplitTest"` — Expected: FAIL.
- [ ] **Step 3: Implement** migrations (index du design, FK, `idempotency_key` unique, `number` unique nullable), enums, modèles, factory, morph map.
- [ ] **Step 4: Run** le filtre puis toute la suite — Expected: PASS.
- [ ] **Step 5: Commit** `Étape 4 : tables des ventes et statut réservé`.

### Task 3: Enregistrer une vente (RecordSale)

**Files:**
- Create: `app/Actions/Sales/RecordSale.php`, `app/Actions/Sales/Concerns/WritesSaleStock.php`
- Test: `tests/Feature/RecordSaleTest.php`, `tests/Feature/Concerns/BuildsSales.php` (deux boutiques A/B, patron, gérant et vendeur par boutique, helpers `deviceIn`, `productIn` cohérents avec leurs mouvements, `sell(array $overrides, ?User $actor): Sale`)

**Interfaces:**
- Consumes: Task 1 (`Customer`), Task 2 (modèles, enums, `DiscountSplit`).
- Produces:
  - `RecordSale::handle(User $actor, array $data): Sale` avec `$data = ['shop_id' => int, 'idempotency_key' => string, 'customer_id' => ?int, 'warranty_days' => int, 'discount' => int, 'imeis' => list<string>, 'accessories' => list<array{product_id: int, quantity: int}>, 'payments' => list<array{method: string, network: ?string, reference: ?string, amount: int}>]`.
  - `RecordSale::allowed(User $actor, int $shopId): bool` — patron, ou `shop_id` égal et `ventes.vendre`.
  - `WritesSaleStock` (trait) : `takeOut(User $actor, Sale $sale, SaleItem $item, DeviceStatus $deviceStatus, string $reason): void` (appareil → statut donné ; accessoire → quantité retirée ; mouvement `vente` −q, `unit_cost`, document = vente) ; `putBack(User $actor, Sale $sale, string $reason): void` (appareils → `previous_status`, accessoires remis, mouvement `annulation` +q) ; `checkPayments(int $total, array $parts): array` (normalise, lève `StockRuleViolation` sur `payments` ou `payments.{i}.reference`) ; `writePayments(User $actor, Sale $sale, array $parts, PaymentKind $kind): void` ; `assignNumber(Sale $sale): void` (verrou sur la boutique, `{receipt_prefix}-V%05d`, séquence = ventes numérotées de la boutique + 1) ; `logSale(User $actor, Sale $sale, string $description, array $properties = []): void` (log `vente`, `shop_id` de la vente).
- [ ] **Step 1: Tests** (boutique A ; appareil prix 250 000, coût 200 000 ; accessoire 10 en stock, prix 3 000, coût moyen 1 500 ; plafond 5 %)
  - `test_vente_payee_sort_le_stock` : 1 appareil + 2 accessoires, 0 remise, espèces 256 000 → statut `payee`, `number` `ABG-V00001`, appareil `vendu`, accessoire 8, deux mouvements `vente` avec document = vente, un paiement `encaissement` 256 000.
  - `test_prix_et_cout_copies_sur_la_ligne` : `unit_price` 250 000, `unit_cost` 200 000 (acquisition + réparation) ; puis `SetDevicePrice` sur un autre appareil du même modèle : la ligne ne change pas.
  - `test_remise_sous_le_plafond_repartie` : remise 10 000 sur 256 000 → `payee`, `discount_share` 9 766 / 234, `total` 246 000, journal `vente` « Remise accordée » avec montant et auteur.
  - `test_remise_au_dessus_du_plafond_met_en_attente` : remise 20 000 → `en_attente`, `number` null, appareil `reserve` avec `previous_status` sur la ligne, accessoire déjà sorti, mouvements `vente` écrits, aucun paiement.
  - `test_auteur_avec_droit_de_valider_valide_d_office` : gérant A, remise 20 000 → `payee`, `validated_by` = gérant.
  - `test_remise_sans_droit_refusee` : vendeur sans `remises.accorder` → erreur sur `discount`.
  - `test_imei_vendu_une_seule_fois` ; `test_imei_saisi_deux_fois_refuse` ; `test_appareil_reserve_en_transit_perdu_refuse` (message avec le statut) ; `test_imei_d_une_autre_boutique_refuse_sans_la_nommer` ; `test_appareil_neuf_sans_prix_refuse` (« prix à enregistrer par le patron ») ; `test_accessoire_sans_prix_ou_quantite_insuffisante_refuse`.
  - `test_client_obligatoire_avec_un_appareil` ; `test_accessoires_seuls_sans_client` ; `test_client_archive_refuse`.
  - `test_paiement_different_du_total_refuse` ; `test_mobile_money_sans_reference_ou_reseau_refuse` ; `test_paiement_en_deux_parts` (espèces 200 000 + Wave 56 000 → deux paiements) ; `test_total_nul_sans_paiement_accepte` (remise 100 % par le gérant).
  - `test_jeton_deja_utilise_renvoie_la_meme_vente` : deux appels → une vente, accessoire 8, un paiement.
  - `test_numeros_par_boutique` : A → `ABG-V00001`, `ABG-V00002` ; B → `BBB-V00001` ; une vente en attente ne consomme pas de numéro.
  - `test_vente_possible_pendant_un_inventaire_ouvert`.
  - `test_quantite_egale_somme_des_mouvements`.
- [ ] **Step 2: Run** `php artisan test --filter=RecordSaleTest` — Expected: FAIL.
- [ ] **Step 3: Implement** : contrôles hors transaction (droits, panier non vide, IMEI normalisés par `Imei`, doublons) puis transaction : appareils par `Device::withoutGlobalScope('shop')->where('shop_id', …)->where('imei', …)->lockForUpdate()`, lignes d'accessoires `lockForUpdate`, client actif, remise (`remises.accorder` si > 0, ≤ subtotal), lignes créées puis `DiscountSplit`, branche payée / en attente ; jeton géré comme `SendTransfer` (lecture préalable + rattrapage `QueryException`). Le patron en vue toutes passe `shop_id` explicite.
- [ ] **Step 4: Run** le filtre puis toute la suite — Expected: PASS.
- [ ] **Step 5: Commit** `Étape 4 : enregistrement d'une vente`.

### Task 4: Vente en attente : valider, refuser, changer la remise, encaisser, abandonner

**Files:**
- Create: `app/Actions/Sales/{ReviewDiscount,ChangeDiscount,CollectSale,AbandonSale}.php`
- Test: `tests/Feature/PendingSaleTest.php`

**Interfaces:**
- Consumes: Task 3 (`WritesSaleStock`, vente `en_attente`).
- Produces:
  - `ReviewDiscount::handle(User $actor, Sale $sale, bool $accept, ?string $note): Sale` ; `allowed(User, Sale)` : `remises.valider` et (patron ou `shop_id` égal), statut `en_attente`.
  - `ChangeDiscount::handle(User $actor, Sale $sale, int $discount): Sale` ; `allowed` : `ventes.vendre`, même boutique, statut `en_attente` ou `refusee` ; remet `validated_by/at` et `refused_*` à null ; ≤ plafond (ou auteur avec `remises.valider`) → `a_encaisser`, sinon `en_attente` ; répartition recalculée ; journal avec avant/après.
  - `CollectSale::handle(User $actor, Sale $sale, array $payments): Sale` ; `allowed` : `ventes.vendre`, même boutique, statut `a_encaisser` ; statut déjà `payee` → renvoie la vente sans rien écrire.
  - `AbandonSale::handle(User $actor, Sale $sale): Sale` ; `allowed` : `ventes.vendre`, même boutique, `isOpen()`.
- [ ] **Step 1: Tests** (vente en attente du vendeur A, remise 20 000 sur 256 000)
  - `test_le_gerant_de_la_boutique_accepte` : `a_encaisser`, `validated_by` ; journal « Remise validée ».
  - `test_le_patron_accepte_a_distance`.
  - `test_refus_avec_note` : `refusee`, `refusal_note` ; stock inchangé.
  - `test_ni_le_vendeur_ni_le_gerant_d_une_autre_boutique_ne_valident` : `allowed` false, action → `AuthorizationException`.
  - `test_changer_la_remise_sous_le_plafond_rend_encaissable` ; `test_changer_la_remise_au_dessus_repasse_en_attente`.
  - `test_encaisser_apres_validation` : `payee`, `number` attribué, appareil `vendu`, paiements écrits, **aucun nouveau mouvement de stock**.
  - `test_encaisser_avant_validation_refuse` ; `test_encaisser_deux_fois_est_sans_effet` (un seul jeu de paiements).
  - `test_abandon_remet_le_stock_et_le_statut_precedent` : appareil revenu à `pret_a_vendre` (statut d'avant), accessoire 10, mouvements `annulation` motif « Vente abandonnée », statut `abandonnee`.
  - `test_une_vente_abandonnee_ne_se_valide_ni_ne_s_encaisse`.
  - `test_changement_de_prix_pendant_l_attente_sans_effet` : `SetDevicePrice` pendant l'attente → `total` et ligne inchangés à l'encaissement.
  - `test_quantite_egale_somme_des_mouvements`.
- [ ] **Step 2: Run** `php artisan test --filter=PendingSaleTest` — Expected: FAIL.
- [ ] **Step 3: Implement** (transaction, `lockForUpdate` sur la vente puis ses appareils et lignes d'accessoires).
- [ ] **Step 4: Run** le filtre puis toute la suite — Expected: PASS.
- [ ] **Step 5: Commit** `Étape 4 : ventes en attente de validation`.

### Task 5: Annuler une vente

**Files:**
- Create: `app/Actions/Sales/CancelSale.php`
- Test: `tests/Feature/CancelSaleTest.php`

**Interfaces:**
- Consumes: Task 3.
- Produces: `CancelSale::handle(User $actor, Sale $sale, string $reason): Sale` ; `allowed(User, Sale)` : `ventes.annuler` et (patron ou même boutique), statut `payee`. Un `remboursement` par `encaissement` d'origine (même `method`, `network`, `reference`, `amount`).
- [ ] **Step 1: Tests**
  - `test_le_patron_annule_avec_motif` : appareil revenu à son `previous_status`, accessoire remis, mouvements `annulation` avec le motif, remboursements miroirs (espèces 200 000 + Wave 56 000), `netPaid()` 0, statut `annulee`, journal « Vente annulée » avec motif et montant.
  - `test_motif_obligatoire` (vide ou espaces → erreur sur `reason`).
  - `test_le_gerant_sans_droit_ne_peut_pas_annuler` ; `test_un_gerant_avec_le_droit_annule_dans_sa_boutique_seulement`.
  - `test_annuler_deux_fois_refuse` ; `test_une_vente_en_attente_ne_s_annule_pas` (elle s'abandonne).
  - `test_quantite_egale_somme_des_mouvements`.
- [ ] **Step 2: Run** `php artisan test --filter=CancelSaleTest` — Expected: FAIL.
- [ ] **Step 3: Implement** avec `putBack` et `writePayments(..., PaymentKind::Remboursement)`.
- [ ] **Step 4: Run** le filtre puis toute la suite — Expected: PASS.
- [ ] **Step 5: Commit** `Étape 4 : annulation d'une vente`.

### Task 6: Inventaire juste malgré les ventes pendant le comptage

**Files:**
- Create: migration `add_movement_marks_to_inventories` (`inventories.opened_movement_id` nullable, `inventory_counts.movement_mark` nullable, `inventory_lines.moved` integer défaut 0)
- Modify: `app/Actions/Stock/OpenInventory.php`, `RecordInventoryCount.php`, `ReviewInventory.php`, `ValidateInventory.php` ; vues de revue et de résultat d'inventaire (`resources/views/inventories/review.blade.php`, `show.blade.php`)
- Test: `tests/Feature/InventoryDuringSalesTest.php`

**Interfaces:**
- Consumes: Tasks 3–5 (ventes, abandons, annulations).
- Produces:
  - `OpenInventory` enregistre `opened_movement_id = StockMovement::withoutGlobalScopes()->max('id') ?? 0`.
  - `RecordInventoryCount::handle` met `movement_mark` au max courant seulement si `counted_quantity` change (ou à la création).
  - `ReviewInventory::handle` : chaque ligne gagne `moved: int`. Accessoire compté avec `movement_mark` non null : `moved` = somme des `quantity` des mouvements de cette ligne de stock d'id > `movement_mark` ; `difference = counted + moved − quantity`. Appareil attendu non lu ayant un mouvement dans la boutique d'id > `opened_movement_id` → outcome `non_verifie` (sans effet). IMEI lu d'un appareil de la boutique au statut `reserve` ou `vendu` → outcome `sorti`, `label` « Vendu ou réservé : {displayNumber de la vente} ». Outcomes : `ok|perdu|retrouve|ajuste|inconnu|non_verifie|sorti`.
  - `ValidateInventory` : `adjustAccessory` recalcule sous verrou `difference = counted + moved − quantity` (moved recalculé sous verrou) et pose `quantity = quantity + difference` ; `moved` figé dans `inventory_lines`.
- [ ] **Step 1: Tests**
  - `test_compter_10_vendre_2_valider_donne_8` : aucun mouvement `ajustement`, quantité 8.
  - `test_vente_en_attente_puis_abandon_apres_comptage` : compté 8 (2 réservés hors stock), abandon → stock 10, `moved` +2, écart 0.
  - `test_vente_apres_comptage_puis_annulation` : écart 0.
  - `test_recompter_apres_une_vente_remet_le_repere` : compté 10, vente de 2, recompté 8 → `moved` 0, écart 0.
  - `test_changer_le_motif_ne_bouge_pas_le_repere`.
  - `test_appareil_reserve_au_comptage_puis_abandonne_non_lu_est_non_verifie` : statut inchangé (`en_stock`), pas de mouvement `perte`.
  - `test_imei_lu_puis_vendu_est_sorti` ; `test_appareil_non_lu_sans_mouvement_reste_perdu` (comportement de l'étape 3 conservé).
  - `test_inventaire_ouvert_avant_la_mise_a_jour_sans_repere` : `movement_mark` null → calcul de l'étape 3.
  - `test_quantite_egale_somme_des_mouvements`.
- [ ] **Step 2: Run** `php artisan test --filter=InventoryDuringSalesTest` — Expected: FAIL.
- [ ] **Step 3: Implement** ; revue : colonnes « Compté », « Vendu / rendu depuis », « Attendu », libellés des outcomes `non_verifie` (« A bougé pendant l'inventaire, non vérifié ») et `sorti`.
- [ ] **Step 4: Run** le filtre, `InventoryTest`, `InventoryScreenTest`, puis toute la suite — Expected: PASS.
- [ ] **Step 5: Commit** `Étape 4 : inventaire juste malgré les ventes pendant le comptage`.

### Task 7: Écrans des ventes, accueil, menu

**Files:**
- Create: `app/Http/Controllers/SaleController.php`, `app/Http/Controllers/SaleWorkflowController.php` (valider, remise, encaisser, abandonner, annuler), `app/Http/Requests/SaleRequest.php`, `app/Http/Requests/PaymentPartsRequest.php` (règles partagées), vues `resources/views/sales/{create,index,show}.blade.php`, `resources/js/sale-cart.js` (composant Alpine)
- Modify: `routes/web.php`, `app/Support/Navigation.php`, `app/Http/Controllers/DashboardController.php` et sa vue, `resources/views/customers/show.blade.php` (achats), `resources/js/app.js`
- Test: `tests/Feature/SaleScreenTest.php`

**Interfaces:**
- Consumes: Tasks 1–5.
- Produces: routes (middleware `can:ventes.vendre`) : `ventes.create` `GET /ventes/nouvelle`, `ventes.store` `POST /ventes`, `ventes.lookup` `GET /ventes/articles?q=` → JSON `list<{type: 'device'|'product', id, label, imei: ?string, sale_price, quantity: ?int}>` (vendables de la boutique, 15 chiffres → IMEI exact ; jamais de coût), `ventes.index` `GET /ventes?onglet=jour|attente|toutes&statut=&du=&au=`, `ventes.show`, `ventes.review` `POST /ventes/{sale}/validation` (`decision=accepter|refuser`, `note`), `ventes.discount` `PATCH /ventes/{sale}/remise`, `ventes.collect` `POST /ventes/{sale}/encaissement`, `ventes.abandon` `PATCH /ventes/{sale}/abandon`, `ventes.cancel` `PATCH /ventes/{sale}/annulation` (`reason`). Chaque route vérifie l'`allowed()` de son action (403 sinon). Menu : « Vendre » (`ventes.create`, icône existante, placé juste après Accueil), « Ventes » (`ventes.index`, `active` `ventes.index|ventes.show`), « Clients » après « Stock ».
- [ ] **Step 1: Tests**
  - `test_vente_complete_depuis_l_ecran` : POST valide → redirection vers la fiche, flash « Vente enregistrée », boutons Ticket et PDF visibles.
  - `test_vente_hors_plafond_depuis_l_ecran` : flash « Vente envoyée pour validation » ; accueil du gérant A : « Ventes à valider 1 » ; accueil du gérant B : rien ; accueil du vendeur après acceptation : « Ventes à encaisser 1 ».
  - `test_boutons_selon_le_statut_et_les_droits` : gérant sur `en_attente` (Accepter, Refuser) ; vendeur sur `refusee` (Changer la remise, Abandonner) ; vendeur sur `a_encaisser` (Encaisser) ; patron sur `payee` (Annuler) ; vendeur sur `payee` (pas d'Annuler).
  - `test_montants_invalides_refuses` : `discount` −1, `1.5`, vide ; part de paiement 0 ; quantité 0 → erreurs sur ces champs.
  - `test_le_patron_en_vue_toutes_choisit_la_boutique` : GET `/ventes/nouvelle` sans boutique consultée → invite à choisir la boutique, pas de formulaire.
  - `test_bandeau_inventaire_en_cours` : inventaire ouvert dans A → « Un inventaire est en cours : la vente sera prise en compte à la validation. »
  - `test_recherche_d_articles` : `q` = IMEI → l'appareil ; `q=coque` → la ligne d'accessoire ; appareil réservé ou de B absent.
  - `test_aucun_cout_sans_marges` : JSON de recherche sans clé de coût ; fiche vente du vendeur sans « 200 000 » ; patron voit coût et bénéfice par ligne.
  - `test_onglets_de_la_liste` : « Aujourd'hui » (payées du jour), « En attente » (en attente, refusées, à encaisser), pagination 25 ; vendeur B ne voit pas les ventes de A.
  - `test_fiche_client_montre_les_achats_de_sa_boutique_seulement`.
- [ ] **Step 2: Run** `php artisan test --filter=SaleScreenTest` — Expected: FAIL.
- [ ] **Step 3: Implement** : écran mobile en Alpine (`sale-cart.js`) : champ unique avec recherche (débounce), panier, client (recherche + création en JSON via `clients.store`), garantie (défaut 0), remise (montant, pourcentage et mention « au-dessus du plafond : validation nécessaire » calculés côté client avec le plafond passé à la vue), parts de paiement (« Ajouter un moyen » ; réseau et référence affichés pour le mobile money), bouton « Encaisser » ou « Envoyer pour validation » ; panier, client et jeton UUID dans `localStorage` sous la clé `nonke.vente.{shop_id}`, effacés après succès (paramètre de session flash lu par la page suivante). Champ remise masqué sans `remises.accorder`.
- [ ] **Step 4: Run** le filtre puis toute la suite ; `npm run build` — Expected: PASS, build OK.
- [ ] **Step 5: Commit** `Étape 4 : écrans des ventes`.

### Task 8: Reçus ticket 58 mm et PDF A5

**Files:**
- Create: `app/Http/Controllers/ReceiptController.php`, vues `resources/views/receipts/{ticket,a5,_body}.blade.php`
- Modify: `composer.json` (`php /c/laragon/bin/composer/composer.phar require barryvdh/laravel-dompdf`), `routes/web.php`, `resources/views/sales/show.blade.php`
- Test: `tests/Feature/ReceiptTest.php`

**Interfaces:**
- Consumes: Task 7 (fiche vente).
- Produces: `ventes.ticket` `GET /ventes/{sale}/ticket` (HTML, `@page { size: 58mm auto; margin: 0 }`, `window.print()` au chargement) ; `ventes.pdf` `GET /ventes/{sale}/pdf` (dompdf, papier `a5` portrait, `inline`, nom `recu-{number}.pdf`). 404 pour une vente sans `number` (non encaissée). Contenu commun dans `_body` (section « Reçus » du design), couleur primaire `#1D4ED8` en dur dans le CSS du PDF (dompdf ne lit pas Tailwind).
- [ ] **Step 1: Tests**
  - `test_ticket_contient_les_donnees_de_la_boutique_et_de_la_vente` : nom, adresse, numéros de la boutique (données de la fabrique), numéro `ABG-V00001`, IMEI, remise, total, « Wave · réf … », client.
  - `test_garantie_et_date_de_fin` : 90 jours, payée le 19/12/2026 → « Garantie : 90 jours, jusqu'au 19/03/2027 » ; 0 → « Sans garantie ».
  - `test_pdf_a5_se_genere` : 200, `Content-Type` `application/pdf`.
  - `test_recu_d_une_vente_annulee_porte_la_mention` : « ANNULÉE » et le motif.
  - `test_pas_de_recu_avant_encaissement` : vente en attente → 404.
  - `test_le_recu_ne_montre_aucun_cout` : même pour le patron, pas de « 200 000 ».
  - `test_vendeur_b_ne_lit_pas_le_recu_de_a` : 404.
- [ ] **Step 2: Run** `php artisan test --filter=ReceiptTest` — Expected: FAIL.
- [ ] **Step 3: Implement** ; boutons « Ticket » et « PDF A5 » sur la fiche d'une vente encaissée ou annulée, et lien vers le ticket après une vente.
- [ ] **Step 4: Run** le filtre puis toute la suite — Expected: PASS.
- [ ] **Step 5: Commit** `Étape 4 : reçus ticket et PDF A5`.

### Task 9: Historique, journal, stock, données d'essai, documentation

**Files:**
- Modify: `app/Support/StockHistory.php`, `app/Support/ActivityPresenter.php`, `app/Http/Controllers/StockController.php` et la vue liste (filtre « Réservé »), vue fiche appareil, `database/seeders/DemoSeeder.php`, `CLAUDE.md`
- Test: `tests/Feature/SaleHistoryTest.php`

**Interfaces:**
- Consumes: tout ce qui précède.
- [ ] **Step 1: Tests**
  - `test_fin_d_etape_une_vente_complete_imprimee_stock_a_jour` (scénario SPEC) : vendeur A vend un appareil et 2 accessoires avec remise sous le plafond, payés en deux parts → ticket 200 avec le bon total ; appareil `vendu`, accessoire −2 ; fiche appareil : mouvement « Vente » avec lien vers la vente.
  - `test_historique_appareil_reserve_puis_abandonne` : « Vente » puis « Annulation de vente » (motif « Vente abandonnée »), liens vers la vente ; statut « Réservé » affiché avec lien pendant l'attente.
  - `test_filtre_reserve_du_stock` : `/stock?statut=reserve` liste l'appareil réservé ; la liste par défaut ne le montre pas.
  - `test_journal_affiche_les_ventes` : `ActivityPresenter` rend « Remise accordée », « Remise validée », « Remise refusée », « Vente abandonnée », « Vente annulée » (avec motif) et les fiches clients (log `client`).
  - `test_demo_seeder_cree_des_ventes` : après `DemoSeeder`, des ventes payées dans chaque boutique, une vente `en_attente`, une vente `annulee`, quelques clients ; quantités = somme des mouvements.
- [ ] **Step 2: Run** `php artisan test --filter=SaleHistoryTest` — Expected: FAIL.
- [ ] **Step 3: Implement** : `StockHistory` reconnaît le document `Sale` (`displayNumber`, URL `ventes.show`) ; `ActivityPresenter` pour les logs `vente` et `client` ; `DemoSeeder` (ventes via les actions, pas d'écriture directe) ; section « How stage 4 implemented customers and cash sales » dans `CLAUDE.md` (statut `reserve`, actions `app/Actions/Sales`, `payments` en ajout seul, numérotation à l'encaissement, repères d'inventaire, dompdf) et mise à jour de la commande DemoSeeder.
- [ ] **Step 4: Run** toute la suite, `php vendor/bin/pint`, `npm run build`, puis `php artisan migrate:fresh --seed && php artisan db:seed --class=DemoSeeder` — Expected: tout PASS, seed sans erreur.
- [ ] **Step 5: Commit** `Étape 4 : historique, journal, données d'essai et documentation`.
