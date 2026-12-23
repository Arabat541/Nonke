# Nonké : étape Fournisseurs (design)

22 déc. 2026 · @Elysé Assandé

L’étape Fournisseurs remplace le texte libre « Fournisseur » de l’arrivage par une vraie fiche, suit ce que chaque boutique doit à chaque fournisseur et gère le renvoi d’un appareil défectueux sous garantie fournisseur. Elle se place juste après la caisse, comme nouvelle étape 6, avant le troc.

Référence : SPEC.md (« Règles métier > Caisse », « Modèle de données », « Rôles, permissions et écrans ») et les designs des étapes 2 à 4.

## Intention et objectifs

Aujourd’hui un arrivage enregistre le stock, mais l’argent qui part chez le grossiste n’est suivi nulle part : ni ce qui reste dû, ni ce qui a été payé, ni l’appareil défectueux renvoyé. Cette étape donne au patron, boutique par boutique et au total, une réponse fiable à trois questions : combien je dois à qui, quand, et que me doit le fournisseur en retour.

**Fin d’étape** : un arrivage à crédit chez un grossiste, payé en deux fois dont une depuis la caisse, puis un téléphone défectueux renvoyé contre un avoir. Le solde du fournisseur, le stock et la caisse du jour tombent justes.

- **Objectifs** : fiches fournisseurs communes ; arrivage qui choisit un fournisseur dans la liste ; achat payé comptant, en partie ou à crédit avec une date limite ; paiements partiels, depuis la caisse ou hors caisse ; solde dû par fournisseur et par boutique ; retours fournisseur (appareil par IMEI, accessoire par quantité) réglés par avoir, remplacement ou réparation ; garantie fournisseur visible sur la fiche appareil ; reprise des arrivages déjà saisis ; deux rapports ; tests de chaque règle.
- **Non-objectifs** : bon de commande avant arrivage ; tarifs ou catalogue propres à un fournisseur ; devises autres que le FCFA ; comptabilité générale (TVA, grand livre) ; message automatique au fournisseur ; paiement mobile money automatique. Un client de troc n’est pas un fournisseur, ni un réparateur externe : le coût de réparation reste saisi sur l’appareil.
- **Anti-objectifs** : un solde fournisseur différent de la somme de ses achats, avoirs et paiements ; un paiement ou un avoir modifié ou supprimé ; une sortie de caisse sans motif ni auteur ; un montant d’achat ou un solde fournisseur montré à qui n’a pas `marges.voir` ; un appareil renvoyé au fournisseur encore vendable ; un IMEI rendu deux fois pour le même achat ; une dette d’une boutique lue depuis une autre.

## Point de départ dans le code

L’étape s’appuie sur l’arrivage de l’étape 2 sans le réécrire : elle ajoute un fournisseur, un total et un suivi d’argent autour de lui. État lu sur la branche main (étapes 1 à 4 fusionnées, PR #4).

| Élément | Ce qui existe | Ce que l’étape change |
| --- | --- | --- |
| Arrivage | Table `purchases` : `supplier` (texte 120), `invoice_number`, `purchased_on`, `idempotency_key`. Action `RecordPurchase`, droit `stock.acheter` | `supplier_id` obligatoire à la place du texte, total figé, montant payé à l’arrivage, date limite de paiement, garantie fournisseur |
| Lignes d’achat | Aucune table : chaque ligne est un `stock_movements` de type `achat` (`unit_cost`, document = l’arrivage) ; la fiche arrivage recalcule le total depuis ces mouvements | Le total est enregistré sur l’arrivage ; les quantités achetées et rendues se lisent toujours dans les mouvements |
| Appareil | `devices.acquisition_cost`, `origin` (`achat`, `troc`), un appareil revendu puis racheté garde sa ligne (nouveau cycle) | Nouveau statut `retour_fournisseur` ; la fiche affiche le fournisseur et la fin de garantie du dernier achat |
| Mouvements | Type `MovementType`, ajout seul | Nouveau type `retour_fournisseur` |
| Argent | `payments` (ajout seul) ne porte que des ventes ; la caisse (`cash_movements`, clôture) arrive à l’étape 5 | Les paiements fournisseur et les avoirs remboursés en espèces deviennent des mouvements de caisse |
| Droits | `stock.acheter` (patron, ouvrable à un gérant), `marges.voir`, `caisse.sortie` (patron) | Deux droits ajoutés (voir « Droits et journal ») |
| Inventaire | `InventoryGuard` bloque arrivages et transferts pendant un inventaire ouvert | Bloque aussi les retours fournisseur |
| Correction | `CorrectDevice` laisse le patron corriger `acquisition_cost` sans mouvement | Corriger le prix d’un appareil d’un arrivage ajuste aussi le total dû de cet arrivage |

Point d’attention : la SPEC prévoit déjà que les sorties de caisse pour « achat de stock » exigent un motif, et le design de l’étape 2 dit que « l’étape 5 rattachera la sortie de caisse à l’arrivage ». Si cette étape est ajoutée, ce rattachement lui revient, et l’étape 5 n’a besoin que d’une table de caisse capable de pointer vers un document (voir « Place dans le plan »).

## Règles métier

Le fournisseur est commun à tout le réseau, mais chaque dette, chaque paiement et chaque retour appartient à une boutique, comme une vente. Chaque règle ci-dessous doit avoir son test.

### Fiche fournisseur

- Commune à toutes les boutiques, comme le catalogue et les clients. Jamais supprimée, seulement archivée.
- Contenu : nom (unique), contact (nom de la personne), téléphone et second numéro (10 chiffres, `Phone::normalize`, facultatifs), ville et adresse (ex. « Adjamé, marché Roxy »), délai de paiement habituel en jours (0 = comptant), garantie habituelle en jours (0 = sans garantie), note libre.
- Un nom proche d’un fournisseur existant demande une confirmation (`SimilarName`, comme pour les modèles).
- Un fournisseur se crée depuis la liste ou directement depuis l’arrivage, comme un modèle manquant aujourd’hui.
- Un fournisseur archivé ne se choisit plus pour un nouvel arrivage et garde tout son historique. L’archivage est refusé tant qu’une boutique lui doit de l’argent ou qu’il lui doit un avoir.

### Achat et dette, à l’arrivage

- Le fournisseur se choisit dans la liste : il est obligatoire, le texte libre disparaît.
- Le total de l’arrivage est figé à l’enregistrement : somme des prix d’achat des appareils, plus quantité × prix unitaire des accessoires.
- Règlement à l’arrivage : « payé en entier », « payé en partie » (montant saisi) ou « à crédit ». Le montant payé ne dépasse pas le total. Un montant payé à l’arrivage suit les règles des paiements ci-dessous.
- Date limite de paiement : date de l’arrivage + délai habituel du fournisseur, modifiable. Elle est obligatoire dès qu’il reste quelque chose à payer.
- Garantie de l’arrivage : garantie habituelle du fournisseur, modifiable. Fin de garantie d’un appareil = date de l’arrivage + garantie.
- Reste dû d’un arrivage = total − paiements imputés − avoirs imputés ± corrections. Son état se calcule à la lecture : payé, payé en partie, à payer, en retard (date limite dépassée et reste dû > 0). Aucune pénalité ni intérêt fournisseur.
- Solde d’un fournisseur pour une boutique = somme des restes dus de ses arrivages − avoirs disponibles. Le patron voit aussi le total du réseau.
- Le patron corrige le prix d’achat d’un appareil (`CorrectDevice`) : la différence corrige le total de son arrivage, donc le reste dû, avec la trace au journal. Si le reste dû devient négatif, l’excédent devient un avoir disponible.

### Paiements fournisseur

- Un paiement porte : fournisseur, boutique, montant > 0, date, moyen (espèces ou mobile money avec réseau et référence), source et note facultative.
- **Source « caisse de la boutique »** : le paiement crée une sortie de caisse du même montant et du même moyen, motif « Paiement fournisseur {nom} », document = le paiement. Date = aujourd’hui, refusé si la journée est déjà clôturée. En espèces, refusé si le solde d’espèces calculé de la caisse est insuffisant.
- **Source « hors caisse »** : argent payé par le patron lui-même (sa poche, sa banque). Aucun mouvement de caisse ; la date peut être antérieure. Réservé au patron.
- Imputation : le paiement règle les arrivages de ce fournisseur dans cette boutique, de la date limite la plus ancienne à la plus récente, sauf si l’auteur choisit un arrivage précis. Un paiement supérieur au solde dû est refusé (pas d’avance au fournisseur en V1).
- Ajout seul, comme `payments` : une erreur se corrige par une annulation (patron, motif obligatoire), qui écrit une ligne inverse. Si le paiement venait de la caisse, l’annulation rentre le montant en caisse le jour même, ou est refusée si cette journée est clôturée sans accord du patron.
- Un jeton unique par formulaire empêche un double paiement après un double clic ou une coupure.

### Retours fournisseur

1. **Ouverture** : la boutique choisit les articles à renvoyer, avec un motif obligatoire. Un appareil se choisit par IMEI : il est dans la boutique, au statut `en_stock`, `pret_a_vendre` ou `a_reparer`, et son dernier mouvement d’entrée est un achat chez ce fournisseur. Un accessoire se choisit par arrivage : quantité ≤ quantité achetée sur cet arrivage − déjà rendue, et ≤ stock.
2. **Envoi** : l’appareil passe au statut `retour_fournisseur` (pas vendable, pas transférable, absent du stock par défaut). L’accessoire sort du stock. Un mouvement `retour_fournisseur` est écrit par ligne (−1 ou −n). L’app avertit sans bloquer si la garantie fournisseur est dépassée (« hors garantie depuis le … »), car le fournisseur reste libre d’accepter.
3. **Réponse du fournisseur, ligne par ligne** :
   - *Avoir* : montant proposé = prix d’achat de la ligne, modifiable à la baisse si le fournisseur retient une part. L’appareil passe au statut final `rendu`.
   - *Remplacement* : saisie de l’IMEI de l’appareil donné en échange, du même modèle et du même état. Il entre en stock au même prix d’achat et garde le prix de vente de l’appareil rendu, comme un transfert. L’appareil rendu passe à `rendu`. Aucun argent ne bouge.
   - *Réparé* : le même appareil revient à son statut d’avant le retour, mouvement +1. Des frais facturés par le fournisseur s’ajoutent à son coût de réparation et au solde dû.
   - *Refusé* : l’appareil revient au statut `a_reparer`, mouvement +1.
4. **Clôture** : le retour se clôt quand chaque ligne a sa réponse. Un retour encore envoyé après un délai réglable (14 jours, réglable par le patron) apparaît en alerte, calculée à la lecture comme l’alerte des transferts.

- Un avoir s’impute d’abord sur le reste dû le plus ancien de ce fournisseur dans la boutique. S’il n’y a rien à payer, il reste « avoir disponible ». Le fournisseur peut aussi le rembourser : entrée de caisse « Remboursement fournisseur » ou hors caisse, selon la même règle de source.
- Un accessoire rendu sort au coût moyen de sa ligne, qui ne change pas, comme pour une vente ; l’avoir, lui, vaut le prix unitaire de l’arrivage.
- Un IMEI déjà `rendu` qui revient plus tard par un arrivage rouvre sa fiche, comme un appareil vendu aujourd’hui.
- Pendant un inventaire ouvert, l’envoi et les réponses qui bougent le stock sont refusés, comme un arrivage (`InventoryGuard`).
- Un appareil d’origine troc n’a pas de fournisseur et ne se renvoie jamais.
- **Lien avec le SAV (étape 5)** : un appareil rendu par un client sous garantie entre en stock « à réparer ». S’il est encore sous garantie fournisseur, sa fiche le signale et propose « Renvoyer au fournisseur ». Rien n’est automatique.

### Actions

Dans `app/Actions/Suppliers`, chacune en une transaction avec `lockForUpdate`, levant `StockRuleViolation` et exposant un `allowed()` statique, comme `app/Actions/Stock` et `app/Actions/Sales`. Ordre des verrous : boutique, puis arrivages par id, puis appareils et lignes d’accessoires.

1. `RecordPurchase` (modifiée) : fournisseur, total, règlement, date limite, garantie.
2. `RecordSupplierPayment` et `CancelSupplierPayment`.
3. `SendSupplierReturn` et `ResolveSupplierReturnLine`.
4. `RefundSupplierCredit` : avoir remboursé par le fournisseur.
5. `CorrectDevice` (modifiée) : ajuste le total de l’arrivage.

## Données

La dette se tient dans un grand livre fournisseur en ajout seul, sur le modèle de `stock_movements` : chaque achat, paiement, avoir ou correction y écrit une ligne, et un solde est toujours une somme de lignes.

### Approches considérées

| Sujet | Options | Choix et raison |
| --- | --- | --- |
| Suivi de la dette | (a) recalculée à la lecture depuis arrivages, paiements et avoirs ; (b) grand livre en ajout seul, une ligne par fait d’argent, rattachée à un arrivage quand elle le concerne | **(b)** : la preuve reste intacte comme pour le stock ; reste dû d’un arrivage et solde d’un fournisseur sont deux sommes simples ; une correction est une ligne de plus, jamais une modification. |
| Portée du fournisseur | (a) un fournisseur par boutique ; (b) fiche commune, dettes par boutique | **(b)** : les mêmes grossistes servent plusieurs boutiques ; c’est déjà la règle des clients (fiche commune, dette rattachée à la boutique de la vente). |
| Lignes d’achat | (a) nouvelle table `purchase_items` ; (b) lire les mouvements `achat` existants | **(b)** : pas de double saisie ni de reprise des arrivages déjà faits ; la quantité rendue se compare aux mouvements de l’arrivage. |
| Ancien texte `supplier` | (a) supprimer la colonne ; (b) la garder comme copie du nom au moment de l’achat | **(b)** : même logique que `sale_items.label` ; l’historique reste lisible si un fournisseur est renommé. |

### Tables

- `suppliers` (commune, **sans** `BelongsToShop`) : `name` (unique, 120), `contact_name`, `phone` et `phone2` (char 10, nullable, index sur `phone`), `city`, `address`, `payment_terms_days` (défaut 0), `warranty_days` (défaut 0), `note`, `archived_at`, timestamps. Journal via activitylog, nom `fournisseur`, rangé sous `shop_id` null comme les clients.
- `purchases` (modifiée) : + `supplier_id` (clé étrangère, nullable en base le temps de la reprise, obligatoire dans `PurchaseRequest`), + `total` (entier), + `due_on` (date, nullable), + `warranty_days` (entier, défaut 0). `supplier` reste, rempli avec le nom du fournisseur choisi. Index (`shop_id`, `supplier_id`), (`shop_id`, `due_on`).
- `supplier_ledger_entries` (`BelongsToShop`, ajout seul, refuse mise à jour et suppression) : `supplier_id`, `purchase_id` (nullable : un avoir non imputé n’a pas d’arrivage), `type` (`achat`, `paiement`, `avoir`, `correction`, `frais_reparation`, `remboursement_avoir`, `annulation`), `amount` signé (+ la boutique doit plus, − elle doit moins), `document_type`/`document_id`, `user_id`, `created_at`. Index (`shop_id`, `supplier_id`), (`purchase_id`). Reste dû d’un arrivage = somme de ses lignes ; avoir disponible = somme des lignes sans arrivage ; solde = somme de tout.
- `supplier_payments` (`BelongsToShop`, ajout seul) : `supplier_id`, `kind` (`paiement` | `annulation`), `method`, `network`, `reference` (mêmes règles que `payments`), `amount` (> 0), `source` (`caisse` | `hors_caisse`), `paid_on`, `note`, `cancels_id` (nullable), `user_id`, `idempotency_key` (unique), `created_at`. Un paiement imputé sur trois arrivages écrit trois lignes de grand livre.
- `supplier_returns` (`BelongsToShop`) : `supplier_id`, `number` (`{receipt_prefix}-R0001`, séquence par boutique sous le verrou de la boutique), `status` (`envoye`, `clos`), `reason`, `sent_at`, `closed_at`, `user_id`, `idempotency_key`, timestamps.
- `supplier_return_lines` : `supplier_return_id`, `purchase_id`, `item_type`/`item_id` (`device` ou `product`), `quantity`, `unit_cost` (prix de l’arrivage), `previous_status`, `outcome` (nullable : `avoir`, `remplacement`, `repare`, `refuse`), `credit_amount`, `replacement_device_id`, `repair_fee`, `resolved_by`, `resolved_at`, `note`.
- `devices` (modifiée) : + `purchase_id` (nullable, dernier arrivage, remis à jour à chaque nouveau cycle, vide pour un troc), pour lire vite le fournisseur et la fin de garantie. `DeviceStatus` gagne `retour_fournisseur` (« Chez le fournisseur ») et `rendu` (« Rendu au fournisseur »), hors de `sellable()`.
- `MovementType` gagne `retour_fournisseur` (« Retour fournisseur ») et `remplacement_fournisseur` (« Remplacement fournisseur »).
- Caisse (étape 5) : `cash_movements` doit porter un document facultatif (`document_type`/`document_id`) et accepter les motifs `paiement_fournisseur` et `remboursement_fournisseur`.
- `settings` : `retour_fournisseur_alerte_jours` (défaut 14).
- Alias morph : `supplier`, `supplier_payment`, `supplier_return`.

## Reprise du champ texte existant

L’app n’est pas encore en service (la mise en service est l’étape 9), donc la reprise ne touche que des données d’essai : une migration simple suffit, sans écran de fusion.

1. Créer un fournisseur par nom distinct de `purchases.supplier`, après avoir retiré les espaces en trop et ignoré les majuscules. « Grossiste Adjamé » et « grossiste  adjamé » donnent une seule fiche ; deux orthographes différentes restent deux fiches, que le patron archive au besoin.
2. Remplir `purchases.supplier_id` et recopier le nom de la fiche dans `supplier`.
3. Calculer `purchases.total` depuis les mouvements `achat` de chaque arrivage (somme de quantité × `unit_cost`), c’est-à-dire ce qui a été enregistré à l’époque.
4. Écrire pour chaque arrivage une ligne `achat` (+ total) et une ligne `paiement` hors caisse (− total) avec la note « Reprise : réputé payé ». Aucune fausse dette n’apparaît.
5. Remplir `devices.purchase_id` avec l’arrivage du dernier mouvement `achat` de chaque appareil.
6. `warranty_days` = 0 et `due_on` vide pour les arrivages repris.
7. La méthode `down()` remet le texte et retire les colonnes et tables ajoutées.

Les données d’essai (`DemoSeeder`) passent par les actions : trois fournisseurs, un arrivage payé comptant, un à crédit en retard, un payé en partie depuis la caisse, un retour clôturé par un avoir et un retour encore chez le fournisseur.

## Droits et journal

Trois droits s’ajoutent à `config/nonke_permissions.php`, dans le groupe « Stock et SAV ». Le montant d’un arrivage révèle les prix d’achat : tout total, solde, avoir ou paiement fournisseur reste donc caché sans `marges.voir`, comme aujourd’hui pour les coûts.

| Droit | Patron | Gérant par défaut | Vendeur par défaut |
| --- | --- | --- | --- |
| `fournisseurs.gerer` : créer et modifier les fiches fournisseurs | Oui | Non | Non |
| `fournisseurs.payer` : payer un fournisseur depuis la caisse de sa boutique | Oui | Non | Non |
| `fournisseurs.retourner` : renvoyer un article au fournisseur et noter sa réponse | Oui | Oui | Non |

- Un utilisateur avec `stock.acheter` crée un fournisseur manquant depuis l’arrivage, sans `fournisseurs.gerer`.
- Payer depuis la caisse avec `fournisseurs.payer` ne demande pas `caisse.sortie`, sur le modèle du remboursement de SAV dans la SPEC. Un gérant à qui le patron ouvre ce droit voit le reste dû de chaque arrivage, jamais les prix ligne par ligne.
- Réservé au patron : paiement et remboursement d’avoir hors caisse, annulation d’un paiement, archivage d’un fournisseur, retour d’un appareil acheté par une autre boutique.
- La liste des fournisseurs (nom, contact, numéros) est visible de qui a `stock.acheter`, `fournisseurs.gerer`, `fournisseurs.payer` ou `fournisseurs.retourner` ; les montants seulement avec `marges.voir`.
- Un gérant ou un vendeur ne voit jamais les dettes, paiements et retours d’une autre boutique (global scope `shop`).

**Journal**, nom `fournisseur` : création et modification d’une fiche (sous `shop_id` null) ; paiement (montant, moyen, source) ; annulation de paiement avec motif ; envoi d’un retour ; chaque réponse (avoir et montant, remplacement et nouvel IMEI, réparation et frais, refus) ; remboursement d’avoir ; correction du total d’un arrivage, avant et après. Rangé sous la boutique du document. `ActivityPresenter` gagne les lignes correspondantes.

## Écrans

Cinq écrans nouveaux et quatre retouches, pensés d’abord pour le téléphone comme le reste de l’app.

1. **Fournisseurs** (menu, sous « Plus » pour respecter `Navigation::bottom`) : recherche par nom ou numéro, solde de la boutique consultée et mention « en retard » avec `marges.voir`, tri par solde ou par retard, pagination 25. Le patron en vue « toutes les boutiques » voit le total du réseau.
2. **Fiche fournisseur** : coordonnées (bouton « Appeler » et lien WhatsApp vers le numéro, sans envoi automatique), délai et garantie habituels ; avec `marges.voir`, solde par boutique, arrivages avec leur reste dû et leur date limite, paiements, avoirs disponibles ; retours en cours. Boutons selon les droits : Payer, Nouveau retour, Modifier, Archiver.
3. **Payer un fournisseur** : montant (le solde dû est proposé), moyen, réseau et référence si mobile money, source (caisse ou hors caisse pour le patron), arrivage précis ou imputation automatique, note. L’écran montre avant validation les arrivages qui seront réglés.
4. **Nouveau retour fournisseur** : saisie de l’IMEI (le fournisseur et l’arrivage sont trouvés seuls) ou choix d’un accessoire et de son arrivage, quantité, motif, mention de la garantie fournisseur. Brouillon gardé dans le navigateur, jeton unique.
5. **Fiche retour** : lignes et leur réponse ; pour chaque ligne en attente, les boutons Avoir, Remplacement, Réparé, Refusé. Une liste « Retours fournisseur » (en cours, en alerte, clos) se trouve sous l’onglet Stock.

**Retouches**

- **Nouvel arrivage** : champ fournisseur avec recherche et création sur place ; bloc « Règlement » (payé en entier, en partie, à crédit ; moyen et source ; date limite proposée) et garantie proposée. Total affiché en direct.
- **Fiche arrivage** : fournisseur cliquable ; avec `marges.voir`, total, reste dû, date limite, état (payé, en partie, à payer, en retard) et paiements imputés.
- **Fiche appareil** : fournisseur et fin de garantie fournisseur du dernier achat, bouton « Renvoyer au fournisseur » si le statut le permet ; historique avec les mouvements de retour et de remplacement liés à leur retour.
- **Accueil** : « Fournisseurs à payer cette semaine » et « Paiements en retard » (avec `marges.voir`), « Retours fournisseur en alerte » (boutique).

Caisse (écran de l’étape 5) : un paiement fournisseur depuis la caisse apparaît dans les mouvements du jour avec un lien vers le paiement, et entre dans le solde calculé de la clôture.

## Rapports

Deux rapports s’ajoutent aux quatre de la SPEC, et deux rapports existants gagnent une colonne. Ils se construisent à l’étape des rapports, avec les mêmes règles : droit `rapports.voir`, filtre boutique (une, plusieurs, toutes), exports PDF et Excel en tâche de fond.

| Rapport | Contenu | Filtres |
| --- | --- | --- |
| Dettes fournisseurs (nouveau) | Solde par fournisseur et par boutique, à payer dans les 7 et 30 jours, en retard avec le nombre de jours, avoirs disponibles | Boutique, fournisseur, état |
| Achats et qualité par fournisseur (nouveau) | Montant acheté, nombre d’appareils et d’accessoires, appareils rendus et taux de retour, avoirs obtenus, bénéfice des appareils vendus venant de ce fournisseur | Période, boutique, fournisseur, neuf ou occasion |
| Bénéfice par téléphone (existant) | + colonne fournisseur | + filtre fournisseur |
| Caisse du jour (existant) | Les paiements fournisseur et les remboursements d’avoir apparaissent comme des lignes de caisse à part | Inchangés |

Contrôle de recoupement, comme le prévoit la fin de l’étape des rapports : le total du rapport « Dettes fournisseurs » égale la somme du grand livre, boutique par boutique et au total, et les paiements depuis la caisse égalent les sorties de caisse de même motif.

Le tableau de bord regroupé du patron gagne une tuile « À payer aux fournisseurs » (total dû et montant en retard par boutique).

## Tests

Une règle = au moins un test, sur la base MySQL `nonke_test` comme les étapes précédentes. Après chaque scénario, un invariant est vérifié : le solde de chaque fournisseur par boutique égale la somme de ses lignes de grand livre, et la quantité de chaque accessoire égale la somme de ses mouvements.

- **Fiche** : nom unique, nom proche demande confirmation, fournisseur archivé refusé sur un arrivage, archivage refusé avec un solde ou un avoir, création depuis l’arrivage avec `stock.acheter` seul.
- **Arrivage** : fournisseur obligatoire, total figé et exact (appareils + accessoires), payé en entier → reste dû 0, en partie → reste dû exact, à crédit sans date limite refusé, montant payé > total refusé, jeton idempotent (une seule dette après deux envois), date limite proposée selon le délai du fournisseur, arrivage refusé pendant un inventaire (déjà testé, à garder vert).
- **Paiement** : imputation de la date limite la plus ancienne à la plus récente, imputation sur un arrivage choisi, paiement supérieur au solde refusé, source caisse → sortie de caisse du même montant et moyen, espèces insuffisantes refusées, journée clôturée refusée, hors caisse réservé au patron, mobile money sans référence refusé, annulation avec motif écrit une ligne inverse et rentre l’argent en caisse, paiement non modifiable ni supprimable, jeton idempotent.
- **Retour** : IMEI d’un autre fournisseur, d’un troc, vendu, réservé ou en transit refusé ; même IMEI rendu deux fois refusé ; quantité d’accessoire > acheté − déjà rendu refusée ; appareil au statut `retour_fournisseur` non vendable et non transférable ; avoir → statut `rendu`, imputé sur le reste dû le plus ancien, sinon avoir disponible ; remplacement → nouvel IMEI au même coût et au même prix de vente ; réparé → statut d’avant et frais ajoutés au coût et à la dette ; refusé → `a_reparer` ; avertissement hors garantie sans blocage ; retour refusé pendant un inventaire ; IMEI `rendu` rouvert par un nouvel arrivage ; alerte après le délai réglé.
- **Correction** : prix d’achat corrigé par le patron → total et reste dû de l’arrivage corrigés, excédent en avoir.
- **Droits et portée** : gérant sans `marges.voir` ne voit aucun montant fournisseur (listes, fiches, arrivage, accueil) ; vendeur sans accès ; gérant de la boutique A ne lit ni les dettes ni les paiements ni les retours de B ; `fournisseurs.payer` sans `caisse.sortie` suffit pour payer depuis la caisse ; retour d’un appareil acheté par une autre boutique réservé au patron.
- **Reprise** : migration sur des arrivages d’essai → un fournisseur par nom normalisé, totaux égaux aux mouvements, solde nul, `devices.purchase_id` rempli.

## Place dans le plan et impact

L’étape se place juste après la caisse, comme nouvelle étape 6 : elle a besoin des mouvements de caisse pour payer un fournisseur, et rien de ce qui suit n’a besoin d’elle pour avancer.

| Option | Pour | Contre |
| --- | --- | --- |
| **Après la caisse, nouvelle étape 6** (retenu) | La caisse existe, les paiements s’y branchent ; le troc et le crédit ne changent pas ; les rapports trouvent les données prêtes | Le troc, cœur de l’app, recule d’une étape |
| Avant les rapports, nouvelle étape 8 | Le troc et le crédit arrivent plus tôt | Les dettes fournisseurs restent sur papier plus longtemps ; même travail au final |
| Dans l’étape 5 en cours | Une seule étape caisse complète | Alourdit une étape déjà commencée, plus dure à valider |

**Plan retenu**

1. Fondations et boutiques (fusionnée)
2. Catalogue et stock (fusionnée)
3. Transferts et inventaire (fusionnée)
4. Clients et vente comptant (fusionnée)
5. Caisse et SAV (en cours)
6. **Fournisseurs** (nouvelle)
7. Troc
8. Vente à crédit
9. Rapports et exports
10. Durcissement et mise en service

**Impact sur les autres étapes**

- **Étape 5, caisse (en cours)** : prévoir dans `cash_movements` un document facultatif (`document_type`/`document_id`) et des motifs extensibles. Ne pas construire la « sortie de caisse rattachée à l’arrivage » annoncée par le design de l’étape 2 : elle passe à l’étape Fournisseurs. Le SAV (échange) reste tel quel ; le lien vers le retour fournisseur viendra ensuite. Le code local de l’étape 5 n’est pas encore sur GitHub : ce point est à vérifier dessus.
- **Troc** : aucun changement. Un appareil repris a `purchase_id` vide et ne se renvoie pas au fournisseur.
- **Vente à crédit** : aucun changement. Le grand livre fournisseur suit les mêmes règles d’ajout seul que les échéances.
- **Rapports** : deux rapports de plus, une colonne et un filtre fournisseur sur « Bénéfice par téléphone », une tuile sur le tableau de bord.
- **Mise en service** : le test de charge avec plus de dix boutiques inclut des arrivages à crédit et des paiements ; les fiches fournisseurs réelles se saisissent avant l’essai de deux semaines à Abengourou.
- **Documents à mettre à jour** : SPEC.md (périmètre de la V1, une section « Règles métier > Fournisseurs », les tables, les trois droits, les écrans, les rapports, le plan en dix étapes) et la section « Build order » de CLAUDE.md. Ce document peut servir de base au design `docs/superpowers/specs/` de l’étape.
