# Mise en service de Nonké

Pour la personne qui installe et entretient l'application. Suivre les étapes dans l'ordre ; `php artisan nonke:check` dit ce qui manque encore.

## 1. Avant de commencer

À régler par le patron, hors de l'application :

- [ ] Contrat de crédit relu par un juriste ou un notaire (pénalités, défaut, rétractation, durée de conservation des données).
- [ ] Obligations auprès de l'ARTCI vérifiées pour les photos de pièces d'identité ; numéro saisi dans Réglages.
- [x] Nom de domaine : **anonké.com**. Sur le serveur, il s'écrit toujours `xn--anonk-fsa.com` (l'accent n'y est pas accepté).
- [ ] Adresse, numéros, RCCM et compte contribuable de chaque boutique.

## 2. Clés de sauvegarde (sur l'ordinateur du patron, jamais sur le serveur)

```sh
php artisan nonke:backup-keys
```

- La **clé publique** ira dans le `.env` du serveur.
- La **clé secrète** s'imprime et se garde en deux endroits sûrs. Ne l'envoyer par aucun message. **Sans elle, aucune sauvegarde ne peut être relue, par personne.**

## 3. Espace Backblaze B2

1. Créer un compte sur backblaze.com, puis un *bucket* **privé**, avec *Object Lock* activé à la création et une conservation par défaut de 30 jours : même un serveur piraté ne pourra pas effacer les sauvegardes.
2. Règle de cycle de vie personnalisée, **sur le préfixe `base/` seulement** : cacher après 30 jours, supprimer 1 jour après. Ne jamais mettre de règle sur `fichiers/` : les photos et contrats n'y sont envoyés qu'une fois.
3. Créer une clé d'application limitée à ce bucket, en **lecture et écriture** (*Read and Write*), avec *Allow List All Bucket Names*. En écriture seule, la sauvegarde échoue (« not entitled »). Noter le *keyID* et l'*applicationKey* (31 caractères) : elle ne s'affiche qu'une fois.
4. La région se lit dans l'adresse du bucket : `s3.us-west-002.backblazeb2.com` → `us-west-002`.

## 4. Installation chez Hostinger

PHP 8.3 pour le site ; la base est MariaDB 12.3 (la suite de tests y passe aussi). Le code va dans `domains/<domaine>/app_laravel` ; seul `public/` est exposé, par un lien. Ne pas utiliser l'outil de déploiement de Hostinger : il publierait tout le code.

```sh
cd ~/domains/<domaine>
git clone https://github.com/Arabat541/Nonke.git app_laravel
mv public_html .public_html_hostinger && ln -s app_laravel/public public_html
cd app_laravel
composer install --no-dev --optimize-autoloader
cp .env.example .env && chmod 600 .env && php artisan key:generate
```

Dans `.env` :

```ini
APP_ENV=production
APP_DEBUG=false
APP_URL=https://<domaine>
LOG_STACK=daily
LOG_LEVEL=warning
DB_HOST=127.0.0.1        # puis DB_DATABASE, DB_USERNAME, DB_PASSWORD
SESSION_SECURE_COOKIE=true
BACKUP_PUBLIC_KEY=
BACKUP_B2_KEY_ID=
BACKUP_B2_KEY=
BACKUP_B2_REGION=
BACKUP_B2_BUCKET=
```

Le dossier `public/build` n'est pas dans Git : le fabriquer sur l'ordinateur (`npm ci && npm run build`), puis l'envoyer.

```sh
php artisan migrate --force
php artisan db:seed --force          # rôles et réglages seulement, aucune donnée d'essai
ln -s ../storage/app/public public/storage   # storage:link est bloqué chez Hostinger
php artisan nonke:create-patron
php artisan optimize
```

L'extension `sodium`, qui chiffre les sauvegardes, est installée chez Hostinger mais désactivée : l'activer dans la commande avec `-d extension=sodium.so`.

Une seule tâche cron, chaque minute : `/opt/alt/php83/usr/bin/php -d extension=sodium.so /home/<compte>/domains/<domaine>/app_laravel/artisan schedule:run`

Puis :

```sh
php -d extension=sodium.so artisan nonke:backup   # première sauvegarde : lire le message
php -d extension=sodium.so artisan nonke:check    # doit finir par « Prêt. »
```

## 5. Test de restauration (obligatoire avant l'ouverture, puis chaque trimestre)

Sur un ordinateur, jamais sur le serveur en service : la clé secrète y serait exposée.

1. Créer une base **vide** et l'indiquer dans le `.env` local, avec les `BACKUP_B2_*`.
2. `php artisan nonke:restore`, choisir la sauvegarde, taper la clé secrète. Sans accès à Backblaze : télécharger `base/` et `fichiers/` dans un dossier et ajouter `--dossier=<dossier>`.
3. `php artisan migrate --force`, ouvrir l'application, puis comparer avec le serveur : nombre de ventes du jour, solde de la caisse, un crédit, une photo de pièce.
4. Noter la date et le résultat ci-dessous, puis supprimer cette base et ces fichiers : ils contiennent des données clients.

| Date | Sauvegarde testée | Durée | Résultat |
| --- | --- | --- | --- |
| 24 déc. 2026 | première sauvegarde du serveur, avant toute vente (8 Ko) | quelques secondes | 49 tables identiques. Aucune photo à restaurer ce jour-là : à refaire pendant l'essai de deux semaines. |

La commande refuse d'écrire dans une base qui contient déjà des tables.

## 6. Essai de deux semaines à Abengourou

1. Repartir d'une base neuve si des ventes d'essai ont été faites sur le serveur (nouvelle base vide, puis étape 4 depuis `migrate`).
2. Le patron crée la boutique, le gérant et les vendeurs, puis les fiches fournisseurs réelles, les modèles, le stock de départ et les prix ; il fixe les déductions du troc et les réglages.
3. Chaque soir, comparer avec le cahier : ventes, caisse par moyen de paiement, stock. Noter chaque écart et sa cause.
4. Les deux autres boutiques ouvrent après quatorze jours sans écart inexpliqué.

## 7. Mettre à jour

```sh
php -d extension=sodium.so artisan nonke:backup && php artisan down
git pull && composer install --no-dev --optimize-autoloader   # et envoyer le nouveau public/build
php artisan migrate --force && php artisan optimize
php artisan up && php -d extension=sodium.so artisan nonke:check
```

## En cas de problème

| Situation | Que faire |
| --- | --- |
| « Sauvegarde en retard » sur l'accueil du patron | Réglages, en bas : lire la dernière erreur. Puis `php -d extension=sodium.so artisan nonke:backup`. |
| Le patron a perdu son mot de passe | `php artisan nonke:reset-password 07XXXXXXXX` |
| Un téléphone de vendeur est volé | Utilisateurs : changer le mot de passe du compte, ce qui le déconnecte partout. |
| Le site ne répond plus | Lire `storage/logs`. Serveur perdu : étape 4 sur un nouvel hébergement, puis `nonke:restore` depuis un ordinateur et envoi de la base. |
| Clé Backblaze volée | La supprimer chez Backblaze et en créer une autre. Les sauvegardes restent illisibles sans la clé secrète. |

## Limite connue

Nonké partage son compte Hostinger avec d'autres sites (décision du patron, 24 décembre 2026) : un de ces sites piraté pourrait lire les fichiers de Nonké, pièces d'identité comprises. Garder ces sites à jour, et déplacer Nonké sur un hébergement séparé dès que possible.
