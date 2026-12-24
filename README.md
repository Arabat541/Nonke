# Nonké

Application de gestion pour un réseau de boutiques de téléphones en Côte d'Ivoire : vente au comptant, troc avec complément en argent et vente à crédit. Une seule application sert toutes les boutiques ; chacune a son stock, ses ventes et sa caisse.

L'interface est en français, pensée d'abord pour le téléphone. Les montants sont en FCFA, sans décimales.

## Fonctions

- **Stock** : appareils suivis un par un par IMEI, accessoires par quantité, transferts entre boutiques, inventaires.
- **Ventes** : vente au comptant, remise plafonnée avec validation, garantie, ticket 58 mm et reçu PDF.
- **Troc** : formulaire d'état, prix de reprise suggéré, complément payé par le client.
- **Crédit** : acompte, échéancier, contrat PDF, retards et pénalités.
- **Caisse** : tiroir et coffre, dépenses, clôture en trois temps (comptage, vérification, clôture).
- **SAV** : réparation, échange ou remboursement sous garantie.
- **Fournisseurs** : factures, dettes, paiements, retours et avoirs.
- **Rapports** : bénéfice, stock, dettes, évolution de l'activité, exports PDF et Excel.

Trois rôles : le **patron** voit toutes les boutiques ; le **gérant** et le **vendeur** ne voient que la leur. Le patron règle les droits de chaque compte.

## État du projet

Le code des dix étapes est écrit. Il reste la mise en service : hébergement, sauvegarde externe, puis deux semaines d'essai ([mode d'emploi](docs/mise-en-service.md), [guide de la boutique](docs/guide-boutique.md)). L'application n'est pas encore utilisée en boutique.

## Technique

Laravel 13, PHP 8.3, MySQL 8.4, Blade, Alpine.js 3, Tailwind CSS 4 et Vite.

## Installation locale

Il faut PHP 8.3, Composer, Node.js 22 et MySQL 8.4.

1. Créer deux bases MySQL vides, `nonke` pour l'application et `nonke_test` pour les tests :

   ```sql
   CREATE DATABASE nonke;
   CREATE DATABASE nonke_test;
   ```

2. Installer les dépendances et préparer la configuration :

   ```sh
   composer install
   npm install
   cp .env.example .env
   php artisan key:generate
   ```

3. Vérifier les lignes `DB_*` du fichier `.env`, puis créer les tables, les droits et les réglages :

   ```sh
   php artisan migrate --seed
   php artisan storage:link
   npm run build
   ```

4. Ajouter les données d'essai (en local seulement, sur une base neuve) :

   ```sh
   php artisan db:seed --class=DemoSeeder
   ```

   Sans données d'essai, créer le premier compte avec `php artisan nonke:create-patron`.

5. Lancer l'application, puis ouvrir <http://localhost:8000> :

   ```sh
   php artisan serve
   ```

Avec les données d'essai, le patron se connecte avec le numéro `0101010101` et le mot de passe `password`.

Les exports de rapports passent par une file d'attente. En local, `php artisan schedule:work` la traite.

## Développement

| Action | Commande |
| --- | --- |
| Lancer tous les tests (base `nonke_test`) | `php artisan test` |
| Lancer une classe ou un test | `php artisan test --filter=Nom` |
| Mettre le code en forme | `php vendor/bin/pint` |
| Recompiler l'interface à chaque changement | `npm run dev` |

Chaque étape a sa branche, ses tests et sa pull request.

## Production

L'hébergement prévu est Hostinger, avec PHP 8.3.

- Seul le dossier `public/` est exposé sur le web.
- Dans `.env` : `APP_ENV=production`, `APP_DEBUG=false` et `SESSION_SECURE_COOKIE=true`.
- Une seule tâche cron, chaque minute : `php artisan schedule:run`. Elle traite aussi la file d'attente.
- `php artisan db:seed` n'installe que les droits et les réglages. Ne jamais lancer `DemoSeeder` en production.
- Le premier compte se crée avec `php artisan nonke:create-patron`.

Ne jamais mettre dans ce dépôt, qui est public, un mot de passe, une clé ou un fichier client.

## Documentation

- [SPEC.md](SPEC.md) : règles métier et décisions validées. En cas de doute, c'est elle qui fait foi.
- [CLAUDE.md](CLAUDE.md) : choix techniques et règles à respecter dans le code (en anglais).
- [Conceptions](docs/superpowers/specs/) et [plans](docs/superpowers/plans/) de chaque étape.
