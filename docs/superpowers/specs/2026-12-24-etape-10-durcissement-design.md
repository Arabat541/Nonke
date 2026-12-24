# Étape 10 : durcissement et mise en service — design et plan

**But** : rendre Nonké sûr, sauvegardé et prêt à être mis en ligne pour l'essai de deux semaines à Abengourou.
**Cadre** : demandé par le patron le 24 déc. 2026 (« compte actuel, avance sur la partie code »). Les choix marqués *(choix technique)* n'ont pas été validés un par un : ils sont à relire dans la PR.

## Ce que cette branche contient, et ce qu'elle ne contient pas

- **Dedans** : revue de sécurité, sauvegarde et restauration, test de charge local, logos, contrôle avant ouverture, guides.
- **Après, avec le patron** : création de l'espace Backblaze, mise en ligne, domaine, essai de restauration sur les vraies données, saisie des fiches réelles, relecture du contrat par un juriste, ARTCI, essai de deux semaines.

## Hébergement

Nonké reste sur le compte Hostinger actuel (décision du patron, 24 déc. 2026). Ce compte porte aussi d'autres sites sous le même utilisateur : un de ces sites piraté pourrait lire les fichiers de Nonké, pièces d'identité comprises. Le risque est connu et accepté. Il pèse sur un choix : la clé qui ouvre les sauvegardes n'est jamais sur le serveur.

## Sauvegarde

| Question | Options | Retenu |
| --- | --- | --- |
| Export de la base | `mysqldump` ; export en PHP | **PHP** : `exec` est désactivé chez Hostinger. Lecture dans une transaction, donc une image cohérente sans bloquer les ventes. |
| Chiffrement | une clé dans le `.env` ; une paire de clés | **Paire** *(choix technique)* : le serveur ne connaît que la clé publique, qui ferme. La clé secrète, qui ouvre, est gardée par le patron hors du serveur. Perdue, les sauvegardes sont illisibles. |
| Photos et contrats | tout renvoyer chaque nuit ; seulement les nouveaux | **Les nouveaux** *(choix technique)* : ces fichiers ne changent jamais. Trente copies complètes coûteraient de plus en plus cher. |
| Conservation de 30 jours | effacement par l'application ; règle Backblaze | **Règle Backblaze** sur `base/`, avec verrou contre l'effacement : un serveur piraté ne peut pas détruire les sauvegardes. `fichiers/` n'a pas de limite, sinon les pièces encore utiles disparaîtraient. |

- Une sauvegarde par jour, dès minuit passé ; en cas d'échec, nouvel essai chaque heure. Chaque essai laisse une ligne dans `backup_runs`.
- L'accueil du patron affiche « Sauvegarde en retard » après 36 heures sans succès.
- Sessions, cache et file d'attente : structure seulement, sans contenu.
- La restauration n'écrit que dans une base vide : elle ne peut pas écraser une base en service.

## Sécurité

- Limite d'essais de connexion par numéro, sans tenir compte de l'adresse IP, en plus de la limite actuelle.
- Changer un mot de passe ferme les autres sessions du compte et s'inscrit au journal. Mots de passe trop simples refusés. Commande de secours si le patron perd le sien.
- En-têtes de sécurité sur toutes les pages, route `storage` privée fermée, pages d'erreur en français.
- Dépendance vulnérable mise à jour.
- Deux tests balaient **toutes** les routes : aucune n'est ouverte sans connexion, aucune ne laisse un gérant lire ou modifier une fiche d'une autre boutique. Une route ajoutée plus tard est couverte d'office.

## Logos

Répartition fixée par le patron le 24 déc. 2026 : logo principal (téléphone bleu, deux flèches) sur la connexion et le contrat ; logo avec slogan sur les tickets (en noir et blanc) et les reçus A5 ; icône carrée pour l'application installée. Le logo d'une fiche boutique passe avant celui par défaut. Les contrats déjà rédigés ne changent pas.

## Tâches

- [x] 1. Sécurité : connexion, sessions, en-têtes, erreurs, balayage des routes.
- [x] 2. Sauvegarde, restauration, alerte.
- [x] 3. Logos, icône, manifeste.
- [x] 4. Test de charge : douze boutiques, deux ans, fournisseurs à crédit ; ventes simultanées.
- [x] 5. `nonke:check`, guides, SPEC, CLAUDE.md, README, suite complète.

## Résultats

Test de charge du 24 déc. 2026 sur un ordinateur de bureau (MySQL local) : 12 boutiques, 60 000 ventes sur deux ans, 6 000 crédits, 3 300 factures fournisseurs, 200 000 lignes de journal.

- 50 écrans mesurés : tous sous 1 seconde, sauf six rapports sur toutes les boutiques (1 à 4 s ; le plus lent est l'Évolution sur 12 mois).
- 8 vendeurs simultanés sur deux boutiques, qui se disputent les mêmes téléphones : aucun blocage, aucun téléphone vendu deux fois, stock et caisse justes.
- Sauvegarde de cette base : 12 s, 8 Mo. Restauration : 56 s, toutes les tables identiques.
- Corrigé grâce au test : soldes de caisse, journal, fiche de vente et dettes des clients.
- Pas encore mesuré chez Hostinger : à refaire là-bas dans une base à part (`tests/Load`) avant de confirmer l'hébergement.
