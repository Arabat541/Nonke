# Étape 1 — Fondations et boutiques : plan d'implémentation

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Un projet Laravel 13 où le patron crée des boutiques et des comptes, avec un filtre automatique par boutique, des droits réglables par utilisateur, les réglages communs et le journal d'activité.

**Architecture:** Un service `ShopContext` (boutique de l'utilisateur, ou boutique choisie par le patron) alimente un trait `BelongsToShop` (global scope + remplissage de `shop_id`) posé sur chaque modèle propre à une boutique. Droits spatie copiés sur chaque compte à la création, puis modifiables un par un. Journal spatie/activitylog 4.12 avec un modèle `Activity` étendu qui porte `shop_id`.

**Tech Stack:** PHP 8.3, Laravel 13, MySQL 8.4, PHPUnit, Blade, Alpine.js 3, Tailwind 4 (`@tailwindcss/vite`), spatie/laravel-permission ^8, spatie/laravel-activitylog ^4.12.

**Spec:** [docs/superpowers/specs/2026-12-19-etape-1-fondations-design.md](../specs/2026-12-19-etape-1-fondations-design.md) (et [SPEC.md](../../../SPEC.md) pour le contexte général).

## Global Constraints

- Branche `etape-1-fondations`. Un commit par tâche, message en français, terminé par `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- Binaires Laragon (absents du PATH du shell) : préfixer chaque commande bash par
  `export PATH="/c/laragon/bin/php/php-8.3.37-Win32-vs16-x64:/c/laragon/bin/nodejs/node-v22:/c/laragon/bin/composer:/c/laragon/bin/mysql/mysql-8.4.3-winx64/bin:$PATH"` ; Composer = `php /c/laragon/bin/composer/composer.phar`.
- MySQL local : `root` sans mot de passe, bases `nonke` et `nonke_test` (utf8mb4_unicode_ci).
- PHP `^8.3` dans composer.json (`config.platform.php = 8.3.0` pour ne jamais tirer une dépendance qui exige 8.4).
- Interface en français, `APP_LOCALE=fr`, `APP_TIMEZONE=Africa/Abidjan`. Montants : entiers FCFA.
- Aucun nom, adresse ou numéro de boutique en dur. Nom par défaut proposé dans le formulaire : « Nonké ».
- Couleur principale unique `#1D4ED8`, définie à un seul endroit (`resources/css/app.css`, bloc `@theme`).
- Aucune suppression de boutique ni de compte : archivage / désactivation.
- Noms de droits (exactement) : `ventes.vendre`, `marges.voir`, `remises.accorder`, `remises.valider`, `prix.fixer_occasion`, `prix.fixer_neuf`, `reparations.saisir_cout`, `credits.creer`, `ventes.annuler`, `caisse.sortie`, `depenses.approuver`, `caisse.compter_cloturer`, `caisse.verifier`, `rapports.voir`, `sav.valider`, `transferts.valider`, `inventaires.faire`, `parametres.gerer`.
- Rôles (exactement) : `patron`, `gerant`, `vendeur`.

**Choix du builder (signalés au patron)** : connexion par numéro de téléphone ; un seul gérant actif par boutique ; le patron réinitialise les mots de passe (pas d'e-mail) ; le patron a toujours tous les droits ; écrans boutiques, comptes et journal réservés au rôle `patron` (le droit `parametres.gerer` ouvre l'écran des réglages ; ouvrir la gestion des comptes à un gérant demanderait des garde-fous hors étape 1).

## Review Focus

1. Numéro saisi avec espaces ou indicatif (`+225 07 07 07 07 07`, `00225…`) → même compte que `0707070707`, à la création comme à la connexion (Task 2, Task 5).
2. Boutique archivée alors qu'un vendeur y est connecté → déconnexion à la requête suivante, connexion refusée avec un message clair (Task 5).
3. Le patron avait choisi une boutique qui est ensuite archivée → le contexte retombe sur « toutes » au lieu de filtrer sur une boutique morte (Task 3).
4. Le patron se désactive lui-même ou désactive le dernier patron actif → refusé (Task 8).
5. Un gérant ou un vendeur poste un `shop_id` d'une autre boutique dans un formulaire → ignoré, sa propre boutique est enregistrée (Task 3).

---

### Task 1: Projet Laravel, configuration, helpers

**Files:**
- Create: projet Laravel 13 à la racine du dépôt (via `composer create-project laravel/laravel` dans le scratchpad, puis copie dans le dépôt sans écraser `.git`, `SPEC.md`, `CLAUDE.md`, `docs/`)
- Create: `app/Support/helpers.php`, `app/Support/Phone.php`, `lang/fr/*.php` (auth, validation, pagination, passwords)
- Modify: `composer.json` (autoload `files`, `config.platform.php`), `.env`, `.env.example`, `phpunit.xml`, `config/app.php` (si les valeurs ne viennent pas de `.env`), `vite.config.js`, `package.json`, `resources/css/app.css`, `resources/js/app.js`, `.gitignore`
- Test: `tests/Unit/FcfaTest.php`, `tests/Unit/PhoneTest.php`

**Interfaces:**
- Produces: `fcfa(int $montant): string` (global) ; `App\Support\Phone::normalize(string $saisie): string` ; bases `nonke` / `nonke_test` ; `npm run build` fonctionnel ; classe CSS de couleur `bg-primary` / `text-primary` (Tailwind 4 `--color-primary`, plus `--color-primary-dark: #1E40AF` et `--color-primary-light: #DBEAFE`).

- [ ] **Step 1: Créer le projet** — `create-project` dans le scratchpad, copier dans le dépôt, `composer require` rien d'autre à ce stade. Créer les bases `nonke` et `nonke_test`. Régler `.env` (DB_CONNECTION=mysql, DB_DATABASE=nonke, APP_LOCALE=fr, APP_FALLBACK_LOCALE=fr, APP_FAKER_LOCALE=fr_FR, APP_TIMEZONE=Africa/Abidjan, SESSION_DRIVER=database, SESSION_LIFETIME=120, QUEUE_CONNECTION=database). `phpunit.xml` : DB_CONNECTION=mysql, DB_DATABASE=nonke_test (retirer sqlite). Tailwind 4 + `@tailwindcss/vite` + `alpinejs` ; `resources/js/app.js` démarre Alpine. Traductions françaises (fichiers `lang/fr` écrits à la main ou paquet `laravel-lang/common` en dev — au choix, sans dépendance de production).
- [ ] **Step 2: Vérifier** — `php artisan migrate` puis `php artisan test` : les tests d'exemple passent (le chemin accentué `Nonké` doit fonctionner ; s'il casse PHP ou Vite, s'arrêter et le signaler). `npm run build` réussit.
- [ ] **Step 3: Écrire les tests qui échouent**

```php
// tests/Unit/FcfaTest.php
public function test_formate_en_fcfa(): void {
    $this->assertSame("0\u{00A0}FCFA", fcfa(0));
    $this->assertSame("1\u{00A0}000\u{00A0}FCFA", fcfa(1000));
    $this->assertSame("125\u{00A0}000\u{00A0}FCFA", fcfa(125000));
    $this->assertSame("-1\u{00A0}500\u{00A0}FCFA", fcfa(-1500));
}
// tests/Unit/PhoneTest.php
public function test_normalise_les_numeros(): void {
    $this->assertSame('0707070707', Phone::normalize('07 07 07 07 07'));
    $this->assertSame('0707070707', Phone::normalize('+225 07 07 07 07 07'));
    $this->assertSame('0707070707', Phone::normalize('00225 0707070707'));
    $this->assertSame('0707070707', Phone::normalize('07.07.07.07.07'));
}
```

- [ ] **Step 4: Lancer** `php artisan test --filter="FcfaTest|PhoneTest"` → FAIL (fonction/classe absente).
- [ ] **Step 5: Implémenter** `fcfa()` (espace insécable U+00A0 comme séparateur de milliers et avant « FCFA ») et `Phone::normalize()` (garder les chiffres ; retirer le préfixe `00225` ou `225` quand il reste plus de 10 chiffres). Déclarer `app/Support/helpers.php` dans `autoload.files`, `composer dump-autoload`.
- [ ] **Step 6: Lancer** `php artisan test` → PASS.
- [ ] **Step 7: Commit** `Étape 1 : projet Laravel 13 et configuration`.

### Task 2: Boutiques, comptes, rôles et droits (schéma et seeders)

**Files:**
- Create: `database/migrations/xxxx_create_shops_table.php`, `xxxx_add_nonke_columns_to_users_table.php`, `app/Models/Shop.php`, `database/factories/ShopFactory.php`, `config/nonke_permissions.php`, `database/seeders/RolesAndPermissionsSeeder.php`, `app/Actions/CreateUser.php`
- Modify: `app/Models/User.php`, `database/factories/UserFactory.php`, `database/seeders/DatabaseSeeder.php`, `app/Providers/AppServiceProvider.php`
- Test: `tests/Feature/RolesAndPermissionsTest.php`

**Interfaces:**
- Consumes: `Phone::normalize()` (Task 1).
- Produces:
  - `shops` : `id`, `name` (string 100), `logo_path` (nullable), `city` (nullable), `address` (nullable), `phone_1` (nullable), `phone_2` (nullable), `receipt_prefix` (string 6, unique), `thermal_printer` (nullable), `a5_printer` (nullable), `is_active` (bool, défaut true), timestamps. `Shop::scopeActive()`.
  - `users` : ajout `phone` (string 20, unique), `email` devient nullable, `shop_id` (nullable FK shops, index), `is_active` (bool, défaut true), `last_login_at` (nullable). `User::shop(): BelongsTo`, `User::isPatron(): bool`. Mutateur : `phone` passe par `Phone::normalize()`.
  - `config('nonke_permissions')` : `['labels' => [nom => libellé FR], 'defaults' => ['patron' => [...tous], 'gerant' => [...], 'vendeur' => [...]]]`, valeurs exactement celles du tableau SPEC.md « Rôles, permissions et écrans ».
  - `App\Actions\CreateUser::handle(array $data): User` — `$data` : `name`, `phone`, `email?`, `password`, `role`, `shop_id?` ; crée le compte, assigne le rôle, copie `defaults[role]` en droits directs (`givePermissionTo`). Transaction.
  - `Gate::before` : `patron` → true.
  - Factories : `ShopFactory` ; `UserFactory` états `patron()`, `gerant(Shop $shop)`, `vendeur(Shop $shop)` qui passent par `CreateUser` (ou reproduisent l'assignation rôle + droits).

- [ ] **Step 1: Installer** `spatie/laravel-permission:^8`, publier config et migration.
- [ ] **Step 2: Écrire les tests qui échouent** — `RolesAndPermissionsTest` :
  - `test_le_seeder_cree_les_3_roles_et_les_18_droits` (compte exact : 3 rôles, 18 permissions ; relancer le seeder ne crée pas de doublon).
  - `test_un_vendeur_recoit_les_droits_par_defaut_du_vendeur` : `can('ventes.vendre')`, `can('caisse.compter_cloturer')`, `can('credits.creer')` vrais ; `can('marges.voir')`, `can('caisse.verifier')`, `can('prix.fixer_neuf')` faux.
  - `test_un_gerant_ne_peut_pas_compter_la_caisse_mais_peut_la_verifier`.
  - `test_retirer_un_droit_a_un_seul_vendeur_ne_touche_pas_les_autres` (`revokePermissionTo('ventes.vendre')` sur A ; B garde le droit).
  - `test_le_patron_a_tous_les_droits_meme_sans_case` (`patron->can('n_importe_quel_droit_de_la_liste')`).
  - `test_le_telephone_est_normalise_a_la_creation` (`'+225 07 07 07 07 07'` stocké `0707070707`).
- [ ] **Step 3: Lancer** `php artisan test --filter=RolesAndPermissionsTest` → FAIL.
- [ ] **Step 4: Implémenter** migrations, modèles, config, seeder idempotent (`firstOrCreate`), `CreateUser`, `Gate::before`, factories. `DatabaseSeeder` appelle `RolesAndPermissionsSeeder` (et rien qui crée un patron).
- [ ] **Step 5: Lancer** `php artisan test` → PASS.
- [ ] **Step 6: Commit** `Étape 1 : boutiques, comptes, rôles et droits`.

### Task 3: Contexte de boutique et filtre automatique

**Files:**
- Create: `app/Support/ShopContext.php`, `app/Models/Concerns/BelongsToShop.php`, `app/Exceptions/MissingShopContext.php`, `app/Http/Middleware/ResolveShopContext.php`
- Modify: `bootstrap/app.php` (middleware dans le groupe `web`), `app/Providers/AppServiceProvider.php` (singleton scoped)
- Test: `tests/Feature/ShopScopingTest.php`, `tests/Fixtures/ScopedThing.php` (modèle de test, table créée dans `setUp` via `Schema::create('scoped_things', …)` avec `shop_id` et `label`)

**Interfaces:**
- Consumes: `Shop`, `User`, factories (Task 2).
- Produces:
  - `App\Support\ShopContext` (enregistré avec `$app->scoped()`) : `shopId(): ?int`, `shop(): ?Shop`, `isAllShops(): bool`, `canSwitch(): bool` (patron seul), `select(?int $shopId): void` (patron seul, sinon `AuthorizationException` ; refuse une boutique archivée ; écrit `session('selected_shop_id')`), `setForUser(?User $user): void`, `runAs(int $shopId, callable $fn): mixed` (pour console/jobs).
  - Résolution : gérant/vendeur → `user->shop_id` ; patron → `session('selected_shop_id')` si la boutique existe et est active, sinon `null` (toutes) et la clé de session est effacée.
  - Trait `BelongsToShop` : global scope `shop` (`where {table}.shop_id = ShopContext::shopId()` si non nul) ; relation `shop()` ; à l'événement `creating` : si l'utilisateur courant n'est pas patron → `shop_id` forcé à `ShopContext::shopId()` (valeur postée ignorée) ; si patron → valeur fournie conservée, sinon `ShopContext::shopId()` ; si toujours nul et `static::$shopRequired !== false` → `throw new MissingShopContext`. Même forçage à l'événement `updating` pour un non-patron (impossible de déplacer une ligne vers une autre boutique).
  - Middleware `ResolveShopContext` : appelle `setForUser(auth()->user())` à chaque requête web.

- [ ] **Step 1: Écrire les tests qui échouent** — `ShopScopingTest` (boutiques A et B, une ligne `ScopedThing` dans chacune) :
  - `test_un_vendeur_de_A_ne_lit_aucune_ligne_de_B` (`ScopedThing::all()` ne contient que A ; `ScopedThing::find($idB)` est null).
  - `test_le_patron_voit_tout_en_vue_toutes` (2 lignes).
  - `test_le_patron_ne_voit_que_la_boutique_choisie` (après `select($A)` : 1 ligne).
  - `test_un_vendeur_ne_peut_pas_choisir_une_autre_boutique` (`select($B)` → `AuthorizationException`).
  - `test_un_vendeur_qui_poste_le_shop_id_de_B_enregistre_dans_A` (Review Focus 5).
  - `test_un_vendeur_ne_peut_pas_deplacer_une_ligne_vers_B` (update `shop_id` → reste A).
  - `test_le_patron_en_vue_toutes_ne_peut_pas_creer_sans_boutique` (`MissingShopContext`).
  - `test_une_boutique_choisie_puis_archivee_fait_retomber_sur_toutes` (Review Focus 3).
- [ ] **Step 2: Lancer** `php artisan test --filter=ShopScopingTest` → FAIL.
- [ ] **Step 3: Implémenter** `ShopContext`, `BelongsToShop`, `MissingShopContext`, middleware.
- [ ] **Step 4: Lancer** `php artisan test` → PASS.
- [ ] **Step 5: Commit** `Étape 1 : filtre automatique par boutique`.

### Task 4: Journal d'activité

**Files:**
- Create: `app/Models/Activity.php`, `database/migrations/xxxx_add_shop_and_ip_to_activity_log_table.php`, `app/Listeners/LogAuthEvents.php`
- Modify: `config/activitylog.php` (`activity_model` → `App\Models\Activity`), `app/Models/Shop.php`, `app/Models/User.php` (trait `LogsActivity`)
- Test: `tests/Feature/ActivityLogTest.php`

**Interfaces:**
- Consumes: `BelongsToShop`, `ShopContext` (Task 3).
- Produces:
  - `App\Models\Activity extends Spatie\Activitylog\Models\Activity`, `use BelongsToShop`, `protected static bool $shopRequired = false` ; à `creating` : `ip_address = request()?->ip()`.
  - Colonnes `activity_log.shop_id` (nullable FK, index composite `shop_id, created_at`), `activity_log.ip_address` (nullable string 45).
  - `Shop` et `User` journalisent création/modification avec `logOnly([...])->logOnlyDirty()` (jamais `password`, `remember_token`). Libellés de journal (`log_name`) : `boutiques`, `comptes`, `droits`, `reglages`, `connexion`, `contexte`.
  - Listener : `Login` → `connexion` « Connexion réussie » + mise à jour `last_login_at` ; `Failed` → `connexion` « Connexion refusée » avec l'identifiant tenté dans `properties`.

- [ ] **Step 1: Installer** `spatie/laravel-activitylog:^4.12` (vérifier que Composer ne tire pas la v5), publier config et migrations.
- [ ] **Step 2: Écrire les tests qui échouent** — `ActivityLogTest` :
  - `test_une_modification_de_boutique_est_journalisee_avec_avant_apres` (`properties.old.name` et `properties.attributes.name`).
  - `test_une_action_dun_vendeur_porte_sa_boutique` (`shop_id` = A).
  - `test_un_vendeur_de_A_ne_lit_pas_le_journal_de_B`.
  - `test_une_action_du_patron_en_vue_toutes_a_un_shop_id_nul_et_reste_invisible_aux_vendeurs`.
  - `test_le_mot_de_passe_n_apparait_jamais_dans_le_journal`.
- [ ] **Step 3: Lancer** → FAIL. **Step 4: Implémenter.** **Step 5: Lancer** `php artisan test` → PASS.
- [ ] **Step 6: Commit** `Étape 1 : journal d'activité par boutique`.

### Task 5: Connexion, sécurité de session, commande patron

**Files:**
- Create: `app/Http/Controllers/Auth/LoginController.php`, `app/Http/Requests/LoginRequest.php`, `app/Http/Middleware/EnsureAccountIsUsable.php`, `app/Console/Commands/CreatePatron.php`, `resources/views/auth/login.blade.php`, `resources/views/layouts/guest.blade.php`
- Modify: `routes/web.php`, `bootstrap/app.php`, `app/Providers/AppServiceProvider.php` (`URL::forceScheme('https')` en production)
- Test: `tests/Feature/Auth/LoginTest.php`, `tests/Feature/Auth/CreatePatronCommandTest.php`

**Interfaces:**
- Consumes: `User`, `CreateUser`, `Phone::normalize()`, listener de connexion (Task 4).
- Produces: routes `GET|POST /connexion` (`login`), `POST /deconnexion` (`logout`) ; toutes les autres routes dans un groupe `auth` + `EnsureAccountIsUsable`. `EnsureAccountIsUsable` déconnecte (session invalidée, redirection `login` avec message) si `!user->is_active` ou si `user->shop` existe et `!shop->is_active`. Commande `nonke:create-patron` (questions : nom, téléphone, mot de passe ×2 ; options `--name --phone --password` pour les tests).

- [ ] **Step 1: Écrire les tests qui échouent** — `LoginTest` :
  - `test_connexion_par_telephone_avec_espaces_et_indicatif` (compte `0707070707`, saisie `+225 07 07 07 07 07` → connecté) (Review Focus 1).
  - `test_mauvais_mot_de_passe_refuse_et_journalise`.
  - `test_six_tentatives_en_une_minute_sont_bloquees` (la 6e renvoie l'erreur de limitation même avec le bon mot de passe ; clé = téléphone normalisé + IP ; 5 essais / minute).
  - `test_compte_desactive_refuse_a_la_connexion`.
  - `test_compte_desactive_en_cours_de_session_est_deconnecte`.
  - `test_vendeur_dune_boutique_archivee_est_deconnecte_et_refuse` (Review Focus 2).
  - `test_aucune_route_d_inscription` (`GET /register` → 404).
  - `CreatePatronCommandTest::test_cree_un_patron_sans_boutique_avec_le_role_patron`.
- [ ] **Step 2: Lancer** → FAIL. **Step 3: Implémenter** (vue de connexion mobile d'abord, en français, champ téléphone `inputmode="tel"`). **Step 4: Lancer** `php artisan test` → PASS.
- [ ] **Step 5: Commit** `Étape 1 : connexion et sécurité de session`.

### Task 6: Mise en page, accueil, sélecteur de boutique

**Files:**
- Create: `resources/views/layouts/app.blade.php`, `resources/views/components/nav-link.blade.php`, `resources/views/components/button.blade.php`, `resources/views/components/flash.blade.php`, `resources/views/dashboard.blade.php`, `app/Http/Controllers/DashboardController.php`, `app/Http/Controllers/ShopContextController.php`
- Modify: `routes/web.php`, `resources/css/app.css`
- Test: `tests/Feature/DashboardTest.php`

**Interfaces:**
- Consumes: `ShopContext` (Task 3), auth (Task 5).
- Produces: layout `<x-app-layout>` (ou `@extends('layouts.app')`) avec : en-tête `bg-primary` (nom de la boutique consultée — depuis `ShopContext::shop()->name`, ou « Toutes les boutiques » —, rôle, déconnexion) ; sélecteur visible si `ShopContext::canSwitch()` ; menu bas d'écran sur mobile, barre latérale à partir de `lg`, entrées affichées selon le rôle/les droits (Accueil ; Boutiques, Comptes, Journal pour le patron ; Réglages si `can('parametres.gerer')`). Boutons ≥ 48 px de haut. Route `GET /` (`dashboard`), `POST /boutique-consultee` (`shop-context.update`, champ `shop_id` vide = toutes) qui journalise `contexte` « Boutique consultée : … ».

- [ ] **Step 1: Écrire les tests qui échouent** — `DashboardTest` :
  - `test_le_vendeur_voit_le_nom_de_sa_boutique_et_pas_le_selecteur`.
  - `test_le_patron_voit_le_selecteur_et_toutes_les_boutiques_actives` (une boutique archivée n'y figure pas).
  - `test_le_patron_change_de_boutique_consultee` (POST puis l'accueil affiche le nom choisi ; journal `contexte` créé).
  - `test_un_vendeur_qui_poste_le_selecteur_recoit_403`.
- [ ] **Step 2: Lancer** → FAIL. **Step 3: Implémenter.** **Step 4: Lancer** `php artisan test` → PASS ; `npm run build` réussit.
- [ ] **Step 5: Commit** `Étape 1 : mise en page mobile et sélecteur de boutique`.

### Task 7: Écrans boutiques

**Files:**
- Create: `app/Http/Controllers/ShopController.php`, `app/Http/Requests/ShopRequest.php`, `resources/views/shops/{index,create,edit,_form}.blade.php`
- Modify: `routes/web.php`
- Test: `tests/Feature/ShopManagementTest.php`

**Interfaces:**
- Consumes: `Shop` (Task 2), layout (Task 6), journal (Task 4).
- Produces: routes `boutiques.index|create|store|edit|update` (pas de `destroy`), `PATCH /boutiques/{shop}/archiver` (`boutiques.archive`), `PATCH /boutiques/{shop}/reactiver` (`boutiques.restore`), groupe `role:patron`. `ShopRequest` : `name` requis ≤ 100 ; `receipt_prefix` requis, `regex:/^[A-Z0-9]{2,6}$/` après passage en majuscules, unique (hors soi) ; `phone_1`, `phone_2` normalisés ; `logo` image ≤ 2 Mo (jpeg, png, webp) sur le disque `public` dans `shops/{id}/` ; autres champs texte facultatifs. Formulaire de création : `name` prérempli « Nonké ».

- [ ] **Step 1: Écrire les tests qui échouent** — `ShopManagementTest` :
  - `test_le_patron_cree_une_boutique` (en base, journal `boutiques`).
  - `test_le_prefixe_de_recu_est_unique_et_mis_en_majuscules` (`ab` → `AB` ; doublon refusé).
  - `test_archiver_puis_reactiver_une_boutique` (aucune route de suppression : `DELETE /boutiques/{id}` → 405).
  - `test_un_gerant_et_un_vendeur_recoivent_403_sur_les_boutiques`.
  - `test_le_formulaire_de_creation_propose_le_nom_nonke`.
- [ ] **Step 2: Lancer** → FAIL. **Step 3: Implémenter.** **Step 4: Lancer** `php artisan test` → PASS.
- [ ] **Step 5: Commit** `Étape 1 : écrans des boutiques`.

### Task 8: Écrans comptes et droits

**Files:**
- Create: `app/Http/Controllers/UserController.php`, `app/Http/Controllers/UserPermissionController.php`, `app/Http/Requests/UserRequest.php`, `resources/views/users/{index,create,edit,_form,permissions}.blade.php`
- Modify: `routes/web.php`
- Test: `tests/Feature/UserManagementTest.php`

**Interfaces:**
- Consumes: `CreateUser`, `config('nonke_permissions')` (Task 2), journal (Task 4), layout (Task 6).
- Produces: routes `utilisateurs.index|create|store|edit|update` (pas de `destroy`), `PATCH /utilisateurs/{user}/activation` (`utilisateurs.toggle`), `GET|PUT /utilisateurs/{user}/droits` (`utilisateurs.droits.edit|update`), groupe `role:patron`. Liste filtrable par boutique (suit `ShopContext`). `UserRequest` : `role` ∈ {patron, gerant, vendeur} ; `shop_id` requis et boutique active si gérant/vendeur, interdit (forcé à null) si patron ; `phone` normalisé puis unique ; `email` facultatif unique ; mot de passe ≥ 8 caractères requis à la création, facultatif en modification (réinitialisation par le patron) ; au plus un gérant actif par boutique. Changement de rôle = droits remis aux valeurs par défaut du nouveau rôle (avec confirmation dans la vue). Mise à jour des droits = `syncPermissions(cochés)`, journalisée `droits` avec `old`/`attributes` (listes de droits).

- [ ] **Step 1: Écrire les tests qui échouent** — `UserManagementTest` :
  - `test_le_patron_cree_un_vendeur_dans_une_boutique` (droits par défaut du vendeur présents).
  - `test_un_vendeur_sans_boutique_est_refuse` ; `test_un_patron_avec_une_boutique_est_enregistre_sans_boutique`.
  - `test_deux_gerants_actifs_dans_la_meme_boutique_sont_refuses`.
  - `test_retirer_un_droit_bloque_l_action_et_l_ajouter_l_ouvre` (vendeur sans `ventes.vendre` → `can` faux ; ajout de `rapports.voir` → `can` vrai).
  - `test_un_changement_de_droits_est_journalise_avant_apres`.
  - `test_le_patron_ne_peut_pas_se_desactiver_lui_meme_ni_desactiver_le_dernier_patron_actif` (Review Focus 4).
  - `test_un_gerant_et_un_vendeur_recoivent_403_sur_les_comptes`.
  - `test_deux_vendeurs_de_deux_boutiques_ne_voient_que_leur_boutique` (scénario de fin d'étape : patron crée A, B, un vendeur dans chacune ; chacun, connecté, voit le nom de sa boutique à l'accueil et ne lit pas le journal de l'autre).
- [ ] **Step 2: Lancer** → FAIL. **Step 3: Implémenter** (droits présentés en cases à cocher avec leur libellé français, groupés comme le tableau de SPEC.md). **Step 4: Lancer** `php artisan test` → PASS.
- [ ] **Step 5: Commit** `Étape 1 : écrans des comptes et des droits`.

### Task 9: Réglages communs

**Files:**
- Create: `database/migrations/xxxx_create_settings_table.php`, `app/Models/Setting.php`, `app/Support/Settings.php`, `database/seeders/SettingsSeeder.php`, `app/Http/Controllers/SettingController.php`, `app/Http/Requests/SettingsRequest.php`, `resources/views/settings/edit.blade.php`
- Modify: `database/seeders/DatabaseSeeder.php`, `routes/web.php`
- Test: `tests/Feature/SettingsTest.php`

**Interfaces:**
- Produces: `settings` (`key` string unique, `value` json, timestamps), pas de `shop_id`. `App\Support\Settings` (singleton) : `get(string $key, mixed $default = null): mixed`, `set(string $key, mixed $value): void` (journalise `reglages` avec `old`/`attributes`, vide le cache), `all(): array`. Clés et valeurs de départ (seeder idempotent, ne remplace pas une valeur existante) : `remise_plafond_pct`=5, `credit_acompte_min_pct`=40, `credit_duree_max_mois`=3, `penalite_type`=`pourcentage`, `penalite_valeur`=1, `penalite_rythme`=`mois`, `penalite_grace_jours`=2, `penalite_plafond`=null, `transfert_alerte_heures`=24. Routes `GET|PUT /reglages` (`reglages.edit|update`), middleware `can:parametres.gerer`. Validation : pourcentages entiers 0–100 ; `credit_duree_max_mois` entier 1–12 ; `penalite_type` ∈ {pourcentage, montant} ; `penalite_rythme` ∈ {jour, semaine, mois} ; `penalite_grace_jours` entier ≥ 0 ; `penalite_plafond` entier ≥ 0 ou vide ; `transfert_alerte_heures` entier ≥ 1.

- [ ] **Step 1: Écrire les tests qui échouent** — `SettingsTest` :
  - `test_le_seeder_pose_les_valeurs_de_depart` (les 9 valeurs exactes) et ne les écrase pas à la seconde exécution.
  - `test_le_patron_modifie_le_plafond_de_remise_et_c_est_journalise` (5 → 7 ; journal avec `old` 5 et `attributes` 7).
  - `test_un_pourcentage_hors_bornes_est_refuse` (101, -1).
  - `test_un_vendeur_recoit_403` ; `test_un_gerant_a_qui_le_patron_ouvre_parametres_gerer_y_accede`.
  - `test_les_reglages_sont_communs_a_toutes_les_boutiques` (lus identiques depuis un vendeur de A et de B).
- [ ] **Step 2: Lancer** → FAIL. **Step 3: Implémenter.** **Step 4: Lancer** `php artisan test` → PASS.
- [ ] **Step 5: Commit** `Étape 1 : réglages communs`.

### Task 10: Écran du journal

**Files:**
- Create: `app/Http/Controllers/ActivityLogController.php`, `resources/views/activity/index.blade.php`
- Modify: `routes/web.php`
- Test: `tests/Feature/ActivityLogScreenTest.php`

**Interfaces:**
- Consumes: `Activity` (Task 4), `ShopContext` (Task 3).
- Produces: `GET /journal` (`journal.index`), `role:patron`. Liste paginée (25 par page, plus récents d'abord), filtres `du`, `au` (dates, fuseau Africa/Abidjan), `user_id`, `log_name` ; la boutique suit le sélecteur de l'en-tête. Chaque ligne : date, auteur, boutique, action, changements avant → après lisibles.

- [ ] **Step 1: Écrire les tests qui échouent** — `ActivityLogScreenTest` :
  - `test_le_patron_voit_le_journal_pagine_et_filtre_par_date`.
  - `test_le_filtre_boutique_suit_le_selecteur`.
  - `test_un_gerant_et_un_vendeur_recoivent_403`.
- [ ] **Step 2: Lancer** → FAIL. **Step 3: Implémenter.** **Step 4: Lancer** `php artisan test` → PASS.
- [ ] **Step 5: Commit** `Étape 1 : écran du journal`.

### Task 11: Vérification de fin d'étape

**Files:**
- Modify: `CLAUDE.md` (section commandes réelles : installation, `composer run dev` ou `php artisan serve` + `npm run dev`, `php artisan test`, `--filter`, `vendor/bin/pint`, `php artisan nonke:create-patron`, préfixe PATH Laragon)
- Create: `database/seeders/DemoSeeder.php` (données d'essai locales : 2 boutiques, un gérant et un vendeur par boutique, mots de passe connus ; jamais appelé par `DatabaseSeeder`)

- [ ] **Step 1:** `vendor/bin/pint` puis `php artisan test` → tous les tests passent ; `npm run build` réussit.
- [ ] **Step 2:** `php artisan migrate:fresh --seed` puis `php artisan db:seed --class=DemoSeeder` sur la base locale ; lancer l'app et parcourir à la main le scénario de fin d'étape (patron → 2 boutiques → 1 vendeur dans chacune → chaque vendeur ne voit que sa boutique), sur une largeur mobile et sur ordinateur.
- [ ] **Step 3:** Mettre à jour `CLAUDE.md`, commit `Étape 1 : vérification et commandes`.
- [ ] **Step 4:** Rédiger pour le patron la liste des tests à faire à la main et lui demander de valider la couleur `#1D4ED8` à l'écran.
