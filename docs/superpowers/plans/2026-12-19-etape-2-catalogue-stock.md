# Étape 2 — Catalogue et stock : plan d'implémentation

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Catalogue commun, arrivages, stock par boutique (appareils par IMEI, accessoires par quantité au coût moyen), fiches avec historique et prix de vente fixés selon les droits.

**Architecture:** Tables partagées `phone_models` et `accessories` ; tables par boutique `devices`, `products`, `purchases`, `stock_movements` avec le trait `BelongsToShop`. Toute écriture de stock passe par des actions (`App\Actions\Stock\*`) qui ouvrent une transaction, verrouillent les lignes et écrivent un mouvement jamais modifié. Prix et corrections passent par des actions qui journalisent (spatie activitylog, journal de la boutique de l'article).

**Tech Stack:** Laravel 13, PHP 8.3, MySQL 8.4, Blade + Alpine 3 + Tailwind 4, spatie/laravel-permission 8, spatie/laravel-activitylog 4.12.

**Spec:** [docs/superpowers/specs/2026-12-19-etape-2-catalogue-stock-design.md](../specs/2026-12-19-etape-2-catalogue-stock-design.md) (et SPEC.md)

## Global Constraints

- Montants : entiers FCFA, aucune décimale ; affichage avec `fcfa()`.
- IMEI : 15 chiffres, unique dans tout le réseau, saisie manuelle ; Luhn faux = avertissement, pas blocage.
- Appareil neuf : prix de vente enregistré par le patron seul ; vendeur : jamais de prix ; un prix sous le prix de revient demande confirmation sans montrer le coût à qui n'a pas `marges.voir`.
- Prix proposé = dernier appareil du même modèle et du même état entré dans cette boutique.
- Coût moyen pondéré des accessoires, arrondi au franc (`round`, demi vers le haut).
- Arrivage : une transaction, jeton d'idempotence unique.
- Ne jamais écrire un modèle `BelongsToShop` avec `saveQuietly`, `createQuietly`, `insert`, `upsert` ou `update(['shop_id'=>…])` en query builder.
- Interface en français, mobile d'abord (boutons 48 px, classes `btn-*`, `field-*`, composants `x-field`, `x-number-field`, `x-page-header`, `x-icon`), URLs en français.
- Tests sur MySQL `nonke_test` ; commande : `source .superpowers/env.sh && php artisan test`.
- Commits terminés par `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.

## Review Focus

1. Un gérant ou vendeur tape un IMEI présent dans une **autre** boutique : refus sans révéler la boutique, et la recherche ignore le filtre boutique (test Task 5 `test_imei_en_stock_dans_une_autre_boutique_est_refuse`).
2. Deux arrivages simultanés sur le même accessoire : quantité et coût moyen restent exacts grâce au verrou (`lockForUpdate`) ; test de cohérence quantité = somme des mouvements (Task 5 `test_quantite_egale_somme_des_mouvements`).
3. Un gérant envoie à la main `sale_price` pour un appareil neuf dans l'arrivage ou sur la fiche : ignoré / 403 (Task 5 et Task 8).
4. La page fiche appareil ou la liste de stock fuit le prix d'achat dans le HTML (attribut, JSON Alpine) pour un gérant : `assertDontSee` sur le montant (Task 7 et Task 8).
5. IMEI saisi avec espaces ou tirets (« 35 209 …») : normalisé avant contrôle ; 14 ou 16 chiffres refusés (Task 2 et Task 5).

---

### Task 1: Droit « Enregistrer un achat de stock » et prix neuf réservé au patron

**Files:**
- Modify: `config/nonke_permissions.php` (label, groupe « Stock et SAV », clé `patron_only`)
- Modify: `app/Http/Controllers/UserPermissionController.php`, `resources/views/users/permissions.blade.php`
- Test: `tests/Feature/StockPermissionsTest.php`

**Interfaces:**
- Produces: droit `stock.acheter` (label « Enregistrer un achat de stock », défaut : aucun rôle sauf patron via `'*'`) ; `config('nonke_permissions.patron_only') = ['prix.fixer_neuf']`.

- [ ] **Step 1: Tests**
  - `test_le_droit_achat_existe_et_n_est_pas_donne_par_defaut` : après seeder, `Permission::where('name','stock.acheter')->exists()`; gérant et vendeur créés par `CreateUser` → `can('stock.acheter')` false ; patron true.
  - `test_le_patron_ouvre_le_droit_achat_a_un_gerant` : PUT `/utilisateurs/{gerant}/droits` avec `['stock.acheter', …]` → `$gerant->fresh()->can('stock.acheter')` true.
  - `test_le_prix_neuf_ne_peut_pas_etre_donne_a_un_gerant` : PUT avec `prix.fixer_neuf` → gérant n'a pas le droit ; la page GET des droits du gérant ne contient pas de case `value="prix.fixer_neuf"` et affiche « réservé au patron ».
- [ ] **Step 2: Run** `php artisan test --filter=StockPermissionsTest` — Expected: FAIL.
- [ ] **Step 3: Implement** : ajout config ; `update()` retire `patron_only` de la liste pour un non-patron ; la vue affiche les droits `patron_only` d'un non-patron en texte grisé « réservé au patron », sans case.
- [ ] **Step 4: Run** le filtre puis toute la suite — Expected: PASS.
- [ ] **Step 5: Commit** `Étape 2 : droit d'achat de stock et prix neuf réservé au patron`.

### Task 2: Catalogue commun (données) et utilitaires IMEI / noms proches

**Files:**
- Create: migrations `create_phone_models_table`, `create_accessories_table` ; `app/Models/PhoneModel.php`, `app/Models/Accessory.php` ; `app/Support/Imei.php` ; `app/Support/SimilarName.php` ; factories `PhoneModelFactory`, `AccessoryFactory`
- Test: `tests/Unit/ImeiTest.php`, `tests/Unit/SimilarNameTest.php`

**Interfaces:**
- Produces:
  - `PhoneModel` (fillable brand, name, category, is_active ; `const CATEGORIES = ['telephone'=>'Téléphone','tablette'=>'Tablette','autre'=>'Autre']` ; `label(): string` = « brand name » ; `scopeActive`), unique (brand, name). LogsActivity nom `catalogue`, `shop_id` null.
  - `Accessory` (fillable name, category, is_active ; `scopeActive`), unique name. LogsActivity `catalogue`.
  - `Imei::normalize(string): string` (chiffres seuls) ; `Imei::isWellFormed(string): bool` (15 chiffres) ; `Imei::passesLuhn(string): bool`.
  - `SimilarName::find(string $name, iterable<string> $existing): ?string` — renvoie le nom existant proche : comparaison en minuscules sans espaces ni ponctuation, égal ou distance de Levenshtein ≤ 2, ou l'un contient l'autre.

- [ ] **Step 1: Tests unitaires**
  - Imei : `normalize('35 209-9000 000 006')` → `'352099000000006'` ; `isWellFormed` true pour 15 chiffres, false pour 14 et 16 ; `passesLuhn('490154203237518')` true, `passesLuhn('490154203237519')` false.
  - SimilarName : `find('Galaxy A15', ['Galaxy A 15'])` → `'Galaxy A 15'` ; `find('Galaxy A15', ['Galaxy A16'])` → `'Galaxy A16'` (distance 1) ; `find('iPhone 13', ['Galaxy A15'])` → null.
- [ ] **Step 2: Run** — Expected: FAIL (classes absentes).
- [ ] **Step 3: Implement** migrations, modèles, factories, utilitaires.
- [ ] **Step 4: Run** — Expected: PASS.
- [ ] **Step 5: Commit** `Étape 2 : catalogue commun, contrôle IMEI et noms proches`.

### Task 3: Écrans du catalogue (patron) et création rapide depuis l'arrivage

**Files:**
- Create: `app/Http/Controllers/PhoneModelController.php`, `AccessoryController.php`, `app/Http/Requests/PhoneModelRequest.php`, `AccessoryRequest.php`, vues `resources/views/catalog/{index,_model_form,_accessory_form,model_create,model_edit,accessory_create,accessory_edit}.blade.php`
- Modify: `routes/web.php`, `app/Support/ActivityPresenter.php` (log `catalogue`, champs brand/category)
- Test: `tests/Feature/CatalogTest.php`

**Interfaces:**
- Produces routes : `catalogue.index` GET `/catalogue` (patron) ; resource `catalogue/modeles` (`modeles.*`, param `{phoneModel}`, sans show/destroy) et `catalogue/accessoires` (`accessoires.*`, `{accessory}`), PATCH `.../archiver` et `.../reactiver` (patron). `store` des deux ressources accessible aussi à `can:stock.acheter` et répond en JSON `{id, label}` quand `expectsJson()` (création rapide).
- Règle nom proche : `PhoneModelRequest::after()` — si `SimilarName::find(name, noms des modèles de la même marque)` ≠ null et `confirm_similar` absent → erreur `name` « Un modèle proche existe déjà : {nom}. Confirmez pour créer quand même. » ; même chose pour accessoires (tous les noms).

- [ ] **Step 1: Tests**
  - `test_le_patron_cree_un_modele` (POST → ligne en base, journal `catalogue`).
  - `test_un_nom_proche_demande_confirmation` : existant « Galaxy A15 » Samsung, POST « Galaxy A 15 » → erreur `name` ; avec `confirm_similar=1` → créé.
  - `test_doublon_exact_refuse` (même marque + nom → erreur unique).
  - `test_un_gerant_avec_droit_achat_cree_un_modele_en_json` : `postJson` → 201/200 avec `id`, `label`.
  - `test_un_vendeur_sans_droit_ne_cree_rien` → 403 ; GET `/catalogue` par gérant → 403.
  - `test_un_modele_archive_disparait_des_choix` (scopeActive).
  - Même jeu court pour accessoires (création, nom proche).
- [ ] **Step 2: Run** `--filter=CatalogTest` — Expected: FAIL.
- [ ] **Step 3: Implement** contrôleurs, requêtes, vues (liste à deux sections Modèles / Accessoires, filtre catégorie), routes.
- [ ] **Step 4: Run** filtre + suite — Expected: PASS.
- [ ] **Step 5: Commit** `Étape 2 : écrans du catalogue`.

### Task 4: Données du stock et changement de boutique explicite

**Files:**
- Create: migrations `create_purchases_table`, `create_devices_table`, `create_products_table`, `create_stock_movements_table` ; enums `app/Enums/DeviceStatus.php`, `DeviceCondition.php`, `DeviceOrigin.php`, `MovementType.php` (backed string, méthode `label(): string`) ; modèles `Device`, `Product`, `Purchase`, `StockMovement` ; factories `DeviceFactory`, `ProductFactory`
- Modify: `app/Models/Concerns/BelongsToShop.php` (`moveToShop`)
- Test: `tests/Feature/StockScopingTest.php`

**Interfaces:**
- Produces:
  - `DeviceStatus`: `EnStock='en_stock'` (« En stock »), `AReparer='a_reparer'`, `PretAVendre='pret_a_vendre'`, `EnTransit='en_transit'`, `Vendu='vendu'`. `DeviceCondition`: `Neuf='neuf'`, `Occasion='occasion'`. `DeviceOrigin`: `Achat`, `Troc`. `MovementType`: `achat, troc, vente, annulation, transfert_sortie, transfert_entree, ajustement, sav`.
  - `Device` (BelongsToShop) : casts enums ; `costPrice(): int` = acquisition_cost + repair_cost ; `isSellable(): bool` ; `phoneModel()`, `movements()` (morphMany `item`) ; `lock_status` défaut `'aucun'`. LogsActivity nom `prix` sur `sale_price` seulement ; `tapActivity` → `shop_id = $this->shop_id`.
  - `Product` (BelongsToShop) : `accessory()`, `movements()`, `isBelowThreshold(): bool` (= quantity ≤ alert_threshold et alert_threshold > 0) ; LogsActivity `prix` sur `sale_price`, `alert_threshold`.
  - `Purchase` (BelongsToShop) : `user()`, `movements()` (morphMany `document`).
  - `StockMovement` (BelongsToShop) : `item()`, `document()` morphTo, `user()` ; `const UPDATED_AT = null` ; événements `updating` et `deleting` lèvent `LogicException('Un mouvement de stock ne se modifie pas.')`.
  - `BelongsToShop::moveToShop(int $shopId): static` — fixe `shop_id` et autorise ce changement pour la prochaine sauvegarde même pour un gérant/vendeur (propriété transitoire remise à false après `updating`).
  - Morph map : `device`, `product`, `purchase` (`Relation::enforceMorphMap` dans AppServiceProvider, avec `user`, `shop` et les modèles existants utilisés par activitylog).

- [ ] **Step 1: Tests**
  - `test_un_vendeur_ne_voit_que_les_appareils_de_sa_boutique` (Device, Product, Purchase, StockMovement : 1 ligne par boutique, vendeur A → count 1).
  - `test_un_mouvement_ne_se_modifie_ni_ne_se_supprime` (`expectException(LogicException)` sur update puis delete).
  - `test_un_gerant_ne_change_pas_la_boutique_d_un_appareil_sans_moveToShop` puis `test_moveToShop_autorise_le_changement`.
  - `test_imei_unique_en_base` (`QueryException` sur doublon).
  - `test_prix_de_revient_et_vendable` : 100000 + 5000 → 105000 ; sans prix → non vendable ; `vendu` → non vendable.
- [ ] **Step 2: Run** `--filter=StockScopingTest` — Expected: FAIL.
- [ ] **Step 3: Implement**.
- [ ] **Step 4: Run** filtre + suite — Expected: PASS.
- [ ] **Step 5: Commit** `Étape 2 : tables du stock et mouvements non modifiables`.

### Task 5: Action « enregistrer un arrivage »

**Files:**
- Create: `app/Actions/Stock/RecordPurchase.php`, `app/Actions/Stock/SuggestedPrice.php`, `app/Exceptions/StockRuleViolation.php` (porte un tableau `errors` champ → message)
- Test: `tests/Feature/RecordPurchaseTest.php`

**Interfaces:**
- Consumes: Task 2 `Imei`, Task 4 modèles et `moveToShop`.
- Produces:
  - `SuggestedPrice::for(int $shopId, int $phoneModelId, DeviceCondition $condition): ?int` — `sale_price` du dernier `Device` (par `created_at` puis `id` décroissants, ignorant les nuls) de ce modèle et état dans cette boutique.
  - `RecordPurchase::handle(User $actor, array $data): Purchase` où `$data = ['shop_id'=>int, 'supplier'=>string, 'invoice_number'=>?string, 'purchased_on'=>'Y-m-d', 'idempotency_key'=>string, 'devices'=>list<['phone_model_id','imei','condition','acquisition_cost','sale_price'?,'storage'?,'color'?]>, 'accessories'=>list<['accessory_id','quantity','unit_cost','sale_price'?]>]`. Retourne l'arrivage existant si la clé existe déjà (sans rien écrire).
  - Règles : transaction unique ; IMEI normalisé, 15 chiffres sinon `StockRuleViolation` (`devices.N.imei` « L'IMEI doit compter 15 chiffres. ») ; doublon dans l'arrivage refusé (« Cet IMEI est saisi deux fois. ») ; recherche réseau `Device::withoutGlobalScope('shop')->where('imei')->lockForUpdate()` : non vendu → « Cet IMEI est déjà en stock. » (+ « dans {boutique} » si patron) ; vendu → réouverture (`moveToShop`, condition, origin achat, acquisition_cost, repair_cost 0, status en_stock, sale_price null puis règle prix) ; `sale_price` gardé seulement si (neuf et patron) ou (occasion et `can('prix.fixer_occasion')`), sinon null ; un mouvement `achat` +1 par appareil (unit_cost = coût, document = arrivage) ; accessoire : `Product` trouvé/créé pour (shop, accessory) avec `lockForUpdate`, `average_cost = round((q*avg + n*cost)/(q+n))`, quantity += n, sale_price rempli seulement s'il est vide et que l'acteur a `prix.fixer_occasion` ; mouvement `achat` +n.
  - Méthode `RecordPurchase::luhnWarnings(Purchase): list<string>` — IMEI de l'arrivage dont la clé de Luhn est fausse.

- [ ] **Step 1: Tests** (patron, gérant avec `stock.acheter`, deux boutiques)
  - `test_un_arrivage_cree_appareils_accessoires_et_mouvements` (1 appareil, 10 chargeurs : statut en_stock, 2 mouvements, quantité 10).
  - `test_cout_moyen_pondere` : 10 × 1500 puis 10 × 1800 → `average_cost` 1650, quantité 20 ; et 1 × 1000 puis 2 × 1001 → 1001 (arrondi au franc).
  - `test_quantite_egale_somme_des_mouvements`.
  - `test_imei_mal_forme_refuse` (14 chiffres) et `test_imei_avec_espaces_accepte`.
  - `test_imei_en_double_dans_l_arrivage_refuse`.
  - `test_imei_en_stock_dans_une_autre_boutique_est_refuse` (gérant B ; le message ne contient pas le nom de la boutique A ; rien n'est écrit).
  - `test_imei_vendu_rouvre_la_fiche` : device vendu en A, arrivage du gérant B → même id, shop B, en_stock, nouveau coût, 1 appareil en base.
  - `test_cle_de_luhn_fausse_ne_bloque_pas` (enregistré + `luhnWarnings` le liste).
  - `test_prix_neuf_ignore_si_pas_patron` (gérant envoie sale_price sur neuf → null) ; `test_prix_neuf_garde_pour_le_patron` ; `test_prix_occasion_garde_pour_le_gerant` ; `test_prix_ignore_pour_un_acheteur_sans_droit_prix` (vendeur avec `stock.acheter` seulement).
  - `test_arrivage_atomique` : 2ᵉ appareil invalide → aucune ligne devices/products/movements/purchases.
  - `test_meme_jeton_ne_cree_rien_en_double` (deux appels même clé → 1 arrivage, quantité inchangée).
  - `test_prix_propose_dernier_du_meme_modele_et_etat_dans_la_boutique` (A15 occasion 80 000 puis 85 000 en A ; 120 000 neuf en A ; 70 000 occasion en B → 85 000 pour A/occasion, null pour un autre modèle).
- [ ] **Step 2: Run** `--filter=RecordPurchaseTest` — Expected: FAIL.
- [ ] **Step 3: Implement**.
- [ ] **Step 4: Run** filtre + suite — Expected: PASS.
- [ ] **Step 5: Commit** `Étape 2 : enregistrement d'un arrivage`.

### Task 6: Écran « Nouvel arrivage »

**Files:**
- Create: `app/Http/Controllers/PurchaseController.php` (create, store, show), `app/Http/Requests/PurchaseRequest.php`, `app/Http/Controllers/SuggestedPriceController.php`, vues `resources/views/purchases/{create,show}.blade.php`, `resources/js/purchase-form.js` (composant Alpine `purchaseForm`)
- Modify: `routes/web.php`, `resources/js/app.js`
- Test: `tests/Feature/PurchaseScreenTest.php`

**Interfaces:**
- Consumes: Task 5 `RecordPurchase`, `SuggestedPrice` ; Task 3 routes JSON de création rapide.
- Produces routes (middleware `can:stock.acheter`) : `arrivages.create` GET `/arrivages/nouveau`, `arrivages.store` POST `/arrivages`, `arrivages.show` GET `/arrivages/{purchase}` (toute personne de la boutique), `prix-suggere` GET `/stock/prix-suggere?phone_model_id=&condition=` → `{price: ?int}` (boutique = contexte ou `shop_id` du patron).
- `PurchaseRequest` : `shop_id` requis et `exists:shops,id,is_active,1` seulement si le contexte n'a pas de boutique (patron « toutes ») ; sinon forcé au contexte ; au moins une ligne ; entiers ≥ 0 ; quantité ≥ 1 ; `idempotency_key` uuid requis. `StockRuleViolation` → `ValidationException::withMessages`.
- Après enregistrement : redirection vers `arrivages.show` avec `status` « Arrivage enregistré. » et `warning` listant les IMEI à vérifier (Luhn) s'il y en a.
- Formulaire : jeton `Str::uuid()` en champ caché ; brouillon Alpine dans `localStorage` clé `nonke.arrivage.{userId}` effacé quand la page `show` se charge avec `status` ; avertissement Luhn calculé en JS sous chaque IMEI ; prix proposé chargé à la sélection du modèle et de l'état ; champ prix de vente rendu seulement si autorisé (neuf : patron ; occasion/accessoire : `prix.fixer_occasion`) ; le prix d'achat est un champ de saisie, jamais réaffiché ailleurs.

- [ ] **Step 1: Tests**
  - `test_un_vendeur_sans_droit_n_a_pas_acces` (GET et POST → 403).
  - `test_le_gerant_avec_droit_enregistre_un_arrivage` (POST → redirect `arrivages.show`, ligne en base dans sa boutique même s'il envoie `shop_id` de B).
  - `test_le_patron_en_vue_toutes_doit_choisir_la_boutique` (sans `shop_id` → erreur ; avec → OK).
  - `test_un_double_envoi_redirige_vers_le_meme_arrivage`.
  - `test_avertissement_luhn_apres_enregistrement` (session `warning` contient l'IMEI).
  - `test_erreur_imei_affichee_sur_la_ligne` (session errors a `devices.0.imei`).
  - `test_prix_suggere_json` (renvoie 85000 selon le jeu de Task 5).
  - `test_le_gerant_ne_voit_pas_le_champ_prix_neuf` (le HTML de `create` passe `canPriceNew=false` au composant : `assertSee('"canPriceNew":false', false)`).
  - `test_la_page_arrivage_ne_montre_pas_les_couts_au_gerant` (show : `assertDontSee` du montant 95 000 formaté).
- [ ] **Step 2: Run** `--filter=PurchaseScreenTest` — Expected: FAIL.
- [ ] **Step 3: Implement** ; `npm run build`.
- [ ] **Step 4: Run** filtre + suite — Expected: PASS.
- [ ] **Step 5: Commit** `Étape 2 : écran nouvel arrivage`.

### Task 7: Écran « Stock »

**Files:**
- Create: `app/Http/Controllers/StockController.php` (`devices`, `accessories`), vues `resources/views/stock/{devices,accessories,_tabs}.blade.php`
- Modify: `routes/web.php`
- Test: `tests/Feature/StockScreenTest.php`

**Interfaces:**
- Produces routes (tout utilisateur connecté) : `stock.devices` GET `/stock` ; `stock.accessories` GET `/stock/accessoires`.
- Filtres appareils : `statut` (valeur enum), `etat`, `modele` (id), `imei` (sous-chaîne normalisée), `sans_prix=1` ; 25 par page, `withQueryString()`. Bloc « Appareils neufs sans prix » (compte + lien `?etat=neuf&sans_prix=1`) visible du patron seul. Colonne boutique quand le patron est en vue « toutes ». Colonne prix de revient seulement avec `marges.voir`.
- Accessoires : filtre `sous_seuil=1`, recherche nom ; badge « sous le seuil » ; coût moyen seulement avec `marges.voir`.

- [ ] **Step 1: Tests**
  - `test_le_vendeur_voit_le_stock_de_sa_boutique_seulement` (IMEI de A visible, IMEI de B absent).
  - `test_recherche_par_imei_partiel`.
  - `test_filtre_statut_et_etat`.
  - `test_le_patron_voit_les_neufs_sans_prix` et `test_le_gerant_ne_voit_pas_le_bloc_neufs_sans_prix`.
  - `test_le_gerant_ne_voit_pas_les_couts` (`assertDontSee(fcfa(95000))` en liste appareils et `fcfa(1650)` en accessoires) ; `test_le_patron_voit_les_couts`.
  - `test_filtre_sous_le_seuil`.
- [ ] **Step 2: Run** — Expected: FAIL.
- [ ] **Step 3: Implement**.
- [ ] **Step 4: Run** filtre + suite — Expected: PASS.
- [ ] **Step 5: Commit** `Étape 2 : écran du stock`.

### Task 8: Fiches appareil et accessoire, prix, corrections, historique

**Files:**
- Create: `app/Actions/Stock/SetDevicePrice.php`, `SetProductPrice.php`, `CorrectDevice.php`, `app/Support/StockHistory.php`, `app/Http/Controllers/DeviceController.php` (show, updatePrice, edit, update), `ProductController.php` (show, update), vues `resources/views/stock/{device,device_edit,product}.blade.php`
- Modify: `routes/web.php`, `app/Support/ActivityPresenter.php` (logs `prix`, `stock` ; champs `sale_price`, `alert_threshold`, `imei`, `phone_model_id`, `condition`, `storage`, `color`, `acquisition_cost` ; montants affichés avec `fcfa`)
- Test: `tests/Feature/DeviceSheetTest.php`, `tests/Feature/ProductSheetTest.php`

**Interfaces:**
- Produces:
  - `SetDevicePrice::handle(User $actor, Device $device, int $price, bool $confirmedBelowCost): void` — `AuthorizationException` si (neuf et pas patron) ou (occasion et pas `prix.fixer_occasion`) ou statut vendu ; `StockRuleViolation(['sale_price' => 'Ce prix est inférieur au prix de revient. Confirmez pour l\'enregistrer.'])` si `price < costPrice()` et non confirmé ; journal `prix` via LogsActivity.
  - `SetProductPrice::handle(User $actor, Product $product, ?int $price, int $threshold, bool $confirmedBelowCost): void` — droit `prix.fixer_occasion` ; même confirmation contre `average_cost`.
  - `CorrectDevice::handle(User $actor, Device $device, array $data): void` — patron seul, appareil non vendu ; IMEI re-contrôlé (15 chiffres, unique réseau) ; un `activity()` manuel nom `stock`, description « Fiche appareil corrigée », `old`/`attributes` des champs changés, `shop_id` de l'appareil.
  - `StockHistory::forDevice(Device): Collection` et `forProduct(Product): Collection` — entrées `{at: Carbon, label: string, detail: ?string, user: ?string}` triées du plus récent, fusionnant mouvements (« Achat · arrivage n° … · fournisseur ») et lignes du journal sur ce sujet (prix, corrections). Le coût n'apparaît dans `detail` qu'avec `marges.voir`.
- Routes : `appareils.show` GET `/appareils/{device}` ; `appareils.prix` PATCH `/appareils/{device}/prix` ; `appareils.edit`/`appareils.update` GET/PUT `/appareils/{device}/corriger` (patron) ; `accessoires-stock.show` GET `/stock/accessoires/{product}` ; `accessoires-stock.update` PATCH même URL. Le route-model binding respecte le filtre boutique (appareil d'une autre boutique → 404).

- [ ] **Step 1: Tests** DeviceSheetTest
  - `test_fiche_appareil_d_une_autre_boutique_introuvable` (404).
  - `test_l_historique_montre_l_achat_et_le_changement_de_prix` (fiche contient « Achat » et « Prix de vente »).
  - `test_seul_le_patron_fixe_le_prix_d_un_neuf` (gérant PATCH → 403 ; patron → prix enregistré, journal `prix` avec old null / new 150000 et `shop_id` de l'appareil).
  - `test_le_gerant_fixe_le_prix_d_un_occasion` ; `test_le_vendeur_ne_fixe_jamais_de_prix` (403 neuf et occasion).
  - `test_prix_sous_le_cout_demande_confirmation_sans_montrer_le_cout` (gérant, coût 95 000, prix 90 000 → erreur ; la réponse suivie ne contient pas `fcfa(95000)` ; avec `confirm_below_cost=1` → enregistré).
  - `test_le_gerant_ne_voit_pas_le_prix_de_revient_sur_la_fiche` ; patron le voit.
  - `test_le_patron_corrige_l_imei` (journal `stock`, ancien et nouveau IMEI) ; `test_correction_refusee_pour_un_gerant` (403) ; `test_correction_imei_deja_utilise_refusee`.
- [ ] **Step 1b: Tests** ProductSheetTest
  - `test_le_gerant_fixe_prix_et_seuil` (journal `prix`) ; `test_le_vendeur_ne_peut_pas` (403) ; `test_historique_accessoire_montre_les_achats` (deux arrivages listés, quantité 20) ; `test_prix_sous_le_cout_moyen_demande_confirmation`.
- [ ] **Step 2: Run** `--filter=SheetTest` — Expected: FAIL.
- [ ] **Step 3: Implement**.
- [ ] **Step 4: Run** filtre + suite — Expected: PASS.
- [ ] **Step 5: Commit** `Étape 2 : fiches appareil et accessoire`.

### Task 9: Navigation, accueil, données d'essai, documentation, vérification

**Files:**
- Modify: `app/Support/Navigation.php` (« Stock » icône `box` pour tous, « Catalogue » pour le patron), `resources/views/components/icon.blade.php` (icônes `box`, `tag`, `plus`, `history` au besoin), `app/Http/Controllers/DashboardController.php` + `resources/views/dashboard.blade.php` (compteurs neufs sans prix — patron —, accessoires sous le seuil, bouton « Nouvel arrivage » si `stock.acheter`), `resources/views/components/layouts/app.blade.php` (barre du bas : au plus 5 entrées, ordre Accueil, Stock, puis le reste ; au-delà, les entrées restent dans la barre latérale et un lien « Plus » mène à une page `menu`), `database/seeders/DemoSeeder.php` (modèles, accessoires, un arrivage par boutique), `CLAUDE.md`
- Test: `tests/Feature/NavigationStockTest.php`

**Interfaces:**
- Produces route `menu` GET `/menu` (liste des entrées de `Navigation::for`).

- [ ] **Step 1: Tests**
  - `test_le_menu_du_vendeur_contient_stock` ; `test_le_menu_du_patron_contient_catalogue`.
  - `test_la_barre_du_bas_a_au_plus_cinq_entrees` (patron : la page d'accueil contient le lien `/menu`).
  - `test_l_accueil_du_patron_montre_les_neufs_sans_prix` (« 1 appareil neuf sans prix »).
  - `test_le_seeder_de_demo_remplit_le_stock` (après DemoSeeder : devices > 0, products > 0 dans chaque boutique).
- [ ] **Step 2: Run** — Expected: FAIL.
- [ ] **Step 3: Implement** ; `npm run build` ; `php vendor/bin/pint`.
- [ ] **Step 4: Run** toute la suite deux fois — Expected: PASS.
- [ ] **Step 5: Vérification manuelle** : `migrate:fresh --seed` + DemoSeeder, captures mobile et bureau (stock, arrivage, fiche appareil) via `.superpowers/shot.sh`, connexion gérant : aucun prix d'achat visible.
- [ ] **Step 6: Commit** `Étape 2 : navigation, accueil, données d'essai et documentation`.
