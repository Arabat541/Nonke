# Étape 7 — Troc : design

Références : [SPEC.md](../../../SPEC.md) (« Troc », « Remise », « Modèle de données », « Rôles, permissions et écrans », étape 7 du plan). S'appuie sur la vente de l'[étape 4](2026-12-19-etape-4-clients-vente-comptant-design.md), la caisse et le SAV de l'[étape 5](2026-12-19-etape-5-caisse-sav-design.md) et les retours de l'[étape 6](2026-12-23-etape-6-fournisseurs-design.md).

## Intention

Le troc est le cœur de l'app. Le vendeur, debout devant le client, doit en une seule opération sortir un téléphone, entrer l'ancien et encaisser la différence, sans reprendre un téléphone bloqué, volé ou à crédit, et sans jamais rendre d'argent.

**Fin d'étape (SPEC.md)** : un troc de bout en bout, toutes les règles testées.

## Décisions du patron

1. **SAV d'un téléphone obtenu en troc** (23 déc. 2026). La boutique ne donne pas d'argent. Elle répare le téléphone à ses frais, ou le remplace par un autre identique à celui choisi lors du troc. Si l'ancien téléphone du client est encore en boutique et que le client le souhaite, on le lui rend **avec son complément**.
2. **Un troc n'est jamais à crédit** (23 déc. 2026). Le complément se paie en entier, tout de suite, en un ou plusieurs moyens. Pas d'acompte, à cette étape comme aux suivantes. Remplace « acompte possible » dans la SPEC.
3. **Ancien téléphone parti : jamais d'argent** (23 déc. 2026). Le client prend un autre téléphone, en annulation comme en SAV. Le complément ne se rend qu'avec l'ancien téléphone.
4. Les règles de la SPEC : prix suggéré, plafond, quatre cas bloquants, complément jamais négatif, un seul reçu.

## À confirmer en validant ce document

1. **Quel autre téléphone** : l'identique sans rien payer ; à défaut, un autre au moins aussi cher, le client payant la différence (règle de l'étape 5). Jamais un moins cher, puisque la différence ne se rend pas.
2. **Réparation d'atelier** : son coût sort du tiroir ou du coffre, comme une réparation SAV, sinon la caisse ne tombe pas juste. Le patron peut aussi noter « hors caisse ». Droit : « Saisir un coût de réparation », au patron seul par défaut (tableau de la SPEC).
3. **Un vendeur peut ajouter un modèle au catalogue pendant un troc**, car le client apporte souvent un modèle que la boutique ne vend pas. Aujourd'hui, seuls le patron et ceux qui achètent du stock le peuvent.
4. **Déductions à 0 F au départ.** C'est au patron de saisir ses montants ; tant qu'ils sont tous à 0, le prix suggéré égale la valeur de départ et l'écran le signale.

## Objectifs, non-objectifs, anti-objectifs

- **Objectifs** : déductions réglables ; assistant en quatre étapes ; prix suggéré ; attente de validation au-dessus du plafond ; entrée du téléphone repris ; reçu unique ; annulation et SAV d'un troc ; fin de réparation, qui débloque aussi les appareils « à réparer » venus d'un SAV ou d'un fournisseur ; un test par règle.
- **Non-objectifs** : troc à crédit ou avec acompte (jamais, décision 2) ; rapport des trocs (étape 9) ; accessoires, second téléphone ou remise dans un troc (vente séparée ; la négociation porte sur le prix de reprise) ; suivi détaillé des réparations ; vérification officielle de l'IMEI ; photo du téléphone ou d'une pièce d'identité.
- **Anti-objectifs** : un téléphone repris entré deux fois en stock ; un troc bloquant enregistré ; un prix de reprise au-dessus du plafond encaissé sans validation ; de l'argent rendu au-delà du complément ; un ancien téléphone rendu alors qu'il a été revendu ; un paiement sans sa ligne de caisse.

## Approches considérées

| Approche | Compromis |
| --- | --- |
| **(A) Une vente avec une fiche de reprise attachée** | **Retenue.** Réutilise l'attente de validation, la réservation, la garantie, le SAV, le reçu et l'inventaire. La SPEC prévoit « vente liée ». Coût : les écrans et actions de vente doivent connaître le troc. |
| (B) Un document séparé, avec ses propres statuts | Double chaque règle de la vente (réservation, annulation, SAV). |
| (C) La reprise comme moyen de paiement de la vente | Casse la règle « un paiement = une ligne de caisse » : un téléphone n'est pas de l'argent. |

## Le troc et la vente

- Une vente d'un seul article, l'appareil cédé, plus une ligne `trade_ins`. `sales.total` reste le **prix de vente entier** : le bénéfice de la vente est juste, et le prix de reprise devient le prix de revient du téléphone repris.
- **À payer** (`Sale::amountDue()`) = total − prix de reprise final. Les paiements font exactement cette somme ; 0 est accepté sans paiement. Seul le complément entre en caisse, avec le type `vente`.
- Mêmes statuts que la vente, même numéro de reçu (`ABG-V00001`). Les textes s'adaptent : « Prix de reprise refusé » au lieu de « Remise refusée ».

## Règles

### Téléphone cédé et client

- Appareil de la boutique, vendable, avec un prix : mêmes contrôles et mêmes messages que la vente. Garantie en jours. Client obligatoire, non archivé.

### Téléphone repris

- Modèle du catalogue (téléphone ou tablette), ou créé sur place avec l'alerte de nom proche ; IMEI, capacité et couleur facultatives.
- IMEI : 15 chiffres, avertissement si la clé est fausse, différent de celui du téléphone cédé. Refusé s'il est déjà en stock quelque part, sans nommer la boutique sauf au patron. Un IMEI vendu ou rendu rouvre sa fiche. Refusé si un SAV est en cours sur lui : le traiter d'abord.
- À l'entrée : occasion, `a_reparer`, origine troc, sans facture ni prix de vente, coût = prix de reprise final, réparation à 0, mouvement `troc` +1.
- Il entre **à l'encaissement**, jamais pendant l'attente : jusque-là le client garde son téléphone. L'IMEI est donc contrôlé à l'enregistrement et de nouveau à l'encaissement.

### Formulaire d'état

- **13 points notés**, chacun correct, défaut léger ou défaut grave :
  - *Écran* : fissures ; taches ou pixels morts ; tactile ; luminosité.
  - *Batterie et charge* : santé de la batterie ; port de charge ; charge qui tient.
  - *Boîtier, boutons, caméras* : dos et bords ; boutons ; caméras ; haut-parleur ; micro.
  - *Accessoires* : chargeur (fourni / abîmé ou pas d'origine / absent).
- **4 points bloquants**, à deux réponses : compte iCloud ou Google libéré ; réparable ; boîte d'origine présente avec le même IMEI ; aucun crédit ni verrou chez un tiers. Une seule mauvaise réponse et rien n'est enregistré ; l'écran dit pourquoi dès cette étape.
- Toute réponse est obligatoire : rien n'est coché d'avance.
- **Déclaration du client** (à lui, non volé, sans crédit chez un tiers) : case obligatoire, gardée avec la date et le vendeur, imprimée sur le reçu.

### Prix et plafond

- Prix suggéré = valeur de départ − déductions, au minimum 0. Le serveur recalcule. Si le patron a changé les déductions entre-temps, le formulaire est renvoyé avec le nouveau prix suggéré au lieu d'enregistrer un prix que le vendeur n'a pas vu.
- Déductions copiées dans `trade_in_checks` : un réglage changé ensuite ne modifie pas un ancien troc.
- Plafond = prix suggéré + `remise_plafond_pct` % du prix suggéré, arrondi au franc inférieur. Au-dessus : attente de validation, sauf si l'auteur a `remises.valider`, comme pour une remise. Prix suggéré à 0 : tout prix positif demande une validation.
- Dépasser le prix suggéré, même sous le plafond, demande `remises.accorder`.
- Prix final > prix de vente du téléphone cédé : refusé (« La boutique ne rend pas d'argent »). Égal : complément 0, accepté.

### Attente, refus, abandon

- En attente, le téléphone cédé est réservé. Le gérant de la boutique ou le patron accepte ou refuse ; le vendeur peut alors changer le prix de reprise, encaisser ou abandonner. L'abandon ne touche pas au téléphone du client, qui n'est jamais entré.

### Rendre l'ancien téléphone

Une seule règle pour l'annulation et le SAV. L'ancien téléphone est « encore en boutique » s'il est dans la boutique du troc, `a_reparer`, `en_stock` ou `pret_a_vendre`, et que sa dernière entrée par troc ou achat est ce troc. Déjà réparé, il est rendu quand même et la réparation reste à la charge de la boutique.

- Il sort avec le mouvement `troc_rendu` −1 et le statut `rendu_client` (« Rendu au client »), ni vendable ni compté en stock ; un achat ou un troc ultérieur rouvre sa fiche. S'il avait été vendu par cette même boutique avant le troc, il redevient `vendu` : le client retrouve sa garantie.
- **Annulation** (`ventes.annuler`, motif) : téléphone cédé remis en stock, ancien téléphone rendu, complément remboursé par moyen de paiement. Refusée si l'ancien téléphone n'est plus en boutique : l'écran propose alors « Donner un autre téléphone », qui ouvre un SAV sur la vente et suit les règles d'échange ci-dessous. Pour ce cas seulement, le titulaire de `ventes.annuler` peut ouvrir ce SAV même sans garantie ou après sa fin *(choix du builder : sinon le client n'aurait aucune issue)*. Les refus de l'étape 5 (SAV en cours, échange) restent.
- **SAV** (`sav.valider`) :

| Décision | Règle pour un troc |
| --- | --- |
| Réparer | Inchangé : coût payé par la boutique. |
| Échanger, identique (même modèle, capacité et état) | **Aucun complément**, quel que soit le prix de l'un ou de l'autre. |
| Échanger, autre appareil | Règle de l'étape 5 : au moins aussi cher, le client paie la différence. |
| Rendre l'ancien téléphone | Remplace « Rembourser ». Seulement s'il est encore en boutique. Argent rendu : le complément du troc, plus les compléments d'échanges SAV. Le téléphone défectueux revient `a_reparer`. |

Si l'ancien téléphone est parti, l'écran l'indique et ne propose que réparer ou échanger.

### Fin de réparation

- Sur la fiche d'un appareil `a_reparer`, quelle que soit son origine (`reparations.saisir_cout`, dans sa boutique) : coût ≥ 0, payé depuis le tiroir, le coffre (`caisse.coffre`) ou hors caisse (patron), note facultative. 0 = sans réparation.
- Le coût s'ajoute à `repair_cost` ; l'appareil passe `pret_a_vendre` et garde son prix de vente s'il en a un.
- Document `device_repairs` en ajout seul (sert à la trace, au jeton et aux rapports de l'étape 9). Un coût pris en caisse écrit une ligne de caisse `reparation`, soumise à la règle du solde.
- Une erreur se corrige par le patron : `repair_cost` s'ajoute aux champs de « Corriger la fiche » ; la caisse se corrige par un ajustement.

### Inventaire, verrous, jetons

- Troc, annulation et réparation permis pendant un inventaire, comme une vente. Un téléphone repris après l'ouverture et non lu est « non vérifié », jamais perdu ; un téléphone rendu au client et lu est « sorti ».
- Ordre des verrous inchangé : boutique, vente, appareils. Si l'ancien IMEI appartient à une autre boutique (vendu là-bas), seule sa ligne est verrouillée, comme pour une facture.
- Troc et réparation portent un jeton : réponse « déjà utilisé » sans annoncer de réussite, 403 pour le jeton d'une autre boutique, brouillon vidé même au rejeu, un cas par formulaire dans `FormReplayTest`.

## Données

- `deduction_rules` (commune) : `point`, `answer` (`leger`, `grave`), `amount` ≥ 0 ; unique (`point`, `answer`). La liste des points est dans le code ; les lignes manquantes se créent à 0 sans écraser les autres.
- `trade_ins` (`BelongsToShop`) : `sale_id` unique, `device_id` (vide jusqu'à l'encaissement), `phone_model_id`, `imei`, `storage`, `color`, `label`, `starting_value`, `deductions`, `suggested_price`, `final_price`, `declared_at`, `declared_to`, `previous_status`, `returned_at`. Jamais supprimée. Validation et refus restent sur la vente.
- `trade_in_checks` : `trade_in_id`, `point`, `answer`, `deduction` ; les points bloquants y figurent aussi, avec leur réponse.
- `device_repairs` (`BelongsToShop`) : `device_id`, `cost`, `place` (vide = hors caisse), `method`, `network`, `reference`, `note`, `user_id`, `idempotency_key`.
- Statut `rendu_client`, mouvement `troc_rendu`, type de caisse `reparation`.

## Droits et journal

- Faire, encaisser, abandonner un troc : `ventes.vendre`. Déductions : `parametres.gerer`.
- Le prix de reprise se voit sur la fiche du troc et le reçu, car le vendeur l'a négocié et le client le connaît. Ailleurs (fiche appareil, stock, historique), il suit `marges.voir`, comme le coût de réparation.
- Journal : prix de reprise au-dessus du suggéré, validé, refusé, modifié (avant et après) ; annulation ; téléphone rendu ; réparation terminée ; déductions modifiées.

## Écrans

1. **Vendre** gagne deux onglets, « Vente » et « Troc ». La barre du bas ne change pas.
2. **Nouveau troc**, en quatre étapes, gardé dans le navigateur. On revient en arrière sans rien perdre ; une erreur du serveur rouvre la bonne étape.

```
Troc   1 Téléphone voulu · 2 Reprise · 3 Prix · 4 Paiement
---------------------------------------------------------
Samsung A15 128 Go                          150 000 FCFA
Valeur de départ                    [   120 000 ]
  Fissures · grave                         − 15 000
  Santé de la batterie · léger              − 5 000
Prix suggéré                                100 000 FCFA
Prix de reprise final               [   100 000 ]
  Jusqu'à 105 000 sans validation
Le client paie                               50 000 FCFA
[Retour]                                      [Continuer]
```

3. **Fiche vente d'un troc** : téléphone repris, réponses, calcul, complément, déclaration ; boutons selon le statut et les droits. Liste des ventes : étiquette « Troc » et filtre.
4. **Reçu unique** (ticket 58 mm et PDF A5) : les deux IMEI, prix du téléphone cédé, prix de reprise, complément payé, client, déclaration, garantie.
5. **Fiche SAV** d'un troc : décisions ci-dessus, avec l'état de l'ancien téléphone.
6. **Fiche appareil** : « Réparation terminée » ; lien vers le troc d'origine.
7. **Réglages > Déductions du troc** : les 13 points par groupe, deux montants chacun.
8. **Accueil** : les trocs en attente rejoignent « ventes à valider » et « à encaisser » ; nombre d'appareils à réparer pour qui saisit les réparations.

## Tests

Une règle = au moins un test. En particulier : prix suggéré jamais sous 0 ; chacun des quatre cas bloquants ; complément négatif refusé, nul accepté ; plafond au franc près ; validation, refus, changement de prix, abandon ; IMEI déjà en stock, en double entre deux trocs en attente, vendu puis repris, sous SAV ; double envoi ; déductions changées en cours de saisie ; annulation avec ancien téléphone présent, réparé, transféré, revendu ; ancien téléphone parti : aucun argent rendu, échange possible hors garantie avec `ventes.annuler` seulement ; chaque décision SAV, y compris sur un remplaçant ; réparation et solde de caisse ; inventaire ; droits et cloisonnement ; aucun coût montré sans `marges.voir`. Invariants des étapes 4 et 5 vérifiés après chaque scénario.

**Scénario de fin d'étape** : troc au-dessus du plafond, validé, encaissé en deux moyens, reçu imprimé ; téléphone repris réparé, prix fixé, revendu ; caisse, stock et bénéfices justes au franc.

## Laissé au builder

Noms de routes, vues, classes et index ; textes ; mise en page dans le style existant ; données d'essai (déductions, un troc encaissé, un en attente, un téléphone repris réparé) ; mise à jour de CLAUDE.md et report des décisions dans SPEC.md.
