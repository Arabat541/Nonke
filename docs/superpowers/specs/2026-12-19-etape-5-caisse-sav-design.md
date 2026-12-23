# Étape 5 — Caisse et SAV : design

Référence : [SPEC.md](../../../SPEC.md), sections « Règles métier > Caisse, Vente (SAV) », « Modèle de données », « Rôles, permissions et écrans », « Plan de construction » (étape 5). S'appuie sur les ventes de l'étape 4 ([design 4](2026-12-19-etape-4-clients-vente-comptant-design.md)) et les arrivages de l'étape 2 ([design 2](2026-12-19-etape-2-catalogue-stock-design.md)).

## Intention

Savoir à tout moment combien d'argent la boutique doit avoir, où il se trouve (tiroir, coffre, téléphone mobile money) et qui l'a fait bouger ; fermer chaque journée par un comptage contrôlé par une autre personne ; traiter les retours sous garantie (réparation, échange, remboursement) sans fausser ni la caisse ni le stock.

**Fin d'étape (SPEC.md)** : la caisse du jour tombe juste sur des données d'essai, remboursement de SAV compris.

## Fonctionnement réel de la boutique (décisions du patron)

1. **Chaque soir**, l'argent est compté et retiré du tiroir, puis rangé dans le **coffre-fort** de la boutique. Le tiroir repart à 0 : **pas de fonds de caisse**.
2. **En fin de semaine**, le patron récupère **tout** le contenu du coffre.
3. **Le mobile money fait partie de la caisse.** Chaque boutique a un téléphone mobile money qui reste dans la boutique : chaque paiement est vérifié sur ce téléphone avant que le client sorte, et le vendeur peut relever le montant reçu par réseau au moment du comptage. Les comptes appartiennent au patron, qui récupère aussi ces fonds.
4. **Arrivages** : le fournisseur peut être payé avec l'argent de la boutique (tiroir ou coffre), d'après sa facture, en un ou plusieurs paiements, chacun avec son moyen.
5. **Coffre** : son argent peut servir en semaine (paiement fournisseur, remboursement SAV, dépense). Seuls le gérant et le patron y touchent ; le vendeur jamais.
6. **SAV, échange** : même modèle ou autre modèle, du même prix ou plus cher avec un complément payé par le client ; **jamais un modèle moins cher**. À défaut, **remboursement intégral**.
7. **SAV, réparation** : payée avec l'argent de la boutique (tiroir ou coffre), enregistrée comme une dépense.

## Objectifs / non-objectifs / anti-objectifs

- Objectifs : registre de caisse unique par boutique (tiroir et coffre, espèces et mobile money par réseau) ; encaissements des ventes reportés automatiquement ; sorties avec motif (dépense du patron, paiement fournisseur d'un arrivage, réparation et remboursement SAV) ; passage coffre → tiroir ; dépenses récurrentes déclarées par le patron et approuvées par le gérant ; clôture en trois temps ; collecte hebdomadaire du patron ; SAV complet ; annulation de vente qui rembourse le net ; tests de chaque règle.
- Non-objectifs : rapports de caisse et exports (étape 8 ; l'écran de caisse montre seulement la période en cours et l'historique des clôtures) ; troc et crédit (étapes 6 et 7, qui écriront dans le même registre) ; SAV d'un accessoire ; suivi détaillé d'une réparation (statuts, pièces, techniciens : hors V1) ; rapprochement automatique avec les opérateurs mobile money (hors V1).
- Anti-objectifs : un encaissement de vente sans sa ligne de caisse (ou l'inverse) ; un solde de tiroir ou de coffre qui passe sous 0 ; une clôture vérifiée par celui qui a compté ; une clôture terminée qui change ; un vendeur qui sort de l'argent du coffre ; un remboursement supérieur à ce que le client a payé pour l'appareil ; un appareil remis deux fois en stock (SAV puis annulation) ; une vente remboursée deux fois.

## Approches considérées

| Sujet | Options | Choix et raison |
| --- | --- | --- |
| Source de vérité de l'argent | (A) registre unique `cash_movements`, chaque paiement de vente y écrit aussi sa ligne ; (B) caisse calculée en additionnant `payments` (ventes) et une table des autres mouvements ; (C) étendre `payments` à tout l'argent | **(A)**, choisi par le patron : soldes et clôtures sont de simples sommes sur une table ; troc, crédit et rapports (étapes 6 à 8) y écriront aussi. (B) oblige chaque écran, clôture et rapport à penser aux deux sources, risque qui grandit à chaque étape. (C) mélange paiements de clients et mouvements internes (coffre, collecte). Coût de (A) : chaque paiement écrit deux lignes, contrôlé par un test d'invariant. |
| Où va l'argent après la clôture | (a) fonds de caisse conservé ; (b) remise directe au patron ; (c) coffre de la boutique, collecte hebdomadaire | **(c)**, réalité de la boutique (voir plus haut). |
| Période de caisse | (a) par date du calendrier ; (b) depuis la dernière clôture | **(b)**, choix du builder validé dans la discussion : une vente faite après la clôture du soir va dans la caisse suivante ; un jour sans ouverture n'a rien à clôturer. La clôture porte la date de son achèvement (pour les rapports). |
| Mobile money à la clôture | (a) contrôlé par le vérificateur ; (b) affiché, rapproché plus tard ; (c) pointé référence par référence | Variante de (a) : le vendeur relève sur le téléphone de la boutique le montant reçu par réseau, comme il compte les espèces ; le vérificateur contrôle sur place. |
| Échange SAV moins cher | (a) refusé ; (b) différence rendue | **(a)**, décision du patron ; sinon remboursement intégral. |

## Design

### Registre de caisse

Table `cash_movements` (`BelongsToShop`, ajout seulement : refus de mise à jour et de suppression, comme `payments` et `stock_movements`) :

- `place` : `tiroir` | `coffre`.
- `method` : `especes` | `mobile_money` ; `network` (obligatoire pour le mobile money) ; `reference` (obligatoire pour une sortie ou une entrée mobile money saisie à la main ; copiée du paiement pour une vente).
- `amount` : entier **signé** (+ entrée, − sortie), jamais 0.
- `type` (enum `CashMovementType`) : `vente` (encaissement d'une vente), `remboursement` (annulation de vente ou remboursement SAV), `complement_sav` (complément d'échange), `fournisseur` (paiement d'un arrivage), `depense` (dépense du patron ou dépense récurrente approuvée), `reparation_sav`, `vers_coffre` / `depuis_tiroir` (paire écrite à la clôture), `vers_tiroir` / `depuis_coffre` (paire d'un passage coffre → tiroir), `ecart_cloture` (écart du comptage), `collecte` (collecte du patron), `ecart_collecte`, `ajustement` (correction du patron).
- `reason` (motif, obligatoire pour `depense`, `ajustement` ; généré pour les autres : « Arrivage n° 12 – Fournisseur X – facture F-88 », « SAV n° 4 – réparation »…).
- `source_type`/`source_id` (morph : `payment`, `purchase`, `after_sale`, `recurring_expense`, `cash_closing`, `cash_collection`), `user_id`, `created_at`.
- Index (`shop_id`, `place`, `id`), (`shop_id`, `created_at`), (`source_type`, `source_id`).

**Soldes** : solde d'un lieu, par moyen (espèces, Orange, MTN, Moov, Wave) = somme des `amount`. **Le tiroir de la période en cours** = somme des lignes `tiroir` d'id > repère de la dernière clôture terminée (voir plus bas) ; grâce aux lignes d'écart et de passage au coffre, il vaut aussi la somme de toutes les lignes `tiroir`. Le coffre = somme de toutes les lignes `coffre` (la collecte le remet à 0).

**Règle du solde** : toute sortie (montant négatif) d'un lieu est refusée si le solde de ce lieu **dans ce moyen** (même réseau pour le mobile money) deviendrait négatif, contrôlé sous le verrou de la boutique. Message : « Il n'y a que 20 000 F en espèces dans le tiroir. Prenez-les dans le coffre ou passez de l'argent du coffre au tiroir. » Exceptions : les lignes d'écart (clôture, collecte) et les ajustements du patron, qui peuvent rendre un solde exact quel qu'en soit le signe.

**Verrou** : toute écriture dans le registre se fait dans une transaction qui a d'abord verrouillé la ligne de la boutique (`lockForUpdate`), comme les ventes et les arrivages. Les actions de vente le font déjà. C'est ce qui rend les contrôles de solde et le repère de clôture sûrs.

**Lien avec les paiements** : `payments` reste le côté client (ce que le client a payé ou reçu pour une vente, plus tard une échéance). Chaque `Payment` créé écrit, dans la même transaction, une ligne de caisse `source = payment` : encaissement → `vente` (ou `complement_sav`) en `tiroir` ; remboursement → `remboursement` dans le lieu choisi. Une seule méthode pour les deux écritures (`App\Support\Cash` ou équivalent, au choix du builder) ; `WritesSaleStock::writePayments` passe par elle. Invariant testé : pour chaque paiement, une et une seule ligne de caisse de même montant (signé), même moyen et réseau.

**Données existantes** : une migration crée une ligne `tiroir` pour chaque paiement déjà enregistré (données d'essai seulement, la production n'a pas démarré), datée comme le paiement.

### Clôture en trois temps

Table `cash_closings` (`BelongsToShop`) : `status` (`comptee`, `a_recompter`, `verifiee`, `cloturee`), `movement_mark` (plus grand id de `cash_movements` de la boutique au moment du comptage), `expected` (JSON : solde calculé du tiroir par moyen au repère), `counted` (JSON : montant compté par moyen), `differences` (JSON : compté − calculé), `note` (obligatoire si un écart n'est pas nul), `counted_by`/`counted_at`, `verified_by`/`verified_at`, `recount_note` (motif d'un renvoi), `closed_by`/`closed_at`, timestamps. Une seule clôture non terminée par boutique.

1. **Comptage** (`caisse.compter_cloturer`, vendeur ou patron ; le gérant n'a pas ce droit par défaut) : l'écran montre les moyens qui ont bougé depuis la dernière clôture terminée ; le vendeur saisit les espèces comptées et, pour chaque réseau mobile money, le montant reçu d'après le téléphone de la boutique. Les montants calculés ne sont **pas** affichés avant la saisie (comptage à l'aveugle, choix du builder, comme l'inventaire). L'app fige `movement_mark` et `expected`, calcule les écarts ; un écart non nul demande une note. Les ventes continuent : ce qui arrive après le repère ira dans la caisse suivante.
2. **Vérification** (`caisse.verifier`, gérant de la boutique ou patron, **jamais celui qui a compté**) : il voit calculé, compté et écarts, contrôle sur place (espèces et téléphone mobile money), puis **valide** (`verifiee`) ou **renvoie au recomptage** avec un motif (`a_recompter`). Un recomptage (étape 1 de nouveau, par tout vendeur de la boutique) remplace les montants comptés et refige le repère.
3. **Clôture** (`caisse.compter_cloturer`, tout vendeur de la boutique ou le patron, statut `verifiee`) : dans une transaction, pour chaque moyen, l'app écrit une ligne `ecart_cloture` dans le tiroir (montant = compté − calculé) si l'écart n'est pas nul, puis la paire `vers_coffre` (tiroir, −compté) / `depuis_tiroir` (coffre, +compté) si le compté n'est pas nul. La somme des lignes `tiroir` jusqu'au repère vaut alors 0 ; le tiroir de la période suivante contient seulement ce qui est arrivé après le repère. Statut `cloturee`.

**Entre le comptage et la clôture** (choix du builder) : l'argent compté reste physiquement dans le tiroir mais il est réservé au coffre. Tant qu'une clôture est `comptee`, `a_recompter` ou `verifiee`, la règle du solde d'une sortie du tiroir ne porte que sur les lignes `tiroir` d'id > `movement_mark` (ce qui est arrivé depuis le comptage). Une sortie plus grosse se fait depuis le coffre. Ainsi la clôture déplace exactement le compté et la période suivante ne démarre jamais en négatif.

**Comptage à l'aveugle et écran de caisse** (choix du builder) : un utilisateur qui n'a, parmi les droits de caisse, que `caisse.compter_cloturer` voit la liste des mouvements de la période (il en a besoin pour travailler), mais **pas les soldes calculés du tiroir**, jusqu'à ce que son comptage soit saisi. Le vérificateur, le patron et les titulaires de `caisse.sortie` voient les soldes. La liste montre les montants ligne par ligne, mais sans total : l'aveugle est un garde-fou contre la recopie du chiffre affiché, pas un secret absolu.

Une clôture terminée ne change plus jamais (pas de réouverture). Une erreur découverte ensuite se corrige par un **ajustement du patron** dans la période en cours (lieu, moyen, montant signé, motif obligatoire, journal). Une annulation de vente déjà clôturée rembourse dans la période en cours. Les ventes en attente ne comptent pas (aucun paiement) ; l'écran de comptage les rappelle.

### Coffre et collecte

- **Passage coffre → tiroir** (gérant de la boutique ou patron, voir « Droits ») : moyen, montant, motif facultatif ; paire `vers_tiroir` / `depuis_coffre` ; refusé si le coffre n'a pas assez. Sert à faire de la monnaie ou à payer depuis le tiroir.
- **Collecte du patron** (patron seul) : table `cash_collections` (`BelongsToShop` : `expected` et `collected` par moyen en JSON, `note` obligatoire si écart, `user_id`, `created_at`). L'écran montre le solde du coffre par moyen ; le patron saisit ce qu'il emporte réellement (espèces comptées, et pour le mobile money ce qu'il transfère depuis les comptes). L'app écrit, par moyen, `ecart_collecte` (collecté − attendu) si non nul puis `collecte` (−collecté). Le coffre repart à 0 dans chaque moyen collecté. Pas de rythme imposé : « en fin de semaine » est l'usage, pas une règle de l'app.

### Sorties

Chaque sortie précise **le lieu** (tiroir ou coffre) et **le moyen** (espèces, ou mobile money avec réseau et référence). Depuis le coffre : gérant de la boutique ou patron seulement. Toutes vérifient la règle du solde.

1. **Dépense libre** (`caisse.sortie`, patron par défaut) : montant, motif obligatoire, type `depense`.
2. **Paiement fournisseur d'un arrivage** (`stock.acheter`) : depuis la fiche de l'arrivage, au moment de sa création ou plus tard. Total de l'arrivage = somme des coûts de ses lignes (appareils et accessoires), **figé à l'enregistrement** dans une nouvelle colonne `purchases.total` (choix du builder ; une migration la remplit pour les arrivages existants d'après les coûts de leurs mouvements `achat`). Une correction de coût ultérieure (`CorrectDevice`) ne change pas ce total : c'est le montant de la facture. Somme des paiements ≤ total ; l'écran affiche « payé » et « reste à payer ». Type `fournisseur`, source = l'arrivage. Les coûts de l'arrivage sont déjà connus de celui qui l'a saisi ; la fiche arrivage les montre à qui a `stock.acheter` ou `marges.voir` (choix du builder). Le paiement d'un arrivage n'est pas bloqué par un inventaire ouvert (ce n'est pas du stock).
3. **Dépense récurrente approuvée** et **SAV** (réparation, remboursement) : voir leurs sections. Elles ne demandent pas `caisse.sortie`.

### Dépenses récurrentes

Table `recurring_expenses` (`BelongsToShop`) : `label`, `planned_amount`, `rhythm` (`hebdomadaire` | `mensuel`), `next_due_on` (date), `approvable_by_manager` (booléen), `active`, timestamps. Le patron les déclare et les modifie depuis la fiche boutique (`parametres.gerer`).

- **À approuver** quand `next_due_on` ≤ aujourd'hui et `active` (calculé à l'affichage, aucune tâche planifiée, comme l'alerte des transferts).
- **Approbation** : le gérant de la boutique (`depenses.approuver`) si `approvable_by_manager`, **au montant prévu seulement** ; le patron, à n'importe quel montant. L'approbateur choisit le lieu et le moyen ; la ligne `depense` porte le libellé pour motif, l'approbateur pour auteur, source = la dépense récurrente, et la date d'échéance réglée. `next_due_on` avance d'un rythme (une semaine ou un mois ; fin de mois gérée par Carbon `addMonthNoOverflow`). Plusieurs échéances en retard s'approuvent une par une, chacune avec sa date.
- **Ignorer une échéance** (patron seul, note obligatoire) : `next_due_on` avance sans sortie (ex. loyer payé directement par le patron). Choix du builder.
- Journal : approbation (montant, échéance, lieu) et échéance ignorée.

### SAV

Table `after_sales` (`BelongsToShop`) : `number` (`{receipt_prefix}-S0001`, attribué à l'ouverture sous le verrou de la boutique), `sale_id`, `sale_item_id` (ligne de l'appareil), `device_id` (appareil retourné), `previous_after_sale_id` (nullable : SAV sur un appareil de remplacement), `reason` (motif du retour), `status` (`ouvert`, `en_reparation`, `refuse`, `termine`), `decision` (`reparation`, `echange`, `remboursement`, nullable), `opened_by`/`opened_at`, `decided_by`/`decided_at`, `decision_note`, `repair_cost`, `replacement_device_id`, `replacement_price`, `replacement_cost` (copiés), `complement`, `refund_amount`, `closed_by`/`closed_at`, `idempotency_key` (unique), timestamps. Index (`shop_id`, `status`), (`device_id`).

**Ouverture** (`ventes.vendre`, boutique de la vente) : depuis la fiche vente ou la fiche appareil, ou en tapant l'IMEI. Conditions :
- la vente est `payee`, l'appareil est une de ses lignes, toujours `vendu` ;
- la garantie court : date de fin = `paid_at` (jour) + `warranty_days` ≥ aujourd'hui ; une vente à 0 jour n'a pas de garantie ;
- la ligne n'a pas déjà été remboursée ou échangée, et aucun autre SAV n'est ouvert ou en réparation sur cet appareil ;
- **appareil de remplacement** d'un SAV terminé par un échange : il peut à son tour passer en SAV, rattaché au SAV d'origine (`previous_after_sale_id`), même vente, **même date de fin de garantie** que l'appareil d'origine ; un remboursement porte alors sur le montant payé pour l'appareil d'origine plus les compléments déjà payés.
Le vendeur saisit le motif. Statut `ouvert`. L'appareil reste `vendu`, chez le client ou déposé en boutique (pas de statut de stock pour un appareil client).

**Décision** (`sav.valider`, gérant de la boutique ou patron ; peut être la même personne qui a ouvert) :

1. **Réparation** → `en_reparation`. Au retour, le gérant saisit le coût (entier ≥ 0), le lieu et le moyen ; un coût > 0 écrit une ligne `reparation_sav` (sortie). Statut `termine`. L'appareil reste `vendu`. Choix du builder : le coût ne modifie pas le prix de revient copié sur la ligne de vente ; il reste sur le SAV, et le rapport « bénéfice par téléphone » de l'étape 8 pourra le retrancher.
2. **Échange** → le gérant saisit l'IMEI du remplaçant : appareil de la boutique, vendable (`en_stock` ou `pret_a_vendre`), avec un prix de vente. **Prix du remplaçant ≥ `unit_price` de la ligne d'origine** (prix catalogue au moment de la vente), sinon refus. **Complément = prix du remplaçant − `unit_price`** (la remise accordée à l'époque n'est pas reprise) ; s'il est > 0, le client le paie en une ou plusieurs parts (somme exacte, comme une vente), écrites dans `payments` (`kind` encaissement, `sale_id` null, nouvelle colonne `after_sale_id`) et dans le tiroir (`complement_sav`). L'appareil retourné revient en stock : statut `a_reparer`, état **`occasion`** (il a été vendu et utilisé ; son prix se fixe donc avec `prix.fixer_occasion`), prix de vente effacé (à refixer), prix de revient inchangé ; mouvement `sav` +1. Le remplaçant passe `vendu`, mouvement `sav` −1 avec son coût ; `replacement_price` et `replacement_cost` sont copiés sur le SAV. Statut `termine`.
3. **Remboursement** → montant = **`line_total` de la ligne** (ce que le client a payé pour cet appareil, sa part de remise déduite), plus les compléments payés si c'est un remplaçant ; jamais saisi à la main. Le gérant choisit le lieu et le moyen (règle du solde). Écrit un paiement `remboursement` (`sale_id` de la vente, `after_sale_id`) et sa ligne de caisse `remboursement`. L'appareil retourné revient en stock comme pour l'échange (`a_reparer`, `occasion`, mouvement `sav` +1). Les autres lignes de la vente restent vendues. Statut `termine`.
4. **Refus** (choix du builder : le défaut n'est pas couvert, par exemple une casse) → `refuse`, note obligatoire, rien ne bouge.

**SAV pendant un inventaire** (choix du builder) : permis, comme la vente. Un échange ou un remboursement écrit des mouvements `sav` après l'ouverture de l'inventaire ; `ReviewInventory` doit les traiter comme les mouvements de vente et d'annulation : appareil attendu non lu qui a bougé → `non_verifie` ; remplaçant lu puis sorti en SAV → `sorti` ; appareil retourné entré après l'ouverture et lu → présent, sans écart ni « inconnu » ; appareil retourné entré après l'ouverture et non lu → `non_verifie`, jamais `perdu`. Tests dédiés.

Le statut de la vente ne change pas (`payee`) ; `Sale::netPaid()` baisse du remboursement. La ligne de vente gagne `returned_at` / `after_sale_id` (remboursée ou échangée) pour que l'annulation ne la remette pas en stock.

**Reçu SAV** : ticket 58 mm (et PDF A5 si simple à réutiliser) pour un échange (deux IMEI, complément, garantie jusqu'au…) et un remboursement (montant, moyen). Même gabarit et même couleur que les reçus de vente.

Journal (nom `sav`) : ouverture, décision (avec avant/après des statuts d'appareils, montants), coût de réparation, refus avec note.

### Annulation d'une vente (reprise de l'étape 4)

`CancelSale` :
- **refusée** si un SAV de la vente est ouvert, en réparation, ou terminé par un échange (« Cette vente a un SAV : traitez-le d'abord » / « un appareil a été échangé, la vente ne peut plus être annulée ») ;
- remet en stock **seulement les lignes sans `returned_at`** ;
- rembourse **le net** : pour chaque moyen (et réseau), encaissé − déjà remboursé, si > 0. La référence d'un remboursement mobile money reste celle du paiement d'origine quand il n'y en a qu'un pour ce réseau ; sinon la référence du premier (choix du builder) ;
- le patron choisit **le lieu** du remboursement (tiroir ou coffre), avec la règle du solde.

### Droits

| Action | Droit |
| --- | --- |
| Voir la caisse de sa boutique (soldes, mouvements de la période, historique des clôtures) | `caisse.compter_cloturer`, `caisse.verifier`, `caisse.sortie` ou `depenses.approuver` ; le patron partout |
| Compter, recompter, clôturer | `caisse.compter_cloturer` |
| Vérifier ou renvoyer au recomptage | `caisse.verifier`, jamais sur son propre comptage |
| Dépense libre | `caisse.sortie` |
| Sortie depuis le coffre, passage coffre → tiroir | **nouveau droit `caisse.coffre`** (gérant et patron par défaut), en plus du droit de l'action |
| Collecte du coffre, ajustement | patron seul (droits `patron_only` : `caisse.collecter`, `caisse.ajuster`, ou contrôle `isPatron()`, au choix du builder) |
| Payer un fournisseur | `stock.acheter` |
| Approuver une dépense récurrente | `depenses.approuver` (montant prévu, si approuvable par le gérant) ; patron sinon |
| Ouvrir un SAV | `ventes.vendre` |
| Décider un SAV, saisir le coût de réparation, rembourser | `sav.valider` |

Choix du builder : un droit `caisse.coffre` plutôt qu'un contrôle de rôle, pour rester sur le modèle « droits par utilisateur » de l'étape 1 ; le patron peut le retirer à un gérant ou l'ouvrir à un vendeur de confiance.

### Journal (nom `caisse`)

Comptage (montants, écarts, note), renvoi au recomptage (motif), vérification, clôture, collecte (attendu, collecté, écart), dépense libre, paiement fournisseur, passage coffre → tiroir, ajustement, approbation ou saut d'une dépense récurrente. Rangé sous la boutique.

### Écrans

1. **Caisse** (menu) : soldes du tiroir (période en cours) et du coffre par moyen ; mouvements de la période (pagination 25, avec lien vers la vente, l'arrivage, le SAV) ; boutons selon les droits : Compter la caisse, Vérifier, Clôturer, Nouvelle dépense, Coffre → tiroir, Collecte ; « Dépenses à approuver » ; historique des clôtures (date, compté par, vérifié par, écarts) et des collectes. Le patron voit la boutique consultée ; en vue « toutes », il choisit une boutique (comme pour vendre).
2. **Comptage** : un champ espèces, un champ par réseau ayant bougé, note si écart (affichée après saisie).
3. **SAV** (menu) : liste (ouverts, en réparation, terminés), fiche (vente, appareil, motif, décision, montants, reçu), nouvelle ouverture par IMEI.
4. **Fiche arrivage** : total, payé, reste à payer, paiements et bouton « Payer le fournisseur ».
5. **Fiche boutique** (patron) : dépenses récurrentes (liste, ajout, modification, désactivation).
6. **Fiche vente** : bouton « Ouvrir un SAV » sur une ligne d'appareil sous garantie ; SAV liés ; lieu du remboursement à l'annulation.
7. **Accueil** : « Caisse à vérifier » (gérant, patron), « Caisse vérifiée à clôturer » (vendeurs), « Dépenses à approuver », « SAV à décider ».
8. Menu : entrées « Caisse » et « SAV » (`Navigation::bottom` garde 5 entrées au plus).

### Tests (une règle = au moins un test)

Registre : chaque paiement de vente écrit une ligne de caisse identique (invariant après chaque scénario) ; registre non modifiable ; sortie refusée si le solde du lieu et du moyen deviendrait négatif (par réseau pour le mobile money). Clôture : gérant sans droit de comptage refusé ; vérification par le compteur refusée ; renvoi au recomptage ; clôture avant vérification refusée ; écart enregistré avec note obligatoire ; après clôture, tiroir à 0 et coffre crédité du compté ; vente après le repère comptée dans la période suivante ; clôture terminée non modifiable ; ajustement patron seul. Coffre : vendeur refusé ; passage coffre → tiroir ; collecte patron seul, écart, coffre à 0. Arrivage : paiement ≤ total, reste à payer, `stock.acheter` exigé. Dépenses récurrentes : à approuver à l'échéance, gérant au montant prévu seulement, autre montant refusé au gérant et accepté du patron, non approuvable par le gérant → patron, échéance suivante calculée (fin de mois), saut par le patron. SAV : hors garantie refusé, garantie 0 refusée, double SAV refusé, ouverture par vendeur et décision réservée à `sav.valider`, réparation avec coût sorti de la caisse, échange même prix sans complément, échange plus cher avec complément encaissé, remplaçant moins cher refusé, remplaçant non vendable ou d'une autre boutique refusé sans fuite, appareil retourné `a_reparer` / `occasion` / sans prix, remboursement = `line_total` (remise répartie), remboursement d'un remplaçant avec compléments, refus. Annulation : rembourse le net après un remboursement SAV, ne remet pas en stock la ligne rendue, refusée avec un SAV ouvert ou un échange, lieu du remboursement soumis à la règle du solde. Portée : un vendeur de la boutique A ne lit ni la caisse, ni les clôtures, ni les SAV, ni les dépenses de B. **Scénario de fin d'étape** : une journée d'essai (ventes espèces et mobile money, une annulation, un paiement fournisseur, une dépense récurrente, un SAV remboursé, un échange avec complément) se compte sans écart, se vérifie, se clôture ; le coffre reçoit exactement le calculé, puis la collecte le vide.

## Laissé au builder

Noms de routes, vues et classes ; mise en page dans le style des étapes 1 à 4 ; textes français ; forme exacte des JSON de clôture ; ordre du menu ; données d'essai (une clôture terminée et une comptée à vérifier dans la première boutique, des dépenses récurrentes dont une à approuver, un arrivage partiellement payé, un SAV par décision) ; mise à jour de CLAUDE.md (section « How stage 5 implemented… »).
