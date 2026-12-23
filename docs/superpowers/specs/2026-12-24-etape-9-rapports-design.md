# Étape 9 : rapports, évolution de l'activité et exports — design

Rédigé et validé le 23 décembre 2026, avec un ajout du patron à la validation : l'évolution du stock.

## Intention

Le patron doit pouvoir répondre à deux questions sans calculatrice : **où en est-on ?** (les six rapports de la SPEC) et **où va-t-on ?** (la partie « Évolution », demandée le 23 déc. 2026, pour prendre de bonnes décisions).

**Fin d'étape (SPEC.md)** : chaque chiffre recoupe la caisse et le stock, boutique par boutique et au total.

## Décisions validées

1. **Bénéfice d'un crédit** : compté en entier le jour où le téléphone est remis, avec le reste dû affiché à côté.
2. **Annulation, remboursement, échange** : comptés à leur propre date, comme en caisse. Un mois passé ne change plus.
3. **Bénéfice sur ventes** = prix de vente − prix de revient − réparations SAV, avant les dépenses. Accessoires sur leur propre ligne.
4. **Résultat estimé** (page Évolution) = bénéfice sur ventes + pénalités de retard encaissées − dépenses payées par la caisse ± écarts de caisse. Ce n'est pas un résultat comptable : une dépense payée hors caisse n'y est pas.
5. **Page « Évolution »** : contenu et signaux décrits plus bas, stock compris.

## Objectifs, non-objectifs, anti-objectifs

- **Objectifs** : six rapports filtrables, page Évolution, tableau de bord regroupé, comparaison des boutiques, exports PDF et Excel en tâche de fond, un test de recoupement par chiffre.
- **Non-objectifs** : comptabilité générale, TVA, bilan ; prévisions chiffrées ; envoi automatique de rapports ; liste des appareils présents à une date passée ; test de charge complet (étape 10).
- **Anti-objectifs** : un chiffre différent entre l'écran, le PDF et l'Excel ; un gérant qui lit une autre boutique, même par un export ; un bénéfice visible sans le droit de voir les marges ; un signal d'alerte tiré de trois ventes.

## Approches considérées

| Sujet | Options | Choix |
| --- | --- | --- |
| Calcul | A. à la demande, par requêtes d'agrégation ; B. totaux préparés chaque nuit | **A** : toujours à jour, recoupe la caisse. B seulement si l'étape 10 montre des lenteurs. |
| Évolution | A. septième écran à part ; B. courbes dispersées dans chaque rapport | **A** : une seule page pour décider, qui renvoie vers les rapports détaillés. |
| Graphiques | A. SVG produit par Blade ; B. bibliothèque JavaScript | **A** : léger sur téléphone, imprimable, sans dépendance. |
| Excel | `maatwebsite/excel` 3.1 (prévu par la SPEC) ou `openspout` | **maatwebsite/excel** : compatible Laravel 13 et PHP 8.3. La version actuelle d'openspout exige PHP 8.4. |

## Architecture

- `app/Support/Reports/` : une classe par rapport. Entrée : `ReportFilters` (boutiques, période, filtres propres, déjà validés). Sortie : totaux, colonnes et lignes. L'écran pagine les lignes ; les exports les lisent toutes.
- **Boutiques toujours explicites.** `ReportFilters` contient la liste des identifiants, jamais « toutes » implicite. Un gérant reçoit la sienne, quoi qu'il envoie. C'est indispensable en tâche de fond, où le filtre automatique ne connaît pas l'utilisateur et laisserait tout passer.
- `ProfitEvents` : source unique du bénéfice, utilisée par le rapport, la comparaison et l'Évolution. Chaque ligne a une date, une boutique, un vendeur, un article, un prix, un coût :

| Événement | Date | Effet |
| --- | --- | --- |
| Vente payée, troc, crédit remis | `sales.paid_at` | + prix de la ligne après remise, − coût copié |
| Vente annulée, rétractation | `sales.cancelled_at` | inverse des lignes non rendues en SAV |
| Remboursement SAV | clôture du SAV | inverse de l'article rendu |
| Échange SAV | clôture du SAV | inverse de l'article rendu ; + prix d'origine et compléments, − coût du remplaçant |
| Réparation SAV | clôture du SAV | − coût de la réparation |

- Une vente ensuite annulée garde sa ligne à sa date de vente et gagne une ligne inverse à sa date d'annulation. Un troc compte le prix entier du téléphone cédé ; le téléphone repris donne son propre bénéfice à sa revente.
- Un changement ultérieur de prix d'achat ne modifie pas un bénéfice passé (SPEC : coût copié sur la ligne).

## Droits

| Écran | Droit |
| --- | --- |
| Tous les rapports | `rapports.voir` |
| Bénéfice, comparaison, Évolution, Achats et qualité | `rapports.voir` **et** `marges.voir` |
| Dettes fournisseurs | `rapports.voir` et `SupplierAccess::seesAmounts()` |
| Prix de revient et valeur du stock | colonnes masquées sans `marges.voir`, à l'écran et dans les fichiers |

Un gérant ou un vendeur qui a le droit voit seulement sa boutique, sans sélecteur. Le patron choisit une, plusieurs ou toutes les boutiques, archivées comprises. Le choix de départ suit la boutique qu'il consulte.

Menu : une entrée « Rapports ». La page d'accueil des rapports les liste, « Évolution » en tête.

## Les six rapports

**1. Caisse du jour** (une date, utilisateur)
- Par boutique, lieu (tiroir, coffre) et moyen : solde au début du jour, entrées, sorties, solde à la fin.
- Lignes par type : ventes, acomptes, échéances, remboursements, dépenses, réparations ; paiements fournisseur, annulations et remboursements d'avoir à part ; collecte ; ajustements.
- Passages tiroir ↔ coffre et écarts sur des lignes séparées, ni entrée ni sortie. Règle vérifiée : début + entrées − sorties ± passages ± écarts = fin.
- Écart des clôtures terminées ce jour : attendu, compté, différence, note, qui a compté, vérifié et clôturé.
- Avec un filtre utilisateur, seules ses lignes sont montrées et les soldes disparaissent, car ils n'auraient plus de sens.

**2. Bénéfice par téléphone** (période, neuf ou occasion, vendeur, fournisseur)
- IMEI, modèle, fournisseur ou « Troc », événement, date, prix de revient, prix de vente, bénéfice, reste dû si crédit.
- Total des téléphones, puis total des accessoires sur une ligne, puis total général. Avec un filtre état ou fournisseur, la ligne accessoires disparaît.

**3. Stock et alertes** (statut, catégorie) — situation du moment
- Appareils par statut, nombre et valeur ; liste avec ancienneté en jours depuis l'entrée dans la boutique actuelle, les plus anciens d'abord.
- Accessoires au seuil d'alerte ou en dessous, comme dans le stock.

**4. Trocs et dettes** (période, client, statut)
- Trocs de la période : téléphone cédé, téléphone repris, prix de reprise, complément, statut.
- Dettes du moment, par client et boutique : reste sur le prix, pénalités, total, échéances en retard, jours de retard, mise en demeure. La période ne s'applique pas aux dettes, et l'écran le dit.

**5. Dettes fournisseurs** (fournisseur, état) — situation du moment
- Par fournisseur et boutique : solde, à payer sous 7 jours, sous 30 jours, en retard et jours de retard, avoir disponible. Dette et avoir ne se compensent pas entre boutiques. Total = somme du grand livre.

**6. Achats et qualité par fournisseur** (période, fournisseur, neuf ou occasion)
- Sur les factures datées de la période : montant acheté, nombre d'appareils et d'accessoires.
- Parmi ces appareils : renvoyés au fournisseur (envois annulés exclus) et taux de retour, avoirs obtenus, bénéfice de ceux déjà vendus.
- Avec le filtre neuf ou occasion, les accessoires ne sont pas comptés.

**Comparaison des boutiques** (période) : ventes, téléphones vendus, bénéfice, trocs, crédits accordés, par boutique et au total.

## Évolution de l'activité

Filtres : boutiques et période. La période fixe les chiffres comparés et le pas des courbes :

| Période | Comparée à | Courbes |
| --- | --- | --- |
| Ce mois-ci (choix de départ) | mois précédent, même nombre de jours | 12 mois |
| Mois dernier | mois d'avant, en entier | 12 mois |
| Cette semaine (dès lundi) | semaine précédente, même nombre de jours | 12 semaines |
| 30 derniers jours | 30 jours d'avant | 30 jours |

**Comparaison juste.** Une période en cours se compare au même nombre de jours : du 1er au 12 décembre contre du 1er au 12 novembre. L'écran écrit les dates comparées. Sans données avant, il écrit « Pas encore de comparaison », jamais « +100 % ».

**1. L'essentiel** : cinq chiffres avec leur évolution : ventes, bénéfice sur ventes, résultat estimé, dette des clients (dont en retard), dette aux fournisseurs.

**2. Courbes**, une question par graphique, avec le tableau des valeurs sous chacune :

| Question | Montré |
| --- | --- |
| Vend-on plus ? | Montant des ventes ; nombre de téléphones, comptant, troc et crédit |
| Gagne-t-on plus ? | Bénéfice sur ventes, dépenses, résultat estimé ; marge en % |
| L'argent rentre-t-il ? | Encaissé auprès des clients, net des remboursements |
| Les dettes grossissent-elles ? | Dette des clients (hors pénalités) et dette aux fournisseurs à la fin de chaque pas |
| Le stock suit-il les ventes ? | Appareils en boutique et valeur du stock (appareils et accessoires) à la fin de chaque pas ; entrées, sorties par vente, transferts, retours fournisseur et pertes |

**3. Ce qui marche, ce qui bloque**
- Les 10 modèles qui rapportent le plus : nombre vendu, bénéfice, stock restant.
- Les modèles qui dorment : appareils vendables en stock depuis plus de 60 jours, nombre et valeur au prix de revient.
- Boutiques et vendeurs : ventes, bénéfice, évolution.
- Pertes de stock de la période : téléphones déclarés perdus et écarts d'inventaire des accessoires. Affichées à part, hors du résultat estimé.

**4. À surveiller** : phrases simples, avec le chiffre et un lien vers le rapport. Aucun signal si tout va bien.

| Signal | Condition |
| --- | --- |
| Les ventes baissent | −10 % ou plus, avec au moins 10 ventes dans la période précédente |
| La marge baisse | −3 points ou plus, même minimum de ventes |
| Les dépenses montent plus vite que le bénéfice | dépenses +10 % ou plus, et hausse supérieure à celle du bénéfice |
| Les retards pèsent | 20 % ou plus de la dette des clients est en retard |
| Un modèle qui se vend va manquer | au moins 3 vendus en 30 jours, et stock pour moins de 7 jours à ce rythme |
| De l'argent dort | 20 % ou plus de la valeur du stock d'appareils a plus de 60 jours |
| Le stock grossit plus vite que les ventes | valeur du stock +20 % ou plus sur la période, ventes en hausse de moins de 10 %, même minimum de ventes |
| Une boutique décroche | bénéfice en baisse de 20 % ou plus, même minimum de ventes |

Les signaux constatent, ils ne décident pas : la page n'affirme jamais la cause. Le seuil de 60 jours est un réglage du patron (`stock_dormant_jours`) ; les autres sont des constantes, à ajuster après l'essai.

**Reconstituer le passé** : la dette des clients à une date vient des contrats signés, des paiements répartis par date et des fins de crédit ; celle des fournisseurs, du grand livre. Elle est donc exacte, sans copie quotidienne à conserver. La part « en retard » n'est donnée qu'à aujourd'hui.

**Stock passé** : le nombre d'appareils et d'accessoires vient des mouvements de stock, il est exact. Un appareil compte dans sa boutique de son entrée à sa sortie ; réservé, en transit, chez le fournisseur ou perdu, il n'y est plus. Sa valeur est son prix de revient à la sortie, ou celui d'aujourd'hui s'il est encore là : une réparation compte donc dès l'entrée. La valeur des accessoires part de celle d'aujourd'hui et remonte les mouvements : elle est exacte aujourd'hui, à quelques francs d'arrondi près dans le passé.

## Tableau de bord regroupé

Quand le patron consulte « Toutes les boutiques », la liste des boutiques devient une ligne par boutique : ventes du jour (nombre et montant), tiroir et coffre, crédits en retard, accessoires sous le seuil, transferts en transit et en alerte. S'ajoutent la tuile « À payer aux fournisseurs » et un lien « Évolution ». Le bouton « Consulter » reste.

## Exports

- Boutons « PDF » et « Excel » sur chaque rapport et sur l'Évolution, avec les filtres affichés. La demande crée une ligne `report_exports` : auteur, rapport, format, boutiques et filtres figés, état (`en_attente`, `pret`, `echec`), chemin, expiration.
- La tâche refait le calcul avec les droits de l'auteur relus à ce moment. Un droit retiré ou un compte désactivé fait échouer l'export. Le téléchargement revérifie les droits et la boutique.
- Page « Mes exports » : l'état se met à jour seul, puis le bouton « Télécharger » apparaît. Fichiers sur le disque privé, visibles de l'auteur seul, supprimés après 7 jours. Un échec dit quoi faire et propose de relancer.
- Double envoi : le jeton du formulaire évite deux fichiers (`FormReplayTest`).
- PDF limité à 1 000 lignes et Excel à 20 000, pour la mémoire du serveur ; au-delà, l'écran demande de réduire la période. Excel : montants en nombres, dates en dates, textes jamais interprétés comme des formules.
- Chaque fichier porte le nom du rapport, les boutiques, les filtres, la date et l'auteur.
- **Hostinger** : une seule tâche cron par minute, `schedule:run`, qui traite la file puis s'arrête et supprime les fichiers expirés. `proc_open` y est désactivé : le planificateur appelle donc le traitement dans le même processus, sans lancer de commande externe.

## Données

- `sale_items` et `after_sales` copient l'état (neuf ou occasion) et la facture d'achat de l'appareil au moment de la vente ou de l'échange : la fiche change ensuite (un appareil rendu devient « occasion », un IMEI racheté change de facture) et ne doit pas modifier un rapport passé.
- Nouvelle table `report_exports` (non liée à une boutique : `shop_ids` en JSON, accès limité à l'auteur).
- Index à ajouter, après mesure par `EXPLAIN` : `sales (shop_id, cancelled_at)`, `after_sales (shop_id, closed_at)`, `credit_plans (shop_id, signed_at)`, `cash_movements (shop_id, type, created_at)`, `supplier_ledger_entries (shop_id, created_at)`.
- Nouveau réglage `stock_dormant_jours` (60).

## Tests

- **Recoupements**, par boutique et au total : caisse du jour = registre et clôture ; encaissé de l'Évolution = lignes de caisse ; bénéfice = lignes de vente moins retours ; stock = appareils et quantités ; dettes clients = `CreditPlan::owed()` ; dettes fournisseurs = grand livre ; somme des mois = total de l'année.
- **Dates** : vente de novembre annulée en décembre, novembre inchangé ; minuit et fin de mois ; période en cours comparée au même nombre de jours.
- **Cloisonnement** : un gérant de A ne lit jamais B par l'écran, l'URL, l'export en tâche de fond ou un lien de téléchargement.
- **Droits** : aucune marge sans `marges.voir`, à l'écran et dans les fichiers.
- **Signaux** : chaque seuil juste en dessous et juste au-dessus ; aucun avec trop peu de ventes.
- **Fichiers** : contenu relu, mêmes totaux qu'à l'écran, limite PDF, expiration, échec, double envoi.
- **Vitesse** : sur une base jetable de 10 boutiques et 50 000 ventes, chaque écran en moins de 2 secondes.
- **Scénario de fin d'étape** : deux boutiques sur deux mois, avec comptant, troc, crédit, annulation, SAV, achats et clôtures ; tout tombe juste au franc.
- **Edge** à 375 px : six rapports, Évolution, tableau de bord, exports.

## Limites connues

- Le résultat estimé ignore les dépenses payées hors caisse. Un loyer payé par la banque n'y figure pas.
- Les ajustements de caisse du patron ne comptent pas dans le résultat estimé : on ne sait pas quelle erreur ils corrigent. Ils figurent dans la caisse du jour.
- Un crédit que le client ne paiera jamais reste dans le bénéfice : il n'existe pas encore de passage en perte. Le reste dû et les retards sont donc affichés à côté.
- Les accessoires perdus pendant un transfert n'ont pas de quantité dans leur trace : ils ne sont pas chiffrés dans les pertes.
- L'Évolution devient utile après deux périodes de données, et la comparaison avec l'année précédente viendra quand il y aura une année d'historique.
- Mesure du 23 déc. 2026 (10 boutiques, 50 000 ventes sur deux ans, MySQL local) : tous les écrans sous 2 secondes, sauf l'Évolution sur 12 mois de toutes les boutiques (environ 2,6 s). Un PDF de 1 000 lignes prend 22 s et 260 Mo, un Excel de 19 000 lignes 48 s et 210 Mo. À remesurer sur Hostinger à l'étape 10.
- La SPEC place le test de charge à l'étape 9 dans un passage et à l'étape 10 dans le plan : il reste à l'étape 10, la SPEC sera corrigée.

## Laissé au builder

Routes, vues, classes, mise en page dans le style existant, textes, données d'essai (deux mois d'historique pour que l'Évolution se voie), mise à jour de CLAUDE.md et report des décisions dans SPEC.md.
