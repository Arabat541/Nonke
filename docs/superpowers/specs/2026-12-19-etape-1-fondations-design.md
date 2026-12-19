# Étape 1 — Fondations et boutiques : design

Validé par le patron le 19/12/2026. Référence générale : [SPEC.md](../../../SPEC.md).

## Intention

Poser le socle sur lequel les huit étapes suivantes s'appuient : un projet Laravel qui tourne en local (Laragon) et sur Hostinger, des boutiques, des comptes rattachés à une boutique, un filtre automatique par boutique qui empêche toute fuite entre boutiques, des droits réglables par utilisateur, les réglages communs et le journal d'activité.

**Fin d'étape (SPEC.md)** : le patron crée deux boutiques et un vendeur dans chacune, et chaque vendeur ne voit que sa boutique.

## Objectifs / non-objectifs

- Objectifs : les 8 blocs ci-dessous, avec leurs tests.
- Non-objectifs : catalogue, stock, ventes, caisse (étapes 2 à 8). Dépenses récurrentes de la fiche boutique (étape 5). Déductions du troc (étape 6). Aucun code du blocage à distance.
- Anti-objectifs : une donnée d'une boutique lisible par un gérant ou un vendeur d'une autre boutique ; un nom, une adresse ou un numéro de boutique écrit en dur ; une inscription publique.

## Contraintes

- Laravel 13, PHP 8.3 (local Laragon 8.3.37 ; Hostinger 8.3, réglé par site), MySQL 8.4 local / MySQL Hostinger.
- Hostinger désactive `exec`, `shell_exec`, `proc_open` : files d'attente en base, lancées par cron (`schedule:run`).
- Déploiement comme les autres projets du patron : code dans `domains/<domaine>/app_laravel`, seul `public/` exposé.
- Français, FCFA entiers, `Africa/Abidjan`, mobile d'abord.

## Approches considérées

| Sujet | Options | Choix et raison |
| --- | --- | --- |
| Droits par utilisateur | (a) rôles spatie + droits directs additifs ; (b) droits copiés sur chaque compte à la création ; (c) système maison | **(b)** avec spatie/laravel-permission 8.x : le patron doit pouvoir *retirer* un droit par défaut à une seule personne, ce que (a) ne permet pas ; (c) réinvente le paquet. Le rôle reste une étiquette (et sert aux règles d'appartenance à une boutique). |
| Journal d'activité | spatie/laravel-activitylog v5 (PHP 8.4) ; v4.12 (PHP 8.1+, Laravel 13) ; maison | **v4.12**, avec une colonne `shop_id` ajoutée à sa table et un modèle `Activity` étendu qui porte le filtre boutique. |
| Filtre boutique | (a) global scope + trait sur chaque modèle ; (b) filtre écrit à la main dans chaque requête | **(a)** : impossible d'oublier un filtre, testable une fois pour toutes. |
| Authentification | starter kit Laravel ; connexion écrite à la main | **À la main** (un contrôleur, une vue) : pas d'inscription, pas de réinitialisation par e-mail (le patron réinitialise les mots de passe). Les starter kits Laravel 13 apportent React/Vue/Livewire hors stack. |
| Base de test | SQLite mémoire ; MySQL `nonke_test` | **MySQL** : mêmes contraintes d'unicité, transactions et types qu'en production. |
| Tailwind | v3 (Yakro-tech) ; v4 (défaut Laravel 13) | **v4** via `@tailwindcss/vite`, Alpine.js 3. |

## Design

### 1. Projet
Laravel 13 dans la racine du dépôt (`c:\laragon\www\Nonké`). `.env` : base `nonke`, `APP_LOCALE=fr`, `APP_TIMEZONE=Africa/Abidjan`. `phpunit.xml` pointe sur `nonke_test`. Traductions françaises pour la validation et l'authentification. Un helper `fcfa(int $montant)` et une directive Blade `@fcfa()` affichent « 125 000 FCFA » (espace insécable comme séparateur). Git : branche `etape-1-fondations` depuis `main`.

### 2. Connexion et comptes
- Connexion par **numéro de téléphone ou e-mail** + mot de passe. *Choix du builder* : identifiant = e-mail facultatif + téléphone obligatoire et unique, connexion par téléphone (plus naturel en boutique).
- Limitation : 5 échecs par minute par identifiant + IP (RateLimiter). Session : 120 minutes d'inactivité, cookie sécurisé en production, HTTPS forcé en production.
- `users` : nom, téléphone (unique), e-mail (facultatif, unique), mot de passe, `shop_id` (nul pour le patron), `is_active`, `last_login_at`. Un compte se désactive, ne se supprime pas. Un compte désactivé est déconnecté à sa prochaine requête.
- Commande `php artisan nonke:create-patron` (interactive) pour le premier compte patron. Pas de patron dans les seeders de production.
- Règle : un gérant ou un vendeur a forcément une boutique, le patron jamais. Au plus un gérant actif par boutique (SPEC « un par boutique »).

### 3. Boutiques
- `shops` : nom (défaut « Nonké »), logo (facultatif, disque `public`), ville, adresse, téléphone 1, téléphone 2, préfixe de reçu (unique, 2 à 6 lettres/chiffres majuscules), imprimante ticket 58 mm (libellé), imprimante A5 (libellé), `is_active`, timestamps.
- Écrans patron : liste, création, modification, archivage/réactivation. Aucune suppression.
- Aucune boutique en dur : les trois boutiques de départ se créent par l'écran.

### 4. Filtre par boutique
- Service `ShopContext` (singleton par requête) :
  - gérant / vendeur : boutique = `user.shop_id`, non modifiable ;
  - patron : boutique choisie en session (`selected_shop_id`), ou `null` = toutes.
- Trait `BelongsToShop` sur chaque modèle propre à une boutique : global scope `where shop_id = contexte` quand le contexte a une boutique ; aucun filtre pour le patron en vue « toutes ». À la création, `shop_id` est rempli depuis le contexte ; création refusée (exception) si le contexte n'a pas de boutique. Un gérant ou un vendeur ne peut jamais écrire un `shop_id` différent du sien (forcé par le trait).
- Hors requête HTTP (console, files d'attente), le contexte est vide et le scope ne filtre pas ; les tâches qui travaillent pour une boutique fixent le contexte explicitement.
- Sélecteur de boutique dans l'en-tête, visible du patron seul : liste des boutiques actives + « Toutes les boutiques ». Route `POST /boutique-consultee`.
- Modèles concernés dès l'étape 1 : `Activity` (journal). Les étapes suivantes ajoutent le trait à devices, products, sales, etc.

### 5. Rôles et droits
- Rôles spatie : `patron`, `gerant`, `vendeur`.
- 18 droits, un par ligne du tableau « Rôles, permissions et écrans » de SPEC.md, avec des noms techniques stables (`ventes.vendre`, `marges.voir`, `remises.accorder`, `remises.valider`, `prix.fixer_occasion`, `prix.fixer_neuf`, `reparations.saisir_cout`, `credits.creer`, `ventes.annuler`, `caisse.sortie`, `depenses.approuver`, `caisse.compter_cloturer`, `caisse.verifier`, `rapports.voir`, `sav.valider`, `transferts.valider`, `inventaires.faire`, `parametres.gerer`) et un libellé français.
- Valeurs par défaut par rôle dans un fichier de config `config/nonke_permissions.php` (source unique, lue par le seeder et par la création de compte).
- À la création d'un compte : rôle assigné, droits par défaut du rôle copiés en droits directs. Le patron coche/décoche ensuite chaque droit sur la fiche du compte. Les vérifications passent par `$user->can('...')` (Gate).
- Le patron a tous les droits en permanence (Gate::before), quelles que soient ses cases.
- Le seeder des rôles et droits est idempotent (exécutable en production).

### 6. Réglages communs
- `settings` : clé, valeur (JSON), timestamps. Service `Settings` avec lecture typée et cache (vidé à chaque écriture).
- Valeurs de départ (seeder idempotent) : `remise_plafond_pct` = 5, `credit_acompte_min_pct` = 40, `credit_duree_max_mois` = 3, `penalite_type` = `pourcentage`, `penalite_valeur` = 1, `penalite_rythme` = `mois`, `penalite_grace_jours` = 2, `penalite_plafond` = null, `transfert_alerte_heures` = 24.
- Écran réservé au droit `parametres.gerer`, avec validation (pourcentages 0–100, entiers positifs).

### 7. Journal d'activité
- spatie/laravel-activitylog 4.12, table `activity_log` + colonnes `shop_id` (nullable, index avec `created_at`) et `ip_address`.
- Modèle `App\Models\Activity` étendu (trait `BelongsToShop` avec `shop_id` nullable : une action du patron en vue « toutes » est enregistrée avec `shop_id` nul).
- Journalisé dès l'étape 1 : création/modification/archivage de boutique, création/modification/désactivation de compte, changement de droits (avant/après), changement de réglage (avant/après), changement de boutique consultée par le patron, connexion réussie, connexion refusée.
- Écran « Journal » (patron) : liste paginée, filtres par date, utilisateur, boutique.

### 8. Mise en page et couleurs
- Mobile d'abord : en-tête bleu (nom de la boutique consultée, sélecteur pour le patron), menu en bas d'écran (Accueil, et les entrées que les droits ouvrent), boutons hauts de 48 px minimum. À partir de `lg`, barre latérale.
- Couleur principale définie une seule fois (variable CSS / thème Tailwind) : proposition `#1D4ED8`, à valider à l'écran en fin d'étape. Fond blanc.
- Écrans de l'étape : connexion, accueil (nom de la boutique, rôle, raccourcis), boutiques, comptes et droits, réglages, journal.

## Tests automatiques (PHPUnit, base `nonke_test`)

1. Un vendeur de la boutique A ne lit aucune donnée de la boutique B (journal et modèle de test portant le trait).
2. Le patron voit tout en vue « toutes », seulement la boutique choisie sinon.
3. Un gérant ou un vendeur ne peut ni choisir une autre boutique, ni écrire une donnée avec un autre `shop_id`.
4. Création refusée pour le patron en vue « toutes » sur un modèle propre à une boutique.
5. Un droit retiré bloque l'action (403), un droit ajouté l'ouvre.
6. Un vendeur n'accède ni aux boutiques, ni aux comptes, ni aux réglages, ni au journal.
7. Connexion limitée après 5 échecs ; compte désactivé refusé et déconnecté.
8. Chaque changement de réglage et de droit est inscrit au journal avec avant/après.
9. Validation : gérant/vendeur sans boutique refusé ; deux gérants actifs dans une même boutique refusés ; préfixe de reçu unique.
10. `fcfa()` formate correctement (0, 1 000, 125 000, négatif).

## Laissé au builder

Noms de classes et de routes, découpage des contrôleurs, détail des vues, messages de validation. Toute question qui changerait ce qui est construit revient au patron.
