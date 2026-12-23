# Étape 6 — Fournisseurs : design

Références : [SPEC.md](../../../SPEC.md) (« Règles métier > Fournisseurs », « Modèle de données », « Rôles, permissions et écrans », étape 6 du plan) et le [cadrage du 22 déc. 2026](2026-12-22-etape-6-fournisseurs-cadrage.md). Le cadrage a été écrit avant la fin de l'étape 5 : **en cas de différence, le présent document l'emporte.** S'appuie sur l'arrivage de l'[étape 2](2026-12-19-etape-2-catalogue-stock-design.md) et la caisse de l'[étape 5](2026-12-19-etape-5-caisse-sav-design.md).

## Intention

Donner au patron, boutique par boutique et au total, une réponse fiable à trois questions : combien je dois à qui, pour quand, et que me doit le fournisseur en retour.

**Fin d'étape (SPEC.md)** : un arrivage à crédit chez un grossiste, payé en deux fois dont une depuis la caisse, puis un téléphone défectueux renvoyé contre un avoir ; le solde du fournisseur, le stock et la caisse du jour tombent justes.

## Décisions du patron

1. **Le paiement fournisseur de l'étape 5 est conservé** (tiroir ou coffre, `purchases.total` figé). Il devient un paiement du compte fournisseur de source « caisse », et les paiements existants sont migrés (23 déc. 2026).
2. **L'avoir revient à la boutique qui a acheté l'appareil**, même s'il a été transféré et renvoyé par une autre. Abengourou achète, B renvoie : la dette d'Abengourou baisse. Même règle pour les frais de réparation facturés et le remboursement d'un avoir. Le retour et les mouvements de stock restent dans la boutique qui renvoie.
3. **Chaque paiement est un document** (`supplier_payments`), relié à une seule ligne de caisse s'il vient de la caisse, et à une ligne de grand livre par arrivage réglé.
4. **Un retour envoyé par erreur s'annule**, tant qu'aucune ligne n'a de réponse.
5. **Un accessoire accepte une réponse partielle** : sur 5 chargeurs renvoyés, 3 en avoir et 2 refusés.
6. **État d'un appareil qui revient du fournisseur** : réparé, il est de nouveau vendable ; remplacé, on indique si le nouveau est neuf ou d'occasion ; refusé, il reste « à réparer », donc invendable jusqu'à l'étape 7 (troc), qui construira la fin de réparation.
7. **Une erreur de saisie se corrige par une correction de compte** : patron seul, montant en plus ou en moins sur un arrivage, motif obligatoire. Pas d'annulation d'arrivage ni de réponse en V1.
8. **Moyens de paiement** : espèces et mobile money seulement, hors caisse compris. Ni virement, ni chèque.
9. **« Arrivage » devient « Facture fournisseur » dans l'app**, avec un onglet « Factures fournisseurs » qui liste toutes les factures de la boutique. Une facture = un seul enregistrement, qui met tous ses articles en stock d'un coup. Seuls les textes affichés changent : code, tables, routes et URL gardent `purchase` / `arrivages`. Dans ce document, « arrivage » désigne la facture fournisseur.

## Objectifs, non-objectifs, anti-objectifs

- **Objectifs** : fiches fournisseurs communes ; arrivage rattaché à un fournisseur, payé en entier, en partie ou à crédit ; dette par fournisseur et par boutique ; paiements depuis la caisse ou hors caisse ; retours réglés par avoir, remplacement ou réparation ; garantie fournisseur sur la fiche appareil ; reprise des arrivages et paiements existants ; un test par règle.
- **Non-objectifs** : bon de commande ; tarifs par fournisseur ; devises ; comptabilité générale ; message automatique ; avance au fournisseur ; compte entre boutiques (B ne « doit » rien à Abengourou). **Les rapports fournisseurs se construisent à l'étape 9** ; cette étape prépare seulement les données et les index.
- **Anti-objectifs** : un solde différent de la somme de ses lignes ; un paiement ou un avoir modifié ou supprimé ; une dette et un avoir disponible en même temps chez le même fournisseur pour la même boutique ; un appareil renvoyé encore vendable ; un prix d'achat montré à qui n'y a pas droit ; une dette d'une boutique lue depuis une autre.

## Approches considérées

| Sujet | Options | Choix et raison |
| --- | --- | --- |
| Lien entre paiement et caisse | (1) document `supplier_payments`, anciennes lignes de caisse rattachées une fois par la migration ; (2) même document, anciennes lignes laissées sur l'arrivage ; (3) la ligne de caisse sert de paiement | **(1), choisi par le patron.** Une seule façon de lire un paiement. (2) oblige écrans et rapports à gérer deux cas pour toujours. (3) ne sait pas représenter un paiement hors caisse, ni un paiement réparti sur plusieurs arrivages. L'app n'est pas en service : le rattachement ne touche que des données d'essai. |
| Suivi de la dette | (a) recalculée depuis les documents ; (b) grand livre en ajout seul | **(b)**, décidé dans la SPEC : chaque solde est une somme de lignes, une correction est une ligne de plus. |
| Portée | (a) fournisseur par boutique ; (b) fiche commune, comptes par boutique | **(b)**, décidé dans la SPEC. |
| Lignes d'achat | (a) table `purchase_items` ; (b) mouvements `achat` existants | **(b)** : aucune double saisie. |

## Le compte fournisseur

Un **compte** = un fournisseur dans une boutique. Table `supplier_ledger_entries` (`BelongsToShop`, refuse mise à jour et suppression) : `shop_id` (la boutique du compte, donc de l'arrivage), `supplier_id`, `purchase_id` (nullable), `type`, `amount` signé (+ la boutique doit plus, − elle doit moins, jamais 0), document morph, `user_id`, `created_at`.

| `type` | `purchase_id` | Signe | Document |
| --- | --- | --- | --- |
| `achat` | oui | + | l'arrivage |
| `paiement` | oui | − | le paiement |
| `avoir` | vide | − | le retour |
| `imputation_avoir` | une ligne avec, une ligne sans | − et + (somme 0) | l'arrivage réglé |
| `correction` | oui | ± | l'arrivage (prix d'achat corrigé, ou correction de compte avec son motif) |
| `frais_reparation` | oui | + | le retour |
| `remboursement_avoir` | vide | + | le paiement (`kind` remboursement) |
| `annulation` | comme la ligne annulée | inverse | le paiement d'annulation |

- **Reste dû d'un arrivage** = somme de ses lignes (≥ 0). **Avoir disponible** = − somme des lignes sans arrivage (≥ 0). **Solde** = somme de tout.
- **Règle d'imputation unique** : après toute écriture sur un compte, si un arrivage passe sous 0, l'excédent devient avoir disponible (paire `imputation_avoir` inversée) ; puis, s'il existe un avoir disponible et un reste dû, l'avoir règle l'arrivage à la date limite la plus ancienne, puis les suivants (date limite, puis id). Un nouvel arrivage consomme donc d'abord l'avoir disponible, avant tout paiement. *(choix du builder : la SPEC dit « l'avoir s'impute d'abord sur le reste dû, sinon il reste disponible » ; on applique la même règle quand la dette arrive après l'avoir)*
- **État d'un arrivage**, à la lecture : payé (reste 0), en retard (`due_on` < aujourd'hui et reste > 0), payé en partie, à payer.
- Une seule classe écrit ce grand livre (comme `App\Support\Cash` pour la caisse), sous le verrou de la boutique du compte.

## Règles

### Fiche fournisseur

`suppliers`, sans `shop_id` : `name` (unique, 120), `contact_name`, `phone`, `phone2` (10 chiffres, facultatifs), `city`, `address`, `payment_terms_days` (0 = comptant), `warranty_days` (0 = sans), `note`, `archived_at`.

- Nom proche d'un existant : confirmation (`SimilarName`).
- Création depuis la liste (`fournisseurs.gerer`) ou depuis l'arrivage (`stock.acheter` suffit).
- Archivage (patron) refusé si un compte, dans n'importe quelle boutique, a un reste dû ou un avoir disponible, ou si un retour est encore chez lui. Un fournisseur archivé ne se choisit plus pour un arrivage ; il peut être réactivé. L'annulation d'un ancien paiement ou une correction reste permise et sa dette reste visible.

### Arrivage

`purchases` gagne `supplier_id`, `due_on`, `warranty_days` ; `supplier` reste comme copie du nom au moment de l'achat ; `total` ne change jamais.

- Fournisseur actif obligatoire. **Garantie** : celle du fournisseur, modifiable. Fin de garantie d'un appareil = date de l'arrivage + `warranty_days` ; 0 = sans garantie.
- **Date limite** : date de l'arrivage + délai habituel, modifiable, jamais avant la date de l'arrivage. Toujours enregistrée, même payé comptant *(choix du builder : une correction peut rouvrir un reste dû)*.
- **Règlement** : payé en entier, en partie ou à crédit. À payer = total − avoir utilisé ; « payé en entier » paie exactement cette somme. Un seul moyen par paiement ; un second moyen se saisit ensuite sur la fiche.
- Sans `fournisseurs.payer`, seul « à crédit » est proposé et accepté par le serveur. Le lieu « coffre » demande aussi `caisse.coffre`, « hors caisse » le patron.
- L'arrivage, son stock, sa dette et son paiement s'écrivent en une transaction : argent insuffisant en caisse → rien n'est enregistré et le brouillon reste.
- **Correction du prix d'achat** (`CorrectDevice`, patron) : la différence s'écrit en `correction` sur l'arrivage de l'appareil (`devices.purchase_id`), dans le compte de la boutique qui a acheté. `purchases.total` reste figé ; la fiche montre « total facturé », « corrections », « reste dû ». Refusée pour un appareil chez le fournisseur ou rendu.
- **Correction de compte** (patron, sur la fiche arrivage) : montant signé non nul, motif obligatoire, jeton unique ; écrit une ligne `correction`. L'écran montre le reste dû et l'avoir disponible avant et après. Elle sert à rattraper une quantité ou un prix d'accessoire mal saisi, ou un avoir noté à tort (+ le montant de l'avoir). Elle ne touche ni la caisse, ni le stock (qui se corrige par inventaire), ni `purchases.total`.
- **Plancher** (décision du patron, 23 déc. 2026) : une correction ne fait jamais descendre la valeur d'une facture (total + corrections) sous 0 ; ramener à 0 exactement est permis. Refus : « La correction dépasse le montant de la facture. » Même règle quand elle vient du prix d'achat d'un appareil. Pas de plafond pour une correction en plus.
- **Limite acceptée en V1** : le fournisseur d'un arrivage ne se change pas. La correction peut ramener la dette du mauvais fournisseur à 0, mais celle du bon ne peut s'ajouter que sur un arrivage existant chez lui.
- Si une correction ou des frais rouvrent un arrivage soldé, sa date limite devient aujourd'hui + délai habituel, pour ne pas naître « en retard » *(choix du builder)*. L'annulation d'un paiement garde la date limite d'origine.

### Paiements

`supplier_payments` (`BelongsToShop`, ajout seul) : `supplier_id`, `kind` (`paiement`, `annulation`, `remboursement_avoir`), `source` (`caisse`, `hors_caisse`), `method`, `network`, `reference`, `amount` > 0, `paid_on`, `reason` ou note, `cancels_id` (unique, nullable), `user_id`, `idempotency_key` (unique, nullable pour un paiement fait avec l'arrivage).

- **Caisse** : exactement une ligne de caisse, même montant signé, même moyen, `source` = le paiement, motif « Paiement fournisseur {nom} ». Règle du solde et argent réservé pendant une clôture : inchangés (`Cash::write`). Date = aujourd'hui.
- **Hors caisse** : patron seul, aucune ligne de caisse, date ≤ aujourd'hui.
- **Imputation** : date limite la plus ancienne d'abord, ou un arrivage choisi. Depuis la fiche arrivage, c'est cet arrivage. Montant ≤ reste dû de ce qui est visé.
- `PaySupplier` est remplacé par l'action `RecordSupplierPayment` ; l'écran de paiement de la fiche arrivage reste.
- **Annulation** (patron, motif obligatoire, une seule fois) : lignes inverses sur les mêmes arrivages. Venant de la caisse, l'argent rentre dans la période en cours, même moyen, dans le lieu choisi (celui d'origine proposé). Une journée clôturée n'est jamais modifiée. Un remboursement d'avoir s'annule de la même façon : sortie de caisse, soumise à la règle du solde.
- **Avoir remboursé** : montant ≤ avoir disponible ; entrée de caisse (`fournisseurs.payer`) ou hors caisse (patron).
- Types de caisse ajoutés : `remboursement_fournisseur` (avoir remboursé) et `annulation_fournisseur`.
- Permis pendant un inventaire ouvert, comme à l'étape 5.

### Retours fournisseur

`supplier_returns` (boutique qui renvoie) : `supplier_id`, `number` (`{receipt_prefix}-R0001`), `status` (`envoye`, `clos`, `annule`), `reason`, dates, auteurs, `idempotency_key`. `supplier_return_lines` : `purchase_id`, article (`device` ou `product`), `quantity`, `unit_cost`, `stock_cost`, `previous_status`, `outcome`, `credit_amount`, `replacement_device_id`, `repair_fee`, `scrapped`, `resolved_by`, `resolved_at`, `note`.

**Envoi** (`fournisseurs.retourner`), un fournisseur par retour :

- *Appareil* par IMEI : dans la boutique, `en_stock`, `pret_a_vendre` ou `a_reparer`, origine achat, `purchase_id` chez ce fournisseur. Acheté par une autre boutique : patron seul ; un gérant voit « Cet appareil doit être renvoyé par le patron », sans nom de boutique.
- *Accessoire* par arrivage **de la même boutique** (un accessoire transféré ne garde pas son arrivage) : quantité ≤ stock, et ≤ acheté − (en attente de réponse + mis en avoir + jeté).
- L'appareil passe `retour_fournisseur`, l'accessoire sort du stock ; mouvement `retour_fournisseur` −1 ou −n. `unit_cost` = prix d'achat (corrigé s'il l'a été) ; `stock_cost` = coût moyen à la sortie pour un accessoire.
- Garantie dépassée ou absente : avertissement, sans blocage.

**Réponse ligne par ligne** (`fournisseurs.retourner`) ; pour un accessoire, sur tout ou partie de la quantité (la ligne est alors scindée) :

| Réponse | Appareil | Accessoire | Compte (boutique de l'arrivage) |
| --- | --- | --- | --- |
| Avoir | statut final `rendu` | rien ne revient | `avoir` : prix d'achat proposé, modifiable à la baisse, > 0 |
| Remplacement | `rendu` ; un nouvel IMEI entre `en_stock`, même modèle, neuf ou occasion selon la saisie, même `acquisition_cost`, même `purchase_id`, `repair_cost` 0 ; prix de vente copié si l'état est le même, vide sinon ; mouvement `remplacement_fournisseur` +1 | +n | rien |
| Réparé | `pret_a_vendre` s'il était `a_reparer`, sinon statut d'avant, +1 ; prix de vente inchangé (à fixer s'il est vide) ; frais ajoutés à `repair_cost` | non proposé | `frais_reparation` si frais > 0 |
| Refusé | `a_reparer`, +1 | remis en stock (+n) ou jeté (trace `perte`, quantité 0) *(choix du builder)* | rien |

- Un remplaçant neuf sans prix attend celui du patron, comme tout appareil neuf. L'écart avec la SPEC (« même état ») est voulu : un appareil vendu neuf puis rendu en SAV est devenu « occasion », et le grossiste peut le remplacer par un neuf.
- L'IMEI de remplacement suit les règles de l'arrivage : format, avertissement Luhn, refusé s'il est déjà en stock quelque part, rouvert s'il est `vendu` ou `rendu`. Le même IMEI que l'appareil renvoyé est refusé (« choisissez Réparé »). La garantie du remplaçant est celle de l'arrivage d'origine.
- Le retour se clôt à la dernière réponse. **Annulation** : même droit que l'envoi, aucune réponse donnée, tout revient à l'état d'avant.
- Inventaire ouvert dans la boutique qui renvoie : envoi, annulation, remplacement, réparé et refusé sont bloqués ; un avoir reste possible, il ne bouge aucun stock.
- Alerte calculée à la lecture : `envoye` depuis plus de `retour_fournisseur_alerte_jours` (14, réglable).
- Un IMEI `rendu` qui revient par un arrivage rouvre sa fiche.
- `retour_fournisseur` et `rendu` ne sont ni vendables, ni transférables, ni listés ou comptés dans le stock par défaut. À l'inventaire, un appareil `retour_fournisseur` lu apparaît « sorti : chez le fournisseur, n° du retour », sans effet.

### Verrous et doublons

Transaction unique par action ; ordre : boutiques concernées par id croissant (celle du retour et celles des comptes), puis fournisseur, retour, arrivages, articles. Chaque formulaire qui écrit de l'argent ou du stock porte un jeton unique ; une réponse déjà donnée est refusée.

## Droits et visibilité

| Droit | Patron | Gérant | Vendeur |
| --- | --- | --- | --- |
| `fournisseurs.gerer` | oui | non | non |
| `fournisseurs.payer` | oui | non | non |
| `fournisseurs.retourner` | oui | oui | non |

- La migration donne `fournisseurs.payer` à ceux qui ont `stock.acheter`, et `fournisseurs.retourner` aux gérants existants : personne ne perd un accès.
- **Montants** (total, reste dû, solde, paiements, avoirs) : `marges.voir`, ou `fournisseurs.payer` pour sa boutique, car on ne paie pas une dette sans la voir. **Prix ligne par ligne** : `marges.voir` seulement.
- **Un gérant sans `marges.voir` note un avoir sans voir le prix d'achat** : il choisit « avoir du montant entier » (aucun montant affiché) ou saisit le montant accordé par le fournisseur. Trop élevé : « Montant supérieur au prix d'achat », sans le chiffre. *(choix du builder : il lève une contradiction du cadrage)*
- Liste et coordonnées : tout titulaire de `stock.acheter`, d'un droit fournisseur ou de `marges.voir`. Mêmes personnes pour le fournisseur et la fin de garantie sur la fiche appareil.
- Patron seul : hors caisse, annulation de paiement, correction de compte, archivage, retour d'un appareil acheté ailleurs.
- Un gérant ne lit jamais le compte, les paiements ou les retours d'une autre boutique. Pour un appareil transféré, il ne voit pas quelle boutique reçoit l'avoir.

**Journal** `fournisseur` : fiche (boutique vide) ; paiement, annulation, remboursement d'avoir, correction (boutique du compte) ; envoi, annulation et réponses d'un retour (boutique du retour). Valeurs avant et après. Une correction garde aussi sa trace `stock` actuelle.

## Écrans

1. **Fournisseurs** (menu, sous « Plus ») : recherche nom ou numéro, solde et « en retard », tri, pagination 25. Patron en vue « toutes » : total du réseau.
2. **Fiche fournisseur** : coordonnées, Appeler, WhatsApp ; solde par boutique ; arrivages avec reste dû et date limite ; paiements ; avoir disponible ; retours. Boutons selon les droits.
3. **Payer** : montant (reste dû proposé), lieu ou hors caisse, moyen, référence, arrivage précis ou automatique, note ; aperçu des arrivages réglés. En vue « toutes », le patron choisit la boutique.
4. **Fiche paiement** : montant, source, arrivages réglés, auteur, bouton Annuler (patron). C'est la cible du lien depuis la caisse.
5. **Nouveau retour** : IMEI (fournisseur et arrivage trouvés seuls) ou accessoire et arrivage ; brouillon dans le navigateur.
6. **Retours** (onglet Stock) et **fiche retour** avec les réponses.
7. **Retouches** : nouvel arrivage (recherche et création du fournisseur, bloc Règlement, garantie, total en direct, avoir utilisé) ; fiche arrivage (état, reste dû, paiements, avoirs, corrections) ; fiche appareil (fournisseur, fin de garantie, « Renvoyer au fournisseur », même après un SAV) ; historique de stock ; réglages (délai d'alerte).
8. **Factures fournisseurs** (onglet Stock) : liste de la boutique consultée, de la plus récente à la plus ancienne ; recherche par numéro de facture ou fournisseur, filtre par état, pagination 25, bouton « Nouvelle facture ». Visible de qui voit les fournisseurs ; total, reste dû, état et filtre par état seulement pour qui voit les montants. Sans numéro : « Sans numéro (n° 12) ».
9. **Accueil** : à payer dans les 7 jours, en retard (qui voit les montants) ; retours en alerte (`fournisseurs.retourner`).

```
Grossiste Adjamé                    [Appeler] [WhatsApp]
Abengourou · Reste dû 265 000 F   dont en retard 115 000 F
[Payer]  [Nouveau retour]
Arrivages
  02/12  F-001   total 415 000   reste 115 000   EN RETARD
  15/12  F-014   total 150 000   reste 150 000   avant le 14/01
Paiements
  10/12  300 000 F   coffre, espèces   par Awa
```

## Reprise de l'existant

1. Un fournisseur par nom distinct (espaces réduits, casse et accents ignorés, comme l'index unique de MySQL) ; `supplier_id` rempli.
2. Chaque arrivage : ligne `achat` (+ `total`), `due_on` = date de l'arrivage, `warranty_days` = 0.
3. Chaque ligne de caisse `fournisseur` liée à un arrivage : un `supplier_payments` (caisse, mêmes montant, moyen, référence, auteur, date), une ligne `paiement`, et la source de la ligne de caisse pointe vers ce paiement. Seule écriture directe tolérée sur la caisse : montant, lieu, moyen, type et date restent identiques.
4. **Le reste affiché par l'étape 5 devient la dette réelle**, sans paiement inventé (le cadrage proposait « réputé payé », avant que les paiements existent).
5. `devices.purchase_id` = arrivage du dernier mouvement `achat` ; vide pour un troc.
6. `down()` remet la source des lignes de caisse sur l'arrivage puis retire colonnes et tables.

Contrôle : avant et après, reste dû de chaque arrivage et soldes de caisse identiques.

## Tests

Une règle = au moins un test. Invariants vérifiés après chaque scénario : chaque reste dû ≥ 0 ; jamais dette et avoir disponible ensemble sur un compte ; un paiement de source caisse = une ligne de caisse de même montant signé, un paiement hors caisse = aucune ; quantité d'un accessoire = somme de ses mouvements.

À couvrir en particulier : avoir d'un appareil transféré crédité à la boutique d'achat et invisible pour le gérant qui renvoie ; avoir consommé par l'arrivage suivant ; correction à la baisse d'un arrivage payé ; annulation d'un paiement après clôture de caisse ; double envoi de chaque formulaire ; réponse partielle ; retour annulé ; appareil revenu de SAV puis réparé (vendable), remplacé par un neuf (sans prix) ou refusé (invendable) ; correction de compte en plus, en moins et après un avoir noté à tort ; droits et cloisonnement ; migration avec un arrivage payé, un payé en partie et un impayé. Les tests des étapes précédentes restent verts, sauf ceux dont la règle change ici (droit de payer, source de la ligne de caisse).

**Scénario de fin d'étape** : celui de la SPEC, au franc près.

## Laissé au builder

Noms de routes, vues, classes et colonnes secondaires ; mise en page dans le style existant ; textes ; index ; données d'essai (trois fournisseurs, un arrivage comptant, un à crédit en retard, un payé en partie depuis la caisse, un retour clos par un avoir, un retour en cours) ; mise à jour de CLAUDE.md et report dans SPEC.md des décisions 2 et 4 à 9, de la visibilité des montants et des choix du builder.
