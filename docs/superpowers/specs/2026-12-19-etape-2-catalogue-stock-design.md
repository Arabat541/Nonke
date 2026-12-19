# Étape 2 — Catalogue et stock : design

Validé par le patron le 19/12/2026 (plan d'une page accepté). Référence générale : [SPEC.md](../../../SPEC.md), sections « Plusieurs boutiques », « Règles métier > Vente », « Modèle de données », « Rôles, permissions et écrans ».

## Intention

Donner à chaque boutique un stock fiable : des modèles communs, chaque téléphone ou tablette suivi par son IMEI, les accessoires suivis par quantité, chaque entrée tracée dans un historique qu'on ne modifie jamais, et des prix de vente fixés par les bonnes personnes. Les étapes 3 (transferts, inventaire), 4 (vente) et 6 (troc) écriront dans ce même stock.

**Fin d'étape (SPEC.md)** : ajouter un téléphone et un accessoire dans une boutique, puis lire leur historique.

## Objectifs / non-objectifs / anti-objectifs

- Objectifs : catalogue commun, arrivage (achat fournisseur), stock par boutique, fiche appareil, fiche accessoire, prix de vente, historique des mouvements, tests des règles ci-dessous.
- Non-objectifs : troc, transferts, inventaire, vente, caisse, coût de réparation (étapes 3 à 6). L'arrivage n'écrit rien en caisse ; l'étape 5 rattachera la sortie de caisse à l'arrivage. Aucun code du blocage à distance (seulement le champ).
- Anti-objectifs : un même IMEI sur deux lignes ; un appareil neuf qui reçoit un prix d'un autre que le patron ; un vendeur qui fixe un prix ; un gérant qui voit un prix d'achat ; un mouvement de stock modifié ou supprimé ; une quantité d'accessoire qui ne correspond plus à ses mouvements ; une donnée d'une boutique lue depuis une autre.

## Décisions du patron (cette étape)

1. **Droit séparé pour les achats de stock** : nouveau droit `stock.acheter` « Enregistrer un achat de stock ». Toujours actif pour le patron, désactivé par défaut pour le gérant et le vendeur ; le patron l'ouvre à un gérant précis. Un gérant qui l'a saisit un prix d'achat, puis ne le revoit nulle part (il n'a pas `marges.voir`).
2. **Coût moyen pondéré** pour les accessoires : 10 pièces à 1 500 puis 10 à 1 800 donnent 1 650 FCFA, arrondi au franc.

## Approches considérées

| Sujet | Options | Choix et raison |
| --- | --- | --- |
| Quantité d'un accessoire | (a) recalculée à chaque lecture depuis les mouvements ; (b) quantité gardée sur la ligne de stock + historique des mouvements jamais modifié, écrits ensemble dans une transaction avec verrou | **(b)** : lecture rapide avec plus de dix boutiques et des années d'historique ; l'historique reste la preuve ; l'inventaire (étape 3) corrige un écart par un mouvement « ajustement ». |
| Accessoires | (a) une table `products` par boutique avec le nom ; (b) fiche commune `accessories` + ligne de stock `products` par boutique | **(b)** : le catalogue est commun (règle du patron), le prix et la quantité sont propres à la boutique ; un transfert (étape 3) retrouve le même article dans l'autre boutique. |
| Appareil revendu puis repris | (a) nouvelle ligne par passage ; (b) une ligne par IMEI, nouveau cycle dans son historique | **(b)** : respecte « IMEI unique » et donne l'historique complet de l'appareil. |
| Prix d'un appareil neuf | (a) droit `prix.fixer_neuf` cochable pour un gérant ; (b) réservé au patron, quel que soit le droit | **(b)** (choix du builder, consigne « le patron seul ») : le droit `prix.fixer_neuf` devient non cochable pour un gérant ou un vendeur. |

## Design

### Données

- `phone_models` (commun) : `brand`, `name`, `category` (`telephone`, `tablette`, `autre`), `is_active`. Unique (`brand`, `name`).
- `accessories` (commun) : `name`, `category` (texte libre court, ex. « Chargeur »), `is_active`. Unique `name`.
- `products` (par boutique, `BelongsToShop`) : `shop_id`, `accessory_id`, `quantity` (≥ 0), `alert_threshold` (défaut 0), `average_cost` (entier), `sale_price` (entier, nullable). Unique (`shop_id`, `accessory_id`).
- `devices` (par boutique) : `shop_id`, `phone_model_id`, `imei` (15 chiffres, unique dans tout le réseau), `condition` (`neuf`, `occasion`), `status` (`en_stock`, `a_reparer`, `pret_a_vendre`, `en_transit`, `vendu`), `origin` (`achat`, `troc`), `acquisition_cost` (prix d'achat ou de reprise), `repair_cost` (0), `sale_price` (nullable), `storage` et `color` (facultatifs), `lock_status` (`aucun` par défaut, pour le futur blocage à distance, sans code). Index (`shop_id`, `status`).
- `purchases` (« arrivage », par boutique) : `shop_id`, `user_id`, `supplier`, `invoice_number` (facultatif), `purchased_on` (date), `idempotency_key` (unique), timestamps.
- `stock_movements` (par boutique, ajout seul) : `shop_id`, `item_type`/`item_id` (appareil ou ligne d'accessoire), `type` (`achat` à cette étape ; `troc`, `vente`, `annulation`, `transfert_sortie`, `transfert_entree`, `ajustement`, `sav` prévus), `quantity` signée, `unit_cost`, `reason` (facultatif), `document_type`/`document_id` (l'arrivage ici), `user_id`, `created_at`. Index (`shop_id`, `created_at`). Le modèle refuse toute mise à jour et toute suppression.
- Prix de revient d'un appareil = `acquisition_cost + repair_cost`. Vendable = statut `en_stock` ou `pret_a_vendre` et `sale_price` renseigné.

### Arrivage

- Écran réservé au droit `stock.acheter`. Un patron en vue « toutes les boutiques » choisit la boutique dans le formulaire.
- En-tête : fournisseur, n° de facture, date (aujourd'hui par défaut). Lignes : téléphone (modèle, IMEI, état, prix d'achat, prix de vente, capacité, couleur) ou accessoire (article, quantité, prix unitaire, prix de vente si la ligne de stock n'en a pas encore et que l'auteur peut fixer les prix).
- Tout s'enregistre dans une seule transaction ; un jeton unique par formulaire empêche un doublon (double tap, rechargement) ; le brouillon est gardé dans le navigateur jusqu'à l'enregistrement.
- Prix proposé : celui du dernier appareil du même modèle **et du même état** entré dans cette boutique (choix du builder : un neuf et un occasion du même modèle n'ont pas le même prix).
- Champ « prix de vente » : visible pour un appareil neuf seulement par le patron ; pour un occasion ou un accessoire, par qui a `prix.fixer_occasion`. Sinon l'appareil entre sans prix.
- Un modèle ou un accessoire manquant se crée depuis l'arrivage ; un nom proche d'un existant (même marque) demande une confirmation.

### Règles IMEI

- 15 chiffres exactement (les espaces sont retirés). Clé de Luhn fausse : avertissement sous le champ et après l'enregistrement, jamais un blocage.
- Unique dans tout le réseau : un IMEI déjà présent et non vendu est refusé (sans dire dans quelle boutique à un gérant ou un vendeur) ; un IMEI déjà vendu rouvre sa fiche (nouveau cycle : boutique de l'arrivage, nouvel état, nouveau prix d'achat, prix de vente vidé ou fixé, statut `en_stock`).
- Deux fois le même IMEI dans un même arrivage : refusé.

### Changement de boutique d'une ligne

Le trait `BelongsToShop` remet la boutique d'origine si un gérant ou un vendeur change `shop_id`. Une méthode explicite `moveToShop(int $shopId)` autorise ce changement pour une seule sauvegarde (réouverture d'un appareil vendu ici, transferts à l'étape 3).

### Prix de vente

- Appareil neuf : patron seul. Appareil d'occasion et accessoire : droit `prix.fixer_occasion` (patron et gérant par défaut). Vendeur : jamais par défaut.
- Prix inférieur au prix de revient : confirmation demandée (« Ce prix est inférieur au prix de revient »), sans afficher le prix de revient à qui n'a pas `marges.voir`.
- Chaque changement va au journal (nom `prix`) avec ancien et nouveau prix, auteur, date, rangé dans la boutique de l'article.
- Le seuil d'alerte d'un accessoire se règle avec le même droit que son prix (choix du builder).

### Correction d'une fiche appareil

Le patron corrige une erreur de saisie (modèle, IMEI, état, capacité, couleur, prix d'achat) tant que l'appareil n'est pas vendu ; chaque correction va au journal (nom `stock`). Choix du builder : l'IMEI se tape à la main, une erreur doit pouvoir se corriger sans recréer l'appareil.

### Écrans

1. **Stock** (tous les rôles) : onglets Appareils / Accessoires ; filtres statut, état, modèle ; recherche IMEI (partielle) ; mention « sous le seuil » ; bloc « Appareils neufs sans prix » pour le patron ; colonnes de coût seulement avec `marges.voir` ; pagination.
2. **Nouvel arrivage** (droit `stock.acheter`).
3. **Fiche appareil** : identité, statut, prix de vente (modifiable selon les règles), prix de revient (avec `marges.voir`), historique (mouvements + changements de prix et corrections).
4. **Fiche accessoire** (ligne de la boutique) : quantité, seuil, prix, coût moyen (avec `marges.voir`), historique.
5. **Catalogue** (patron) : modèles et accessoires, création, modification, archivage.
6. Accueil : compteurs « appareils neufs sans prix » (patron) et « accessoires sous le seuil ».

### Tests (une règle = au moins un test)

IMEI 15 chiffres / unique réseau / Luhn = avertissement / réouverture d'un vendu ; prix neuf = patron seul ; vendeur jamais ; prix proposé ; confirmation sous le prix de revient sans fuite du coût ; journal des prix ; gérant ne voit jamais le prix d'achat ; coût moyen pondéré ; arrivage atomique et idempotent ; mouvements non modifiables ; isolation entre boutiques (stock, fiches, arrivages, historique).

## Laissé au builder

Noms de routes et de vues, mise en page exacte (dans le style de l'étape 1), pagination (25), messages d'erreur en français.
