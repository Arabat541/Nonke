# Étape 3 — Transferts de stock et inventaire : design

Validé par le patron le 19/12/2026 (statut « perdu » ajouté, approches (a) retenues partout). Référence : [SPEC.md](../../../SPEC.md), sections « Plusieurs boutiques > Transferts de stock », « Règles métier > Vente » (inventaire), « Rôles, permissions et écrans ». S'appuie sur le stock de l'étape 2 ([design](2026-12-19-etape-2-catalogue-stock-design.md)).

## Intention

Faire passer un téléphone ou des accessoires d'une boutique à l'autre sans jamais perdre la trace d'un article, et permettre au gérant de remettre le stock de l'app d'accord avec le stock réel par un inventaire validé.

**Fin d'étape (SPEC.md)** : un téléphone passe d'une boutique à l'autre en gardant son prix, et son historique le montre, puis un inventaire règle un écart de stock.

## Objectifs / non-objectifs / anti-objectifs

- Objectifs : transfert (création-envoi, réception article par article, annulation, écarts réglés par le patron, alerte après le délai réglé), statut d'appareil « perdu », inventaire par boutique validé par le gérant, résultat des inventaires visible du patron, tests de chaque règle.
- Non-objectifs : tableau de bord regroupé complet (étape 8 ; ici seulement les compteurs de transferts en alerte et à régler sur l'accueil), notification hors de l'app (SMS, e-mail), ventes pendant un inventaire (étape 4 ajoutera l'avertissement).
- Anti-objectifs : un appareil en transit vendable ou transférable ailleurs ; un appareil « disparu » sans statut ni trace ; une quantité d'accessoire différente de la somme de ses mouvements ; un gérant ou un vendeur qui apprend dans quelle autre boutique se trouve un IMEI hors d'un transfert qui le concerne ; un prix de vente modifié par un transfert ; un coût visible sans `marges.voir`.

## Décisions du patron (cette étape)

1. **Nouveau statut d'appareil `perdu`** (« Perdu »). Un appareil manquant (écart de transfert réglé en perte, ou non retrouvé à l'inventaire) passe « perdu » : non vendable, non transférable, fiche et historique conservés. Il redevient « en stock » s'il est retrouvé : par un inventaire validé de sa boutique, ou par le patron depuis sa fiche (« Appareil retrouvé »).
2. **Pendant le transit, l'appareil reste dans la boutique d'envoi** (son `shop_id` ne change qu'à la réception), bloqué par le statut « en transit ».
3. **Création et envoi en une seule étape** : un écran, un bouton « Envoyer », brouillon gardé dans le navigateur et jeton unique contre les doublons (comme l'arrivage).
4. **Inventaire comparé au stock au moment de la validation**, un seul inventaire ouvert par boutique, sur toute la boutique, comptage enregistré au fil de l'eau sur le serveur. Pendant un inventaire ouvert, cette boutique ne peut ni envoyer ni recevoir de transfert, ni enregistrer d'arrivage.
5. **Règlement des écarts de transfert par le patron** : appareil manquant → « perdu » ou rendu à la boutique d'envoi ; accessoires manquants → perdus (déjà sortis du stock d'envoi) ou rendus à l'envoi ; accessoires en trop → déjà entrés chez le destinataire à la réception, le patron choisit de les retirer du stock d'envoi (ajustement) ou de ne rien retirer.
6. **Accessoire reçu** : il rejoint la ligne de stock de la boutique de destination (créée si absente, avec le prix de vente de l'envoi si elle n'en a pas) ; le coût moyen se recalcule en moyenne pondérée avec le coût moyen de l'envoi.

## Approches considérées

| Sujet | Options | Choix et raison |
| --- | --- | --- |
| Appareil manquant | (a) statut « perdu » ; (b) pas de statut, l'appareil reste en transit ou en stock avec une note | **(a)** : le stock affiché reste juste, l'historique explique la perte. |
| Boutique pendant le transit | (a) reste à l'envoi jusqu'à réception ; (b) passe tout de suite au destinataire | **(a)** : le destinataire ne possède que ce qu'il a reçu ; un manquant reste chez l'envoyeur, responsable ; l'annulation remet simplement le statut d'avant. |
| Création / envoi | (a) une étape ; (b) brouillon serveur puis envoi | **(a)** : un seul écran mobile ; le brouillon navigateur suffit. |
| Base de l'inventaire | (a) stock au moment de la validation ; (b) photo du stock à l'ouverture | **(a)** : simple et juste tant que rien ne bouge pendant le comptage, ce qu'assure le blocage des transferts et arrivages. |

## Design

### Données

- `DeviceStatus::Perdu` (`perdu`, « Perdu »). Pas dans `sellable()`.
- `MovementType` gagne `TransfertRetour` (`transfert_retour`, « Retour de transfert ») et `Perte` (`perte`, « Perte »).
- `stock_transfers` : `from_shop_id`, `to_shop_id`, `number` (préfixe de la boutique d'envoi + numéro, ex. `ABG-T0001`, choix du builder), `status` (`en_transit`, `a_regler`, `recu`, `regle`, `annule`), `sent_by`, `sent_at`, `received_by`, `received_at`, `cancelled_by`, `cancelled_at`, `settled_by`, `settled_at`, `settlement_note`, `note` (facultatif, saisi à l'envoi), `idempotency_key` (unique), timestamps. Index (`from_shop_id`, `status`), (`to_shop_id`, `status`).
- `stock_transfer_items` : `stock_transfer_id`, `item_type`/`item_id` (`device` ou `product` de l'envoi), `quantity_sent`, `quantity_received` (nullable jusqu'à réception), `previous_status` (appareil : statut avant l'envoi, pour l'annulation et le retour), `resolution` (nullable : `perdu`, `retour`, `retire_envoi`, `garde`), `unit_cost` (coût à l'envoi, pour le coût moyen du destinataire). Les IMEI « en trop » saisis à la réception vont dans `stock_transfer_extras` (`stock_transfer_id`, `imei`), pour information du patron, sans effet sur le stock.
- `inventories` : `shop_id` (`BelongsToShop`), `status` (`ouvert`, `valide`, `annule`), `opened_by`, `validated_by`, `validated_at`, `note`, `below_threshold` (JSON, accessoires sous le seuil figés à la validation), timestamps. Un seul `ouvert` par boutique (vérifié dans l'action, avec verrou).
- `inventory_scans` : `inventory_id`, `imei`, `device_id` (nullable), unique (`inventory_id`, `imei`).
- `inventory_counts` : `inventory_id`, `accessory_id` (pour compter aussi un accessoire absent de la boutique), `counted_quantity`, `reason` (motif de l'écart), unique (`inventory_id`, `accessory_id`).
- `inventory_lines` (écrites à la validation, figées pour l'affichage du résultat) : `inventory_id`, `item_type`/`item_id`, `expected`, `counted`, `difference`, `outcome` (`ok`, `perdu`, `retrouve`, `ajuste`, `inconnu`), `reason`, `imei` (pour les inconnus).

### Visibilité d'un transfert (multi-boutique)

Un transfert concerne deux boutiques : il ne porte pas `BelongsToShop`. Une portée dédiée le montre si `from_shop_id` ou `to_shop_id` est la boutique de l'utilisateur ; le patron voit tout, ou la boutique qu'il consulte (envoi ou réception). Le gérant destinataire voit les lignes du transfert (modèle, IMEI, quantités) mais jamais un coût. Les actions lisent les appareils du transfert avec `withoutGlobalScope('shop')`, uniquement à travers les lignes du transfert. Test : un gérant d'une troisième boutique ne voit ni le transfert ni ses lignes.

### Droits

- Créer-envoyer, annuler : `transferts.valider`, dans sa boutique d'envoi. Le patron en vue « toutes les boutiques » choisit la boutique d'envoi.
- Recevoir : `transferts.valider`, dans la boutique de destination (le patron aussi).
- Régler un écart : patron seul.
- Faire, compléter, valider, annuler un inventaire : `inventaires.faire`, dans sa boutique (le patron aussi). Résultats de tous les inventaires validés : patron (et le gérant pour sa boutique).
- Vendeur : ni transferts ni inventaires par défaut ; l'entrée de menu n'apparaît pas.

### Flux d'un transfert (actions dans `app/Actions/Stock`, une transaction, `lockForUpdate`)

1. **SendTransfer** : boutique de destination (active, différente), appareils par IMEI (statut `en_stock`, `a_reparer` ou `pret_a_vendre`, de la boutique d'envoi), accessoires par quantité (≤ quantité en stock). Refus si une des deux boutiques a un inventaire ouvert (même refus pour `ReceiveTransfer` et pour `RecordPurchase` dans la boutique concernée). Appareils → `en_transit`, `previous_status` gardé, mouvement `transfert_sortie` (−1) dans la boutique d'envoi. Accessoires → quantité retirée, mouvement `transfert_sortie` (−n, `unit_cost` = coût moyen de l'envoi). Jeton déjà utilisé → renvoie le transfert existant.
2. **CancelTransfer** (statut `en_transit` seulement) : appareils → `previous_status`, mouvement `transfert_retour` (+1) ; accessoires → remis, mouvement `transfert_retour` (+n). Statut `annule`. Motif facultatif.
3. **ReceiveTransfer** (statut `en_transit`) : pour chaque appareil, « reçu » ou « manquant » ; pour chaque accessoire, quantité reçue (peut dépasser l'envoi) ; IMEI en trop facultatifs. Appareil reçu → `moveToShop(destination)`, statut `previous_status`, **prix de vente et coûts inchangés**, mouvement `transfert_entree` (+1) chez le destinataire. Accessoire reçu → ligne de destination (créée si absente), coût moyen pondéré avec `unit_cost`, prix repris de l'envoi si la destination n'en a pas, mouvement `transfert_entree` (+reçu). Tout conforme → `recu` ; sinon → `a_regler` (les manquants restent `en_transit` chez l'envoyeur).
4. **SettleTransfer** (patron, statut `a_regler`, note obligatoire) : par appareil manquant, `perdu` (statut `perdu`, mouvement `perte` de quantité 0, voir ci-dessous) ou `retour` (statut `previous_status`, mouvement `transfert_retour` +1 à l'envoi) ; par accessoire manquant, `perdu` (mouvement `perte` de quantité 0 portant la quantité perdue en motif — choix du builder : la quantité est déjà sortie à l'envoi, la ligne sert à la trace) ou `retour` (+n à l'envoi, `transfert_retour`) ; par accessoire en trop, `retire_envoi` (mouvement `ajustement` −n à l'envoi, refusé si l'envoi n'en a plus assez) ou `garde`. Statut `regle`.

Choix du builder pour la perte d'un appareil : l'appareil a déjà son mouvement `transfert_sortie` −1 ; la perte écrit un mouvement `perte` de quantité 0 (trace datée avec l'auteur et la note) plutôt qu'un second −1.

**Alerte** : un transfert `en_transit` dont `sent_at` dépasse `Settings::get('transfert_alerte_heures')` (24 par défaut, déjà réglable) est « en alerte ». Calculée à la lecture (pas de tâche planifiée). Visible du patron et des gérants des deux boutiques : badge dans la liste, compteur sur l'accueil. Les transferts `a_regler` ont aussi leur compteur (patron).

### Appareil perdu, puis retrouvé

- `perdu` : exclu de la vente, des transferts et des listes « en stock » par défaut ; filtre « Perdu » dans le stock.
- **MarkDeviceFound** (patron, depuis la fiche, motif obligatoire) : statut `en_stock`, mouvement `ajustement` (0, motif « retrouvé »), journal. Choix du builder : `en_stock` plutôt que l'ancien statut, le gérant ou l'étape 5 le passera « à réparer » si besoin.
- `CorrectDevice` reste refusé pour un appareil vendu, et l'est aussi pour un appareil en transit (choix du builder : on ne corrige pas un article dans un colis).

### Inventaire

1. **OpenInventory** : refusé si un inventaire est déjà ouvert dans la boutique, ou si un transfert de cette boutique est `en_transit` ou `a_regler` (choix du builder : sinon le comptage est faux d'office). Le règlement d'un écart est lui aussi refusé pendant un inventaire de l'une des deux boutiques.
2. **Comptage** (écran mobile, enregistré à chaque saisie) : un champ IMEI (on tape, on valide, la ligne s'ajoute ; doublon ignoré) ; la liste des accessoires de la boutique (y compris quantité 0) avec un champ « compté », et l'ajout d'un accessoire du catalogue absent de la boutique. Le comptage peut être repris plus tard ; la quantité attendue n'est pas affichée pendant le comptage (choix du builder : comptage à l'aveugle, plus honnête).
3. **Écran de revue** avant validation : écarts calculés contre le stock actuel. Appareils attendus = ceux de la boutique en `en_stock`, `a_reparer`, `pret_a_vendre`. Attendu non lu → « sera marqué perdu ». Lu et `perdu` dans cette boutique → « retrouvé ». IMEI inconnu, vendu, ou d'une autre boutique → « inconnu », sans dire où il est, sans effet sur le stock. Accessoire compté ≠ quantité → écart, **motif obligatoire** (court texte, avec suggestions : casse, vol, erreur de saisie, oubli d'arrivage). Accessoire non compté = compté 0 (le gérant le voit à la revue).
4. **ValidateInventory** (une transaction, verrous) : appareils manquants → `perdu`, mouvement `perte` (0, motif « inventaire ») ; retrouvés → `en_stock`, mouvement `ajustement` (0) ; accessoires → mouvement `ajustement` (±écart, `unit_cost` = coût moyen, motif), quantité mise à jour (ligne créée pour un accessoire nouveau, coût moyen 0, sans prix). Lignes figées dans `inventory_lines`, statut `valide`, journal (nom `inventaire`) avec le nombre d'écarts et l'auteur.
5. **Annuler** un inventaire ouvert : rien ne change au stock.

**Résultat visible du patron** : liste des inventaires validés par boutique et date ; détail = écarts (appareils perdus, retrouvés, inconnus, accessoires ajustés avec motif) et, en dessous, les accessoires de la boutique sous leur seuil d'alerte au moment de la validation. Valeur des écarts en FCFA seulement avec `marges.voir`.

### Historique et journal

- Historique de la fiche appareil et de la fiche accessoire : les mouvements de transfert indiquent « vers Boutique X » / « de Boutique X » et le numéro du transfert (lien) ; les inventaires, leur date (lien). Un gérant ne voit que les mouvements de sa boutique (portée existante) : sur un appareil reçu, l'historique commence par « Transfert reçu de Boutique X ». Le patron voit tout.
- Journal (nom `transfert`) : envoi, réception, annulation, règlement (avec la note) ; rangé sous la boutique où l'action a lieu (règlement : boutique d'envoi). Choix du builder.

### Écrans

1. **Transferts** (menu, droit `transferts.valider`) : onglets « À recevoir », « Envoyés », « À régler », « Historique » ; badge « en alerte » ; pagination 25.
2. **Nouveau transfert** : destination, IMEI tapés un par un (modèle et prix de vente affichés pour vérifier), accessoires de la boutique avec quantité, note, « Envoyer ».
3. **Fiche transfert** : boutiques, dates, auteurs, lignes, statut ; boutons selon le rôle : Annuler (envoi), Recevoir (destination), Régler (patron).
4. **Réception** : cases « reçu » par appareil (toutes cochées par défaut), quantité reçue par accessoire (pré-remplie), IMEI en trop, « Confirmer la réception ».
5. **Règlement** (patron) : choix par ligne en écart, note obligatoire.
6. **Inventaires** (menu, droit `inventaires.faire`) : inventaire en cours (reprendre), liste des validés, « Nouvel inventaire ».
7. **Comptage**, **Revue**, **Résultat** d'un inventaire.
8. Fiche appareil : bouton « Appareil retrouvé » (patron, statut perdu). Stock : filtre « Perdu ».
9. Accueil : « Transferts à recevoir » (gérant), « Transferts en alerte » (patron et gérants concernés), « Transferts à régler » (patron).

### Tests (une règle = au moins un test)

Envoi : statut en transit, non vendable, non transférable deux fois, quantité d'accessoire retirée, mouvement écrit, jeton idempotent, refus si inventaire ouvert, refus d'un appareil d'une autre boutique ou d'une quantité trop grande. Annulation : statut précédent rendu, quantités rendues, impossible après réception. Réception : appareil change de boutique, garde son prix et son coût, statut précédent, historique « reçu de » ; accessoire : ligne créée ou complétée, coût moyen pondéré, prix repris si absent ; écart → `a_regler`. Règlement : patron seul, note obligatoire, perdu / retour / retrait / garde. Alerte après le délai réglé (temps simulé). Visibilité : vendeur sans accès, gérant d'une troisième boutique ne voit rien, aucun coût montré sans `marges.voir`. Perdu : non vendable, retrouvé par le patron. Inventaire : un seul ouvert, manquant → perdu, retrouvé → en stock, inconnu sans effet et sans fuite de boutique, écart d'accessoire → ajustement avec motif obligatoire, quantité = somme des mouvements, annulation sans effet, résultat visible du patron avec les articles sous le seuil. Invariant : après chaque scénario, la quantité de chaque accessoire égale la somme de ses mouvements.

## Laissé au builder

Noms de routes, de vues et de classes, mise en page dans le style des étapes 1 et 2, format exact du numéro de transfert, textes français, données d'essai (un transfert en transit dont un en alerte, un inventaire validé avec un écart).
