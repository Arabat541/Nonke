# Étape 4 — Clients et vente comptant : design

Référence : [SPEC.md](../../../SPEC.md), sections « Règles métier > Vente, Remise, Garantie », « Modèle de données », « Rôles, permissions et écrans », « Fiabilité pendant les coupures ». S'appuie sur le stock des étapes 2 et 3 ([design 2](2026-12-19-etape-2-catalogue-stock-design.md), [design 3](2026-12-19-etape-3-transferts-inventaire-design.md)).

## Intention

Permettre au vendeur, debout devant le client, de vendre un ou plusieurs articles en quelques gestes : panier, remise plafonnée, garantie, paiement complet, reçu imprimé. Sans jamais vendre deux fois un IMEI, ni enregistrer deux fois une vente après une coupure, et en laissant une trace de chaque remise et de chaque annulation.

**Fin d'étape (SPEC.md)** : une vente complète imprimée, stock à jour.

## Objectifs / non-objectifs / anti-objectifs

- Objectifs : fiches clients communes, nouvelle vente (appareils par IMEI, accessoires par quantité), remise sur le total plafonnée avec mise en attente et validation à distance, garantie en jours, paiement complet en une ou plusieurs parts (espèces, mobile money saisi à la main), reçu ticket 58 mm et PDF A5, annulation avec motif, liste et fiche des ventes, tests de chaque règle.
- Non-objectifs : acompte, réservation ou solde dû hors crédit (**décision du patron : paiement complet seulement**) ; vente à crédit et fiche client complète avec pièce d'identité (étape 7) ; troc (étape 6) ; écrans de caisse, sorties, clôture et SAV (étape 5) ; rapports (étape 8).
- Anti-objectifs : un IMEI vendu deux fois, ou vendu alors qu'il est réservé, en transit, perdu, sans prix ; une vente en double après un double clic ou un rechargement ; une remise au-dessus du plafond encaissée sans validation ; un prix de revient visible sans `marges.voir` ; une vente supprimée ; une quantité d'accessoire différente de la somme de ses mouvements ; un bénéfice passé modifié par un changement de prix.

## Décisions du patron (cette étape)

1. **Paiement complet seulement.** Pas d'acompte ni de solde dû dans une vente comptant. Le paiement peut être fait en plusieurs parts (espèces + mobile money, par exemple) dont la somme égale exactement le total.
2. **Remise au-dessus du plafond : vente en attente dans l'app, validée à distance.** Le vendeur enregistre la vente sans encaisser ; le gérant de la boutique ou le patron accepte ou refuse depuis son propre appareil ; le vendeur encaisse ensuite.
3. **Le stock bouge dès la mise en attente** (approche (a) ci-dessous).
4. **Ventes pendant un inventaire : permises, et l'app corrige le résultat toute seule** à la validation (voir la section dédiée ; retouche des actions d'inventaire de l'étape 3).
5. Déroulé validé tel que proposé : client obligatoire pour un appareil, facultatif pour des accessoires seuls ; remise sur le total répartie sur les lignes ; reçu numéroté par boutique ; annulation par le patron (droit `ventes.annuler`), motif obligatoire, remboursement enregistré par moyen de paiement.

## Approches considérées

| Sujet | Options | Choix et raison |
| --- | --- | --- |
| Articles d'une vente en attente | (a) le stock bouge à la mise en attente : appareil « réservé », accessoires sortis, retour en stock si abandon ; (b) le stock ne bouge qu'à l'encaissement, disponibilité calculée en retirant les ventes en attente | **(a)**, choisi par le patron : les transferts et l'inventaire de l'étape 3 n'acceptent déjà que les statuts `en_stock`/`pret_a_vendre`, un appareil réservé est donc exclu partout sans toucher à leur code. (b) obligerait chaque contrôle de stock à soustraire les réservations ; un oubli = un IMEI vendu deux fois. Coût de (a) : une vente abandonnée laisse une sortie et un retour dans l'historique. |
| Acompte | (a) paiement complet ; (b) réservation avec solde dû | **(a)**, choisi par le patron : l'acompte n'existe que dans le crédit encadré de l'étape 7. |
| Vente pendant un inventaire | (a) bloquer les ventes ; (b) vendre, la validation corrige d'après les mouvements postérieurs au comptage ; (c) avertissement seul, écart accepté | **(b)**, choisi par le patron : un comptage peut durer ou être repris plus tard, la boutique continue de vendre et le résultat reste juste. (a) arrête la vente ; (c) fausse le stock. |
| Validation d'une remise hors plafond | (a) mise en attente, validation à distance ; (b) mot de passe du gérant sur l'écran du vendeur | **(a)**, choisi par le patron : marche quand le gérant est absent, aucun mot de passe tapé devant des tiers. |

## Design

### Données

- `DeviceStatus::Reserve` (`reserve`, « Réservé ») : appareil d'une vente en attente. Pas dans `sellable()`, donc refusé par les transferts, les corrections et absent des appareils attendus d'un inventaire (voir « Inventaire » plus bas).
- `customers` (commune, **sans** `BelongsToShop`) : `name`, `phone` (10 chiffres normalisés par `Phone::normalize`, **unique**), `address` (nullable), `level` (`simple` | `complete`, `simple` à cette étape), `origin_shop_id` (boutique de l'utilisateur qui crée ; pour le patron, la boutique consultée ou null en vue « toutes »), `archived_at` (nullable), timestamps. Index sur `name`. Les colonnes de pièce d'identité et de personne de référence viendront à l'étape 7. Journal via activitylog (création, changement de nom, numéro, adresse), rangé sous `shop_id` null (fiche commune), choix du builder.
- `sales` (`BelongsToShop`) : `customer_id` (nullable), `seller_id` (utilisateur qui crée la vente), `status` (enum `SaleStatus` : `en_attente`, `refusee`, `a_encaisser`, `payee`, `abandonnee`, `annulee`), `number` (nullable jusqu'à l'encaissement, unique ; voir « Numérotation »), `subtotal` (somme des prix de vente des lignes), `discount` (montant FCFA, ≥ 0), `total` (= subtotal − discount), `discount_by` (utilisateur qui a saisi la remise), `warranty_days` (≥ 0), `validated_by`/`validated_at`, `refused_by`/`refused_at`/`refusal_note` (nullable), `paid_at`, `abandoned_by`/`abandoned_at`, `cancelled_by`/`cancelled_at`/`cancellation_reason`, `idempotency_key` (unique), timestamps. Index (`shop_id`, `status`), (`shop_id`, `paid_at`), (`customer_id`).
- `sale_items` : `sale_id`, `item_type`/`item_id` (`device` ou `product`, morph existants), `quantity` (1 pour un appareil), `unit_price` (prix de vente copié à la création), `discount_share` (part de la remise portée par la ligne, total de la ligne), `line_total` (= unit_price × quantity − discount_share), `unit_cost` (prix de revient copié : appareil = `acquisition_cost + repair_cost` ; accessoire = `average_cost`), `previous_status` (appareil : statut avant réservation/vente, rendu à l'abandon ou à l'annulation), `label` (modèle ou accessoire, et IMEI, copiés pour le reçu).
- `payments` (`BelongsToShop`) : `sale_id` (nullable : l'étape 7 ajoutera `installment_id`), `kind` (`encaissement` | `remboursement`), `method` (`especes` | `mobile_money`), `network` (`orange` | `mtn` | `moov` | `wave`, obligatoire pour le mobile money), `reference` (obligatoire pour le mobile money, à l'encaissement), `amount` (entier > 0), `user_id`, `created_at`. Index (`shop_id`, `created_at`). Ajout seulement, comme les mouvements de stock (refus de mise à jour et de suppression). L'étape 5 construira la caisse à partir de ces lignes ; aucune table de caisse à cette étape.

**Répartition de la remise** (choix du builder, nécessaire au futur rapport « bénéfice par téléphone ») : au prorata du total de chaque ligne, arrondi à l'entier inférieur, le reste des arrondis ajouté à la ligne au plus gros total. La somme des `discount_share` égale toujours `discount`.

### Règles de la vente

- **Boutique** : celle de l'utilisateur ; le patron vend dans la boutique qu'il consulte. En vue « toutes les boutiques », l'écran lui demande d'en choisir une d'abord (comme les transferts).
- **Appareil** : par IMEI exact, de la boutique, statut `en_stock` ou `pret_a_vendre`, avec un prix de vente (un appareil neuf sans prix est refusé avec le message « prix à enregistrer par le patron »). Un IMEI d'une autre boutique, vendu, réservé, en transit ou perdu est refusé sans dire où il se trouve. Une seule fois dans le panier.
- **Accessoire** : ligne de stock de la boutique avec un prix de vente, quantité ≤ quantité en stock (vérifiée sous verrou).
- **Client** : obligatoire si le panier contient un appareil ; facultatif sinon. Un client archivé ne peut pas être choisi.
- **Remise** : montant saisi sur le total (l'écran affiche aussi le pourcentage). Remise > 0 exige `remises.accorder`. Remise ≤ total. Plafond = `remise_plafond_pct` % du `subtotal`. Remise ≤ plafond → vente encaissée tout de suite. Remise > plafond → vente `en_attente` (voir plus bas), **sauf si l'auteur a lui-même `remises.valider`** (gérant, patron) : la vente est alors validée par lui d'office et encaissée tout de suite, avec la trace au journal (choix du builder : il pourrait de toute façon valider la vente d'un vendeur).
- **Garantie** : `warranty_days` saisi à chaque vente, 0 = sans garantie. Valeur proposée par défaut : 0 (choix du builder ; le vendeur la tape). Date de fin = date d'encaissement + jours, imprimée sur le reçu.
- **Paiement** : une ou plusieurs parts ; somme des parts = `total` exactement, sinon refus. Mobile money : réseau et référence obligatoires. Un total à 0 (remise de 100 % validée) est accepté sans part de paiement (choix du builder).
- **Inventaire ouvert dans la boutique** : la vente reste possible, sans blocage ; la validation de l'inventaire en tient compte (voir « Inventaire : vendre pendant le comptage »).

### Actions (dans `app/Actions/Sales`, une transaction, `lockForUpdate`, comme `app/Actions/Stock`)

Chacune lève `StockRuleViolation` (champ => message) sur une règle non respectée et expose un `allowed()` statique utilisé par les contrôleurs et les vues.

1. **RecordSale** (`ventes.vendre`) : reçoit boutique, lignes, client, remise, garantie, parts de paiement, jeton. Jeton déjà utilisé → renvoie la vente existante sans rien écrire. Verrouille les appareils et lignes d'accessoires, contrôle les règles, copie prix et coûts, répartit la remise.
   - Sous le plafond (ou auteur avec `remises.valider`) : statut `payee`, `number` attribué, `paid_at`, appareils → `vendu`, accessoires → quantité retirée, mouvement `vente` par ligne (−1 / −n, `unit_cost`, document = la vente), paiements `encaissement` écrits.
   - Au-dessus du plafond : statut `en_attente`, sans paiement ni numéro ; appareils → `reserve` ; accessoires → quantité retirée ; mouvement `vente` par ligne (motif « vente en attente de validation »). Les parts de paiement saisies ne sont pas enregistrées (elles le seront à l'encaissement).
2. **ReviewDiscount** (`remises.valider`, gérant de la boutique de la vente ou patron, statut `en_attente`) : *accepter* → `a_encaisser`, `validated_by/at` ; *refuser* → `refusee`, note facultative. Le stock ne bouge pas.
3. **ChangeDiscount** (vendeur de la boutique, `ventes.vendre`, statut `refusee` ou `en_attente`) : nouvelle remise ; ≤ plafond → `a_encaisser` ; > plafond → de nouveau `en_attente` (validation précédente effacée). Répartition recalculée sur les lignes. Choix du builder : seule la remise change, pas les articles (pour changer d'articles, on abandonne et on refait la vente).
4. **CollectSale** (`ventes.vendre`, boutique de la vente, statut `a_encaisser`) : parts de paiement (somme = total), `number`, `paid_at`, appareils `reserve` → `vendu`, paiements écrits. Pas de nouveau mouvement de stock (déjà écrit à la mise en attente). Statut déjà `payee` → renvoie la vente (double clic sans effet).
5. **AbandonSale** (`ventes.vendre`, boutique de la vente, statut `en_attente`, `refusee` ou `a_encaisser`) : appareils → `previous_status`, accessoires remis, mouvement `annulation` (+1 / +n, motif « vente abandonnée »), statut `abandonnee`.
6. **CancelSale** (`ventes.annuler`, statut `payee`, motif obligatoire) : appareils → `previous_status`, accessoires remis, mouvement `annulation` (+1 / +n, motif), un paiement `remboursement` par paiement d'origine (même moyen, réseau et montant ; choix du builder : la caisse de l'étape 5 tombe juste par moyen de paiement), statut `annulee`. Une vente annulée ou abandonnée ne revient jamais à un autre statut.

Pas de délai d'expiration automatique pour une vente en attente (choix du builder) : elle reste sur l'accueil jusqu'à validation, encaissement ou abandon. L'étape 5 décidera de son sort à la clôture.

### Numérotation

`number` = `{receipt_prefix}-V{séquence sur 5 chiffres}` (ex. `ABG-V00001`), séquence propre à chaque boutique, attribuée **à l'encaissement**, sous le verrou de la boutique comme le numéro de transfert. Choix du builder : les ventes abandonnées ne laissent pas de trous dans la suite des reçus. Une vente non encaissée est désignée par « Vente en attente n° {id} ».

### Droits

- Vendre, encaisser, abandonner, créer et modifier une fiche client : `ventes.vendre`.
- Saisir une remise : `remises.accorder`. Sans ce droit, le champ remise n'apparaît pas.
- Valider ou refuser une remise : `remises.valider`, dans sa boutique (le patron partout).
- Annuler une vente encaissée : `ventes.annuler` (patron par défaut).
- Archiver une fiche client : patron.
- Prix de revient et bénéfice sur la fiche vente : `marges.voir` seulement.

### Journal (nom `vente`)

Remise accordée (montant, pourcentage, auteur) à l'enregistrement de toute vente avec remise ; validation et refus (avec la note) ; changement de remise ; abandon ; annulation avec motif et montant remboursé. Rangé sous la boutique de la vente. Avant/après pour le changement de remise.

### Reçus

- Contenu : nom, adresse et numéros de la boutique (lus dans la fiche boutique, rien en dur), numéro du reçu, date et heure, vendeur, client (nom, numéro) s'il y en a un, lignes (libellé, IMEI, quantité, prix), sous-total, remise, total, parts de paiement (moyen, réseau, référence), garantie en jours et date de fin (« Sans garantie » si 0). Une vente annulée se réimprime avec la mention « ANNULÉE » et le motif. Couleur `--color-primary` (#1D4ED8), nom seul sans logo.
- **Ticket 58 mm** : page HTML dédiée (`@page { size: 58mm auto; margin: 0 }`, texte noir, largeur ~48 mm), qui lance `window.print()` à l'ouverture. Pas de pilote spécifique : l'imprimante thermique est choisie dans la fenêtre d'impression du navigateur.
- **PDF A5** : généré à la demande par `barryvdh/laravel-dompdf` (à ajouter ; pur PHP, compatible avec `exec`/`proc_open` désactivés), téléchargé ou ouvert dans le navigateur. Pas de tâche de fond : c'est un document unique, rapide.
- Réimpression possible à tout moment depuis la fiche vente (pas de journal pour une réimpression, choix du builder).

### Écrans

1. **Nouvelle vente** (mobile d'abord) : champ unique « IMEI ou nom d'article » (15 chiffres → recherche de l'appareil ; sinon liste des modèles et accessoires vendables de la boutique contenant le texte), panier (libellé, IMEI, prix, quantité pour un accessoire, retirer), client (recherche par numéro ou nom, création sur place avec nom + numéro + adresse facultative), garantie, remise (montant, pourcentage affiché, mention « au-dessus du plafond : validation nécessaire »), total, parts de paiement (bouton « ajouter un moyen »), bouton « Encaisser » ou « Envoyer pour validation ». Panier gardé dans `localStorage` (par boutique), vidé après succès ; jeton unique généré à l'ouverture et gardé avec le panier.
2. **Ventes** (menu) : onglets « Aujourd'hui », « En attente » (en attente, refusées, à encaisser), « Toutes » (filtres date et statut) ; pagination 25. Le patron voit la boutique consultée ou toutes.
3. **Fiche vente** : lignes, client, remise et son auteur, paiements, statut, historique (validation, refus, annulation) ; boutons selon le statut et les droits : Accepter / Refuser la remise, Changer la remise, Encaisser, Abandonner, Annuler la vente (motif), Ticket, PDF A5. Prix de revient et bénéfice par ligne avec `marges.voir`.
4. **Clients** (menu) : recherche par nom ou numéro, pagination 25 ; fiche (nom, numéro formaté, adresse, boutique d'origine, achats : ventes visibles selon la portée de la boutique, donc un vendeur ne voit que les achats faits dans sa boutique) ; création, modification ; archivage (patron).
5. **Accueil** : « Ventes à valider » (gérant de la boutique et patron) ; « Ventes à encaisser » et « Remises refusées » (boutique) ; ventes du jour (nombre et total) de la boutique.
6. Fiche appareil : ses ventes apparaissent dans l'historique (mouvements `vente`/`annulation` avec lien vers la vente), statut « Réservé » affiché avec lien vers la vente en attente. Stock : filtre « Réservé ».
7. Menu : « Vendre » mis en avant dans la barre du bas, « Ventes » et « Clients » (respecter `Navigation::bottom`, 5 entrées au plus).

### Inventaire : vendre pendant le comptage, l'app corrige toute seule

**Décision du patron** (après la relecture) : les ventes restent possibles pendant un inventaire ouvert, et la validation tient compte de ce qui a bougé depuis le comptage. Aujourd'hui `ValidateInventory` remplace la quantité par le chiffre compté : 10 coques comptées, 2 vendues ensuite → le stock repasserait à 10. À corriger dans les actions de l'étape 3 :

- **Repères** : à l'ouverture, l'inventaire garde `opened_movement_id` (le plus grand id de `stock_movements` à cet instant). Chaque saisie d'une quantité comptée garde `movement_mark` sur `inventory_counts` (le plus grand id de mouvement au moment où la **quantité** est saisie ou changée ; changer seulement le motif ne le bouge pas). Choix du builder : un id de mouvement plutôt qu'une heure, pour éviter les égalités à la seconde. Nouvelle migration qui ajoute ces colonnes (nullable : un inventaire ouvert avant la mise à jour est traité sans correction).
- **Accessoire compté** : quantité réelle estimée = compté + somme des quantités des mouvements de cette ligne de stock dont l'id > `movement_mark` (ventes −, abandons et annulations +). Écart = estimé − quantité en stock. Exemple : 10 comptées, 2 vendues ensuite, stock 8 → écart 0. Accessoire non compté : compté 0, sans correction (comme aujourd'hui). La revue affiche, par ligne, « compté », « vendu / rendu depuis le comptage » et « attendu ».
- **Appareil attendu non lu** : s'il a un mouvement dans la boutique d'id > `opened_movement_id` (réservé puis abandonné, vente annulée, etc.), il n'est **jamais marqué perdu** : résultat `non_verifie` (« a bougé pendant l'inventaire, non vérifié »), sans effet sur le stock, visible dans le résultat. Sinon `perdu`, comme aujourd'hui.
- **IMEI lu d'un appareil de la boutique désormais `reserve` ou `vendu`** (lu puis vendu, ou réservé au moment du comptage) : résultat `sorti` (« vendu ou réservé : vente n° … »), sans effet sur le stock, au lieu de « inconnu ». Pas de fuite : l'appareil est de la même boutique.
- Le bandeau de l'écran de vente devient informatif : « Un inventaire est en cours : la vente sera prise en compte à la validation. »
- Tests ajoutés (étape 3 reprise) : compter 10, vendre 2, valider → stock 8 sans ajustement ; compter, vente en attente puis abandon, valider → pas de fausse perte ni de faux surplus ; vente après comptage puis annulation → écart nul ; appareil réservé au comptage puis abandonné, non lu → `non_verifie`, pas `perdu` ; IMEI lu puis vendu → `sorti` ; recompter une ligne après une vente remet le repère ; quantité = somme des mouvements après validation.

### Tests (une règle = au moins un test)

Vente : IMEI vendu une seule fois (deux ventes, la seconde refusée), IMEI réservé / en transit / perdu / d'une autre boutique refusé sans fuite de boutique, appareil neuf sans prix refusé, quantité d'accessoire insuffisante refusée, client obligatoire avec un appareil, paiement ≠ total refusé, mobile money sans référence refusé, jeton idempotent (même jeton → une seule vente), prix et coût copiés puis changement de prix sans effet sur la ligne, répartition de la remise (somme exacte, arrondis). Remise : sans `remises.accorder` refusée, ≤ plafond encaissée, > plafond en attente avec appareil réservé et accessoire sorti, auteur avec `remises.valider` validé d'office, validation par le gérant de la boutique, refus, vendeur et gérant d'une autre boutique ne peuvent pas valider, changement de remise, encaissement après validation, abandon remettant le stock et le statut précédent. Annulation : `ventes.annuler` exigé, motif obligatoire, stock et statut rendus, remboursements écrits par moyen de paiement, impossible deux fois. Portée : un vendeur de la boutique A ne lit ni les ventes ni les paiements de B ; fiche client commune mais achats limités à sa boutique. Reçu : ticket et PDF affichent les données de la boutique, la garantie et sa date de fin ; aucun prix de revient sans `marges.voir`. Invariant : après chaque scénario, la quantité de chaque accessoire égale la somme de ses mouvements, et les paiements nets d'une vente payée égalent son total (0 après annulation).

## Laissé au builder

Noms de routes, de vues et de classes, mise en page dans le style des étapes 1 à 3, textes français, ordre des entrées du menu, détail de la recherche d'articles, données d'essai (ventes payées dans chaque boutique, une vente en attente de validation, une vente annulée, quelques clients).
