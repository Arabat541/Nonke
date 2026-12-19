# Étape 3 — Transferts de stock et inventaire : plan d'implémentation

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Transferts d'appareils et d'accessoires entre boutiques (envoi, transit, réception, annulation, écarts réglés par le patron, alerte), statut « perdu », inventaire par boutique validé par le gérant.

**Architecture:** Nouvelles tables `stock_transfers` (deux boutiques, portée globale dédiée « envoi ou réception »), `stock_transfer_items`, `stock_transfer_extras`, `inventories` (`BelongsToShop`), `inventory_scans`, `inventory_counts`, `inventory_lines`. Toute écriture de stock passe par des actions `App\Actions\Stock\*` (transaction, `lockForUpdate`, un mouvement par changement), comme à l'étape 2. Les appareils restent dans la boutique d'envoi jusqu'à la réception (`moveToShop`).

**Tech Stack:** Laravel 13, PHP 8.3, MySQL 8.4, Blade + Alpine 3 + Tailwind 4, spatie/laravel-permission 8, spatie/laravel-activitylog 4.12.

**Spec:** [docs/superpowers/specs/2026-12-19-etape-3-transferts-inventaire-design.md](../specs/2026-12-19-etape-3-transferts-inventaire-design.md) (et SPEC.md)

## Global Constraints

- Montants : entiers FCFA ; coût moyen pondéré arrondi au franc (`round`).
- Un transfert ne modifie jamais `sale_price`, `acquisition_cost` ni `repair_cost` d'un appareil.
- Quantité d'un accessoire = somme de ses mouvements, toujours ; `quantity` ≥ 0.
- Ne jamais écrire un modèle `BelongsToShop` avec `saveQuietly`, `createQuietly`, `insert`, `upsert` ou `update(['shop_id'=>…])` en query builder ; changer la boutique d'un appareil par `$device->moveToShop($id)->save()`.
- Lectures d'appareils d'une autre boutique : `Device::withoutGlobalScope('shop')`, seulement via les lignes d'un transfert ; jamais dire à un gérant/vendeur où se trouve un IMEI.
- Coûts affichés seulement avec `marges.voir` (y compris dans les transferts, l'inventaire et l'historique).
- Règles refusées : `throw new StockRuleViolation(['champ' => 'message'])`, transformées en erreurs de validation par les contrôleurs.
- Délai d'alerte : `app(Settings::class)->get('transfert_alerte_heures')` (24 par défaut, déjà dans les réglages).
- Interface en français, mobile d'abord (composants `x-field`, `x-number-field`, `x-page-header`, `x-icon`, classes `btn-*`), URLs en français, pagination 25.
- Tests sur MySQL `nonke_test` : `source .superpowers/env.sh && php artisan test` ; format : `php vendor/bin/pint`.
- Commits terminés par `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.

## Review Focus

1. Double tap sur « Envoyer » ou « Confirmer la réception » : un seul transfert créé (jeton) et une réception refusée si le statut n'est plus `en_transit` (tests Task 3 `test_jeton_deja_utilise_renvoie_le_meme_transfert`, Task 4 `test_une_reception_deja_faite_est_refusee`).
2. Un gérant envoie à la main l'id d'un appareil ou d'une ligne d'accessoire d'une autre boutique dans le formulaire d'envoi ou de réception : refusé sans révéler la boutique (Task 3 `test_imei_d_une_autre_boutique_est_refuse_sans_la_nommer`, Task 4 `test_le_gerant_de_l_envoi_ne_peut_pas_recevoir`).
3. Quantité reçue négative, non entière ou vide : refusée par la validation du contrôleur (Task 6 `test_quantite_recue_invalide_est_refusee`).
4. Le gérant destinataire ou la page transfert fuit le coût (`unit_cost`, coût moyen) dans le HTML : `assertDontSee` (Task 6 `test_aucun_cout_dans_la_fiche_transfert_sans_marges`).
5. IMEI tapé avec espaces au comptage ou à l'envoi : normalisé par `Imei` avant recherche ; doublon de scan ignoré (Task 3, Task 7 `test_scan_en_double_est_ignore`).

---

### Task 1: Statut « perdu », nouveaux mouvements, appareil retrouvé

**Files:**
- Modify: `app/Enums/DeviceStatus.php`, `app/Enums/MovementType.php`, `app/Actions/Stock/CorrectDevice.php`, `app/Http/Controllers/DeviceController.php`, `app/Http/Controllers/StockController.php`, `resources/views/devices/show.blade.php` (nom réel de la vue fiche appareil), vue liste stock, `routes/web.php`
- Create: `app/Actions/Stock/MarkDeviceFound.php`
- Test: `tests/Feature/LostDeviceTest.php`

**Interfaces:**
- Produces: `DeviceStatus::Perdu` (`'perdu'`, label « Perdu », hors `sellable()`) ; `MovementType::TransfertRetour` (`'transfert_retour'`, « Retour de transfert »), `MovementType::Perte` (`'perte'`, « Perte ») ; `MarkDeviceFound::handle(User $actor, Device $device, string $reason): void` ; route `PATCH /appareils/{device}/retrouve` → `appareils.retrouve` (patron).

- [ ] **Step 1: Tests**
  - `test_un_appareil_perdu_n_est_pas_vendable` : statut `perdu` + prix → `isSellable()` false.
  - `test_le_patron_retrouve_un_appareil_perdu` : PATCH avec `reason` « Retrouvé en réserve » → statut `en_stock`, un mouvement `ajustement` de quantité 0 avec ce motif, une ligne de journal nom `stock`.
  - `test_le_gerant_ne_peut_pas_marquer_retrouve` : 403.
  - `test_retrouve_refuse_si_pas_perdu` et `test_motif_obligatoire` : erreur de validation sur `reason`.
  - `test_correction_refusee_pour_un_appareil_en_transit` : `CorrectDevice` refuse (même voie que « vendu »).
  - `test_filtre_perdu_du_stock` : GET `/stock?statut=perdu` (nom réel du paramètre) liste l'appareil perdu ; la liste par défaut ne le montre pas.
- [ ] **Step 2: Run** `php artisan test --filter=LostDeviceTest` — Expected: FAIL.
- [ ] **Step 3: Implement** enums, action (transaction, `lockForUpdate`, journal `stock` avec ancien/nouveau statut et motif), bouton « Appareil retrouvé » sur la fiche (patron, statut perdu, champ motif), filtre et exclusion par défaut dans le stock.
- [ ] **Step 4: Run** le filtre puis toute la suite — Expected: PASS.
- [ ] **Step 5: Commit** `Étape 3 : statut perdu et appareil retrouvé`.

### Task 2: Données des transferts et de l'inventaire, visibilité

**Files:**
- Create: migrations `create_stock_transfers_table`, `create_stock_transfer_items_table`, `create_stock_transfer_extras_table`, `create_inventories_table`, `create_inventory_scans_table`, `create_inventory_counts_table`, `create_inventory_lines_table` ; `app/Enums/TransferStatus.php`, `app/Enums/InventoryStatus.php` ; modèles `StockTransfer`, `StockTransferItem`, `StockTransferExtra`, `Inventory`, `InventoryScan`, `InventoryCount`, `InventoryLine` ; factories `StockTransferFactory`, `InventoryFactory`
- Modify: `app/Providers/AppServiceProvider.php` (morph map)
- Test: `tests/Feature/TransferScopingTest.php`

**Interfaces:**
- Produces:
  - Colonnes selon le design, sauf `inventory_counts` : `inventory_id`, `accessory_id` (pas `product_id`, pour compter un accessoire absent de la boutique), `counted_quantity`, `reason` nullable ; unique (`inventory_id`, `accessory_id`).
  - `TransferStatus` : `EnTransit='en_transit'` « En transit », `ARegler='a_regler'` « À régler », `Recu='recu'` « Reçu », `Regle='regle'` « Réglé », `Annule='annule'` « Annulé ».
  - `InventoryStatus` : `Ouvert='ouvert'`, `Valide='valide'`, `Annule='annule'`.
  - `StockTransfer` : portée globale `'shop'` = `where(fn ($q) => $q->where('from_shop_id', $id)->orWhere('to_shop_id', $id))` quand `ShopContext::shopId()` n'est pas null ; relations `fromShop()`, `toShop()`, `items()`, `extras()`, `sender()`, `receiver()` ; `isAlert(): bool` (statut `en_transit` et `sent_at <= now()->subHours(transfert_alerte_heures)`) ; scope `alert(Builder)` équivalent en SQL.
  - `StockTransferItem::item()` morphTo, `isDevice(): bool`, casts `previous_status` → `DeviceStatus`.
  - `Inventory` : `BelongsToShop` ; `scans()`, `counts()`, `lines()`.
  - Morph map : `'transfer' => StockTransfer::class`, `'inventory' => Inventory::class`.
- [ ] **Step 1: Tests**
  - `test_le_gerant_voit_les_transferts_envoyes_et_recus_de_sa_boutique` : transferts A→B et C→A visibles pour le gérant A ; B→C invisible (`StockTransfer::find` null).
  - `test_le_patron_voit_tout_ou_la_boutique_consultee` : vue toutes = 3 ; boutique B sélectionnée = A→B et B→C.
  - `test_alerte_apres_le_delai_regle` : `sent_at` il y a 25 h → `isAlert()` true et présent dans `StockTransfer::alert()` ; 23 h → false ; réglage passé à 48 → 25 h false ; statut `recu` → false.
  - `test_un_inventaire_est_propre_a_sa_boutique` : gérant B ne lit pas l'inventaire de A.
- [ ] **Step 2: Run** `php artisan test --filter=TransferScopingTest` — Expected: FAIL.
- [ ] **Step 3: Implement** migrations (index du design, FK), enums, modèles, factories, morph map.
- [ ] **Step 4: Run** le filtre puis toute la suite — Expected: PASS.
- [ ] **Step 5: Commit** `Étape 3 : tables des transferts et de l'inventaire`.

### Task 3: Envoyer et annuler un transfert

**Files:**
- Create: `app/Actions/Stock/SendTransfer.php`, `app/Actions/Stock/CancelTransfer.php`, `app/Support/InventoryGuard.php`
- Modify: `app/Actions/Stock/RecordPurchase.php` (garde inventaire)
- Test: `tests/Feature/SendTransferTest.php`

**Interfaces:**
- Consumes: Task 1 (`MovementType::TransfertRetour`), Task 2 (modèles, statuts).
- Produces:
  - `InventoryGuard::ensureNoOpenInventory(int ...$shopIds): void` → `StockRuleViolation(['shop' => 'Un inventaire est en cours dans la boutique X.'])` (nom de la boutique : seulement si c'est celle de l'utilisateur ou si patron ; sinon « dans la boutique de destination »).
  - `SendTransfer::handle(User $actor, array $data): StockTransfer` avec `$data = ['from_shop_id' => int, 'to_shop_id' => int, 'idempotency_key' => string, 'note' => ?string, 'imeis' => list<string>, 'accessories' => list<array{product_id: int, quantity: int}>]`.
  - `CancelTransfer::handle(User $actor, StockTransfer $transfer, ?string $reason): void`.
  - Numéro : `{receipt_prefix}-T{0001}` par boutique d'envoi, calculé sous `Shop::lockForUpdate()` de la boutique d'envoi.
- [ ] **Step 1: Tests** (A envoie à B ; accessoire de A : quantité 10, coût moyen 1 500)
  - `test_envoi_passe_les_appareils_en_transit` : statut `en_transit`, `previous_status` gardé sur la ligne, `shop_id` toujours A, mouvement `transfert_sortie` −1 dans A avec `document` = transfert, `isSellable()` false, prix inchangé.
  - `test_envoi_retire_la_quantite_d_accessoire` : 3 envoyés → quantité 7, mouvement −3, `unit_cost` 1500 sur le mouvement et la ligne.
  - `test_jeton_deja_utilise_renvoie_le_meme_transfert` : deux appels → un seul transfert, quantité 7.
  - `test_un_appareil_en_transit_ne_peut_pas_repartir` ; `test_un_appareil_vendu_ou_perdu_est_refuse` : erreur sur `imeis`.
  - `test_imei_d_une_autre_boutique_est_refuse_sans_la_nommer` : gérant A, IMEI de C → message générique « IMEI introuvable dans votre stock », ne contient pas le nom de C.
  - `test_quantite_superieure_au_stock_refusee` ; `test_destination_identique_ou_archivee_refusee` ; `test_transfert_vide_refuse`.
  - `test_refus_si_inventaire_ouvert_a_l_envoi_ou_a_la_destination` ; `test_arrivage_refuse_si_inventaire_ouvert` (RecordPurchase).
  - `test_numero_suit_le_prefixe_de_la_boutique` : `ABG-T0001` puis `ABG-T0002`.
  - `test_annulation_rend_statut_et_quantites` : appareil revient à `previous_status`, mouvement `transfert_retour` +1 ; accessoire revient à 10 ; statut `annule`, `cancelled_by`/`cancelled_at` remplis.
  - `test_annulation_impossible_apres_reception` : statut `recu` → `StockRuleViolation`.
  - `test_journal_envoi_et_annulation` : lignes de journal nom `transfert`, `shop_id` A.
- [ ] **Step 2: Run** `php artisan test --filter=SendTransferTest` — Expected: FAIL.
- [ ] **Step 3: Implement** : IMEI normalisés par `Imei` ; appareils cherchés dans `Device::query()` de la boutique d'envoi (portée normale pour un gérant ; `where('shop_id', from)` explicite pour le patron) ; statuts envoyables `EnStock`, `AReparer`, `PretAVendre` ; tout dans une transaction avec `lockForUpdate` sur appareils et lignes d'accessoires ; jeton géré comme `RecordPurchase` (lecture préalable + rattrapage `QueryException`).
- [ ] **Step 4: Run** le filtre puis toute la suite — Expected: PASS.
- [ ] **Step 5: Commit** `Étape 3 : envoi et annulation d'un transfert`.

### Task 4: Recevoir un transfert

**Files:**
- Create: `app/Actions/Stock/ReceiveTransfer.php`
- Test: `tests/Feature/ReceiveTransferTest.php`

**Interfaces:**
- Consumes: Task 3 (transfert envoyé).
- Produces: `ReceiveTransfer::handle(User $actor, StockTransfer $transfer, array $data): StockTransfer` avec `$data = ['missing_item_ids' => list<int> (lignes appareil non reçues), 'received' => array<int $itemId, int $quantity> (lignes accessoire), 'extra_imeis' => list<string>]`. Statut final `recu` si tout conforme, sinon `a_regler`. Écrit `quantity_received` sur chaque ligne (appareil : 1 ou 0).
- [ ] **Step 1: Tests** (A → B, exécutés en tant que gérant B)
  - `test_l_appareil_change_de_boutique_et_garde_son_prix` : `shop_id` B, statut = `previous_status`, `sale_price`, `acquisition_cost` inchangés, mouvement `transfert_entree` +1 dans B ; statut `recu`.
  - `test_accessoire_recu_complete_la_ligne_existante` : B a 10 à 1 800, reçoit 10 à 1 500 → 20 à 1 650 ; prix de vente de B inchangé.
  - `test_accessoire_recu_cree_la_ligne_avec_le_prix_de_l_envoi` : B n'a pas la ligne → créée, coût 1 500, `sale_price` = celui de A.
  - `test_appareil_manquant_laisse_le_transfert_a_regler` : l'appareil reste `en_transit` dans A ; statut `a_regler`.
  - `test_accessoires_en_trop_entrent_chez_le_destinataire` : envoyés 3, reçus 5 → B +5, statut `a_regler`.
  - `test_imei_en_trop_enregistre_sans_effet_sur_le_stock` : ligne `stock_transfer_extras`, aucun appareil modifié, statut `a_regler`.
  - `test_une_reception_deja_faite_est_refusee` ; `test_un_transfert_annule_ne_se_recoit_pas`.
  - `test_le_gerant_de_l_envoi_ne_peut_pas_recevoir` (action refusée pour un acteur dont la boutique n'est pas la destination ; patron autorisé).
  - `test_refus_si_inventaire_ouvert_a_la_destination`.
  - `test_quantite_egale_somme_des_mouvements` : pour chaque ligne d'accessoire de A et B après envoi + réception.
- [ ] **Step 2: Run** `php artisan test --filter=ReceiveTransferTest` — Expected: FAIL.
- [ ] **Step 3: Implement** : `lockForUpdate` sur le transfert puis les lignes ; appareils lus via `Device::withoutGlobalScope('shop')->whereKey(...)` depuis les lignes ; `moveToShop($to)` avant `save()` ; ligne d'accessoire de B créée en `runAs`/avec `shop_id` B (le gérant B écrit dans sa boutique ; pour le patron, `shop_id` explicite) ; journal `transfert`, `shop_id` B.
- [ ] **Step 4: Run** le filtre puis toute la suite — Expected: PASS.
- [ ] **Step 5: Commit** `Étape 3 : réception d'un transfert`.

### Task 5: Régler un écart (patron)

**Files:**
- Create: `app/Actions/Stock/SettleTransfer.php`
- Test: `tests/Feature/SettleTransferTest.php`

**Interfaces:**
- Consumes: Task 4 (transfert `a_regler`).
- Produces: `SettleTransfer::handle(User $actor, StockTransfer $transfer, array $resolutions, string $note): void` ; `$resolutions = array<int $itemId, 'perdu'|'retour'|'retire_envoi'|'garde'>` ; valeurs permises : ligne appareil manquante → `perdu|retour` ; ligne accessoire reçue < envoyée → `perdu|retour` ; reçue > envoyée → `retire_envoi|garde`. Chaque ligne en écart doit avoir une résolution. Écrit `resolution` sur la ligne, `settled_by`, `settled_at`, `settlement_note`, statut `regle`.
- [ ] **Step 1: Tests**
  - `test_appareil_manquant_declare_perdu` : statut `perdu`, `shop_id` A, mouvement `perte` quantité 0 avec la note en motif.
  - `test_appareil_manquant_rendu_a_l_envoi` : statut = `previous_status`, mouvement `transfert_retour` +1 dans A.
  - `test_accessoires_manquants_perdus_ou_rendus` : perdus → quantité A inchangée, mouvement `perte` 0 (motif contient « 2 pièces ») ; rendus → A +2, `transfert_retour`.
  - `test_accessoires_en_trop_retires_de_l_envoi` : A −2 par `ajustement` ; `garde` → A inchangé ; `retire_envoi` refusé si A n'a plus assez.
  - `test_note_obligatoire` ; `test_resolution_manquante_refusee` ; `test_resolution_inadaptee_refusee` (`garde` sur un appareil).
  - `test_reserve_au_patron` : gérant A ou B → refusé (via la policy, Task 6, et dans l'action : `$actor->isPatron()`).
  - `test_journal_reglement_avec_la_note`.
- [ ] **Step 2: Run** `php artisan test --filter=SettleTransferTest` — Expected: FAIL.
- [ ] **Step 3: Implement** (transaction, verrous, `ShopContext::runAs` non nécessaire : patron).
- [ ] **Step 4: Run** le filtre puis toute la suite — Expected: PASS.
- [ ] **Step 5: Commit** `Étape 3 : règlement des écarts de transfert`.

### Task 6: Écrans des transferts, menu, accueil

**Files:**
- Create: `app/Http/Controllers/StockTransferController.php`, `app/Http/Controllers/TransferReceptionController.php`, `app/Http/Controllers/TransferSettlementController.php`, `app/Policies/StockTransferPolicy.php`, vues `resources/views/transfers/{index,create,show,receive,settle}.blade.php`
- Modify: `routes/web.php`, `app/Support/Navigation.php`, `app/Http/Controllers/DashboardController.php` et sa vue
- Test: `tests/Feature/TransferScreenTest.php`

**Interfaces:**
- Consumes: Tasks 3–5.
- Produces: routes `transferts.index` (`GET /transferts?onglet=recevoir|envoyes|regler|historique`), `transferts.create`, `transferts.store`, `transferts.show`, `transferts.cancel` (`PATCH /transferts/{t}/annuler`), `transferts.reception.create|store` (`/transferts/{t}/reception`), `transferts.reglement.create|store` (`/transferts/{t}/reglement`), `transferts.imei` (`GET /transferts/imei?imei=` → JSON `{model, sale_price}` ou 404 générique, pour vérifier à la saisie). Policy : `send` (`transferts.valider` ; boutique d'envoi = la sienne), `receive` (`transferts.valider` ; destination = la sienne), `cancel` (comme `send`, statut `en_transit`), `settle` (patron, statut `a_regler`). Menu « Transferts » (icône existante proche, `active` = `transferts.*`), visible avec `transferts.valider`.
- [ ] **Step 1: Tests**
  - `test_le_vendeur_n_a_pas_acces` : GET `/transferts` 403 ; pas d'entrée de menu.
  - `test_envoi_depuis_l_ecran` : POST valide → redirection vers la fiche, flash « Transfert envoyé » ; erreurs de règle affichées sur les champs.
  - `test_le_patron_en_vue_toutes_choisit_la_boutique_d_envoi` : champ `from_shop_id` requis.
  - `test_reception_depuis_l_ecran` et `test_quantite_recue_invalide_est_refusee` (−1, « abc », vide → erreurs).
  - `test_boutons_selon_le_role` : fiche vue par gérant A (Annuler), gérant B (Recevoir), patron sur `a_regler` (Régler).
  - `test_aucun_cout_dans_la_fiche_transfert_sans_marges` : `assertDontSee('1 500')` pour gérant B.
  - `test_badge_alerte_et_compteurs_accueil` : transfert envoyé il y a 25 h → « En alerte » dans la liste pour A, B et le patron ; accueil du gérant B : « Transferts à recevoir 1 » ; accueil patron : « en alerte 1 », « à régler » ; gérant C ne voit rien.
  - `test_imei_lookup_ne_revele_pas_une_autre_boutique` : IMEI de C → 404 avec message générique.
- [ ] **Step 2: Run** `php artisan test --filter=TransferScreenTest` — Expected: FAIL.
- [ ] **Step 3: Implement** : formulaire d'envoi en Alpine avec brouillon `localStorage` et jeton (même mécanisme que l'arrivage, jeton gardé avec le brouillon) ; réception : cases cochées par défaut, quantités pré-remplies ; règlement : un choix par ligne en écart + note ; validation des requêtes (`integer|min:0`, `string|max:500`).
- [ ] **Step 4: Run** le filtre puis toute la suite ; `npm run build` — Expected: PASS, build OK.
- [ ] **Step 5: Commit** `Étape 3 : écrans des transferts`.

### Task 7: Inventaire (actions)

**Files:**
- Create: `app/Actions/Stock/OpenInventory.php`, `RecordInventoryScan.php`, `RecordInventoryCount.php`, `ReviewInventory.php`, `ValidateInventory.php`, `CancelInventory.php`
- Test: `tests/Feature/InventoryTest.php`

**Interfaces:**
- Consumes: Task 1 (`Perdu`, `Perte`), Task 2 (modèles), Task 3 (`InventoryGuard`).
- Produces:
  - `OpenInventory::handle(User $actor, int $shopId): Inventory` — refus si un inventaire `ouvert` existe ou si un transfert de la boutique est `en_transit` (envoi ou réception).
  - `RecordInventoryScan::handle(Inventory $inv, string $imei): InventoryScan` — normalise, `firstOrCreate`, `device_id` rempli seulement si l'appareil est de cette boutique.
  - `RecordInventoryScan::remove(Inventory $inv, string $imei): void`.
  - `RecordInventoryCount::handle(Inventory $inv, int $accessoryId, int $counted, ?string $reason): InventoryCount` (`updateOrCreate`).
  - `ReviewInventory::handle(Inventory $inv): array` → `list<array{item_type: 'device'|'product'|'accessory'|'imei', item_id: ?int, label: string, imei: ?string, expected: int, counted: int, difference: int, outcome: 'ok'|'perdu'|'retrouve'|'ajuste'|'inconnu', reason: ?string}>`. Appareils attendus : boutique, statut `EnStock|AReparer|PretAVendre`. Accessoire de la boutique non compté → compté 0. Accessoire compté absent de la boutique → `item_type` `accessory`.
  - `ValidateInventory::handle(User $actor, Inventory $inv): Inventory` — appelle `ReviewInventory`, refuse (`StockRuleViolation(['reasons.{accessoryId}' => 'Motif obligatoire'])`) tout écart d'accessoire sans motif ; écrit mouvements, statuts, `inventory_lines`, statut `valide`, journal `inventaire`.
  - `CancelInventory::handle(User $actor, Inventory $inv): void`.
  - Toutes refusent un inventaire qui n'est pas `ouvert`.
- [ ] **Step 1: Tests**
  - `test_un_seul_inventaire_ouvert_par_boutique` ; `test_ouverture_refusee_si_transfert_en_transit`.
  - `test_scan_en_double_est_ignore` (IMEI avec espaces puis sans → un seul scan).
  - `test_appareil_non_lu_devient_perdu` : mouvement `perte` 0, motif « Inventaire du … ».
  - `test_appareil_perdu_lu_est_retrouve` : statut `en_stock`, mouvement `ajustement` 0.
  - `test_imei_inconnu_vendu_ou_d_une_autre_boutique_sans_effet` : outcome `inconnu`, appareil de C inchangé ; le `label` ne contient pas le nom de C.
  - `test_ecart_accessoire_cree_un_ajustement_avec_motif` : attendu 10, compté 8, motif « casse » → mouvement −2, `unit_cost` = coût moyen, quantité 8.
  - `test_motif_obligatoire_pour_un_ecart` ; `test_accessoire_non_compte_vaut_zero` ; `test_accessoire_absent_de_la_boutique_cree_sa_ligne` (coût 0, sans prix).
  - `test_lignes_figees_apres_validation` ; `test_annulation_sans_effet_sur_le_stock` ; `test_validation_refusee_si_deja_validee`.
  - `test_quantite_egale_somme_des_mouvements` après validation.
- [ ] **Step 2: Run** `php artisan test --filter=InventoryTest` — Expected: FAIL.
- [ ] **Step 3: Implement** (validation : transaction, `lockForUpdate` sur l'inventaire, les appareils et les lignes d'accessoires).
- [ ] **Step 4: Run** le filtre puis toute la suite — Expected: PASS.
- [ ] **Step 5: Commit** `Étape 3 : inventaire de stock`.

### Task 8: Écrans de l'inventaire et résultat pour le patron

**Files:**
- Create: `app/Http/Controllers/InventoryController.php`, `app/Http/Controllers/InventoryCountController.php`, vues `resources/views/inventories/{index,count,review,show}.blade.php`
- Modify: `routes/web.php`, `app/Support/Navigation.php`
- Test: `tests/Feature/InventoryScreenTest.php`

**Interfaces:**
- Consumes: Task 7.
- Produces: routes `inventaires.index`, `inventaires.store` (ouvrir), `inventaires.count` (`GET /inventaires/{inv}/comptage`), `inventaires.scan` (`POST`, JSON), `inventaires.scan.destroy`, `inventaires.counts` (`POST`, JSON, une ligne), `inventaires.review` (`GET /inventaires/{inv}/revue`), `inventaires.validate` (`POST`, motifs `reasons[accessoryId]` enregistrés puis validation), `inventaires.cancel`, `inventaires.show` (résultat). Middleware `can:inventaires.faire`. Menu « Inventaires » visible avec ce droit.
- [ ] **Step 1: Tests**
  - `test_le_vendeur_n_a_pas_acces`.
  - `test_comptage_a_l_aveugle` : la page de comptage n'affiche pas la quantité attendue (`assertDontSee` de la quantité en stock dans la ligne).
  - `test_scan_et_comptage_enregistres_en_json` : réponses 200, données en base.
  - `test_revue_montre_les_ecarts` ; `test_validation_depuis_l_ecran_avec_motifs`.
  - `test_resultat_visible_du_patron_avec_articles_sous_le_seuil` : accessoire sous son seuil listé sous « Sous le seuil d'alerte » ; valeur des écarts en FCFA visible seulement avec `marges.voir`.
  - `test_gerant_b_ne_voit_pas_les_inventaires_de_a`.
- [ ] **Step 2: Run** `php artisan test --filter=InventoryScreenTest` — Expected: FAIL.
- [ ] **Step 3: Implement** : comptage mobile en Alpine (champ IMEI avec envoi à Entrée, liste des IMEI lus avec suppression, champs quantité enregistrés au `change`, ajout d'un accessoire du catalogue) ; « sous le seuil » calculé à la validation et figé (ligne `inventory_lines` ou rendu depuis les quantités du moment — choix : stocker la liste dans une colonne JSON `below_threshold` de `inventories`, ajoutée par migration dans cette tâche).
- [ ] **Step 4: Run** le filtre puis toute la suite ; `npm run build` — Expected: PASS.
- [ ] **Step 5: Commit** `Étape 3 : écrans de l'inventaire`.

### Task 9: Historique, journal, données d'essai, documentation

**Files:**
- Modify: `app/Support/StockHistory.php`, `app/Support/ActivityPresenter.php`, `database/seeders/DemoSeeder.php`, `CLAUDE.md`
- Test: `tests/Feature/TransferHistoryTest.php`

**Interfaces:**
- Consumes: tout ce qui précède.
- [ ] **Step 1: Tests**
  - `test_fin_d_etape_un_telephone_passe_d_une_boutique_a_l_autre` (scénario SPEC) : arrivage dans A, envoi, réception par B → fiche vue par gérant B : « Transfert reçu » avec « de {A} » et le numéro en lien, prix inchangé ; fiche vue par le patron : achat, « Transfert envoyé vers {B} », « Transfert reçu de {A} ».
  - `test_fin_d_etape_un_inventaire_regle_un_ecart` : inventaire de B, accessoire compté −1 avec motif → historique de la ligne : « Ajustement d'inventaire », motif, lien vers l'inventaire.
  - `test_journal_affiche_transferts_et_inventaires` : `ActivityPresenter` rend des phrases lisibles pour les noms `transfert` et `inventaire`.
  - `test_demo_seeder_cree_un_transfert_en_alerte` : après `DemoSeeder`, un transfert `en_transit` en alerte et un inventaire validé avec un écart.
- [ ] **Step 2: Run** `php artisan test --filter=TransferHistoryTest` — Expected: FAIL.
- [ ] **Step 3: Implement** : `StockHistory` reconnaît les documents `StockTransfer` (sens selon le type de mouvement, boutique opposée, numéro, URL `transferts.show`) et `Inventory` (date, URL `inventaires.show`), et affiche `reason` ; `DemoSeeder` ; section « How stage 3 implemented transfers and inventory » dans `CLAUDE.md` (portée deux boutiques, appareil reste à l'envoi pendant le transit, `perdu`, `InventoryGuard`, mouvements `perte`/`transfert_retour`).
- [ ] **Step 4: Run** toute la suite, `php vendor/bin/pint`, `npm run build`, puis `php artisan migrate:fresh --seed && php artisan db:seed --class=DemoSeeder` — Expected: tout PASS, seed sans erreur.
- [ ] **Step 5: Commit** `Étape 3 : historique, journal, données d'essai et documentation`.
