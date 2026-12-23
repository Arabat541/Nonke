# Étape 8 — Vente à crédit : design

Références : [SPEC.md](../../../SPEC.md) (« Vente à crédit », « Rôles, permissions et écrans », étape 8 du plan) et le [modèle de contrat](2026-12-23-etape-8-modele-contrat.md) du patron. S'appuie sur la vente de l'[étape 4](2026-12-19-etape-4-clients-vente-comptant-design.md), la caisse et le SAV de l'[étape 5](2026-12-19-etape-5-caisse-sav-design.md) et le troc de l'[étape 7](2026-12-23-etape-7-troc-design.md).

## Intention

Remettre un téléphone contre un acompte et un contrat signé, puis savoir chaque jour qui doit combien, depuis quand, et le relancer d'un clic. Le contrat signé ne change plus jamais, même si un réglage change.

**Fin d'étape (SPEC.md)** : un crédit suivi jusqu'à son dernier paiement.

## Décisions du patron (23 déc. 2026)

1. **En deux temps.** Le vendeur prépare le crédit : téléphone réservé, contrat imprimé. Après la signature, il joint la photo du contrat, encaisse l'acompte et remet le téléphone.
2. **Pas de frais de crédit** : prix à crédit = prix comptant.
3. **Rétractation : 3 jours** après la remise immédiate. Pendant ce délai, aucun paiement autre que l'acompte. La première échéance tombe après.
4. **Défaut** : 15 jours de retard **et** au moins 3 échéances consécutives impayées, ou la dernière date du contrat passée (ajout du 23 déc. 2026, après la fusion de l'étape).
5. **Mise en demeure** : 7 jours pour payer, puis la boutique peut exiger tout le solde.
6. **Personne de référence** : simple contact, pas une caution.
7. **Plafond des pénalités** : vide, comme dans la SPEC.
8. **Perte, vol, casse** : le client reste redevable.
9. **Données personnelles** : conservées 5 ans, à confirmer par le juriste.
10. **Pas de reprise du téléphone d'un client en défaut** (décision du 23 déc. 2026, qui remplace la reprise prévue d'abord) : il l'a déjà payé en partie et utilisé. La boutique recouvre la somme due par voie légale.

## À confirmer en validant ce document

1. **Qui rembourse une rétractation.** Je propose un nouveau droit « Gérer les crédits en difficulté » (`credits.gerer`), donné au gérant et au patron : rétractation et mise en demeure. Le vendeur ne peut pas sortir l'acompte de la caisse.
2. **Un paiement saisi par erreur.** La SPEC n'en parle pas. Je propose que le patron seul puisse annuler le dernier paiement, avec un motif ; l'argent ressort de la caisse.
3. **SAV remboursé pendant un crédit.** Le client récupère ce qu'il a versé sur le prix, moins les accessoires qu'il garde. Les pénalités payées ne sont pas rendues, car la SPEC limite le remboursement au prix payé. L'article 11 du contrat dira donc « les sommes versées sur le prix ».
4. **Un seul appareil par contrat**, avec des accessoires si le client en veut. Deux téléphones font deux contrats.
5. **Un crédit s'encaisse seulement dans la boutique de la vente**, puisque les autres ne voient pas le détail.

## Objectifs, non-objectifs, anti-objectifs

- **Objectifs** : préparation, contrat PDF, signature avec photo, acompte, échéancier, paiements, pénalités, contrôle des retards dans toutes les boutiques, accord du patron, relance WhatsApp, rétractation, signalement du défaut, attestation de fin de paiement, un test par règle.
- **Non-objectifs** : reprise du téléphone (jamais) ; frais de crédit et TAEG calculé ; troc à crédit (jamais) ; accessoires seuls à crédit ; blocage à distance ; envoi automatique de messages ; rapport des dettes (étape 9) ; suppression automatique des données après 5 ans.
- **Anti-objectifs** : un téléphone remis sans contrat signé ni acompte ; un contrat signé qui change ; une pénalité calculée sur le solde total ; un paiement sans sa ligne de caisse ; le détail d'une dette ou une pièce d'identité visible dans une autre boutique ; un montant communiqué à la personne de référence.

## Approches considérées

| Sujet | Options | Choix |
| --- | --- | --- |
| Déroulé | (A) préparer, signer, puis remettre ; (B) tout en une fois, photo ensuite | **(A)**, choisi par le patron : avec (B), un téléphone peut partir sans contrat signé. |
| Structure | (A) une vente avec un contrat attaché ; (B) un document séparé | **(A)** : comme le troc, réutilise réservation, remise, garantie, SAV, reçu et inventaire. |
| Pénalités | (A) calculées à la lecture ; (B) écrites chaque nuit par une tâche | **(A)** : toujours justes, même si la tâche ne tourne pas. |
| Contrat figé | (A) valeurs copiées et modèle versionné ; (B) fichier PDF gardé | **(A)** : le PDF se réimprime à l'identique. Un modèle en service ne se modifie plus : une nouvelle rédaction crée une nouvelle version. |

## Le crédit et la vente

- Une vente (`sales`) plus une ligne `credit_plans`. `sales.total` reste le prix entier ; le bénéfice est donc juste.
- Avant signature : statuts de la vente en attente. À la signature : vente `payee`, au sens « remise au client » ; l'écran affiche l'état du crédit et jamais « Payée » tant qu'il reste un solde.
- État du crédit : `en_preparation`, `en_cours`, `solde`, `retracte`, `annule`, `rembourse`, `abandonne`. « En retard » et « en défaut » se calculent à la lecture.
- « Ventes du jour » compte le prix entier le jour de la signature ; la caisse compte seulement l'argent reçu.

## Règles

### Préparer (`credits.creer` et `ventes.vendre`)

- Un appareil vendable avec un prix, accessoires facultatifs, remise et garantie comme une vente.
- **Client, fiche complète** : nom, numéro, adresse, pièce d'identité (type, numéro, date de délivrance, date d'expiration, photo). Pièce expirée : avertissement, sans blocage.
- **Personne de référence** : nom, numéro, lien. Son numéro diffère de celui du client.
- **Acompte** ≥ `credit_acompte_min_pct` % du total après remise, arrondi au franc supérieur, et < total.
- L'appareil est `reserve` et les accessoires sortent, comme une vente en attente.

### Échéancier

- Rythme journalier, hebdomadaire ou mensuel. Dernière date possible = date du contrat + `credit_duree_max_mois` mois, sans débordement de fin de mois.
- Dates : tous les jours, tous les 7 jours, ou même jour de chaque mois. Aucune avant la fin de la rétractation : au rythme journalier, avec 3 jours de délai, la première tombe le 4e jour.
- **Minimum** = solde ÷ nombre de dates possibles, arrondi au franc supérieur. Le vendeur saisit le montant par échéance, prérempli au minimum. L'app en déduit le nombre ; la dernière échéance prend le reste. La somme égale toujours le solde.

Exemple, contrat du 23 déc. 2026, solde 90 000 F :

| Rythme | Dates possibles | Minimum | Dernière échéance |
| --- | --- | --- | --- |
| Journalier | 87 (27 déc. au 23 mars) | 1 035 F | 990 F |
| Hebdomadaire | 12 (30 déc. au 17 mars) | 7 500 F | 7 500 F |
| Mensuel | 3 (23 janv. au 23 mars) | 30 000 F | 30 000 F |

### Client en retard

- En retard = une échéance dont la date est passée et qui n'est pas entièrement payée, dans n'importe quelle boutique. Due aujourd'hui : pas en retard.
- Le crédit attend alors l'accord du patron. S'il prépare lui-même le crédit, il coche son accord. Contrôle refait à la signature : un retard apparu entre-temps renvoie le crédit en attente.
- Une autre boutique lit seulement « En retard dans une autre boutique », sans nom, montant ni date. Le patron voit tout.
- Remise au-dessus du plafond et client en retard sont deux accords distincts : le contrat s'imprime quand tous ceux qui sont nécessaires sont donnés. Un refus permet de modifier ou d'abandonner.

### Contrat

- Numéro `ABG-C0001`, attribué quand le contrat devient imprimable. Un crédit abandonné ensuite laisse un trou dans la suite.
- À ce moment, l'app copie toutes les valeurs : identités, appareil, prix, échéancier, barème, délais, version du modèle.
- **Le contrat vaut pour son jour.** Signé un autre jour, ses dates seraient fausses : l'app demande de le refaire, ce qui recalcule l'échéancier sous le même numéro.
- Avant signature, « Modifier le crédit » change remise, garantie, acompte, rythme, montant et référence, puis refait le contrat et les contrôles. L'article ne change pas : on abandonne et on recommence.
- PDF A4 avec les trois annexes, deux exemplaires dans le même fichier, numéro et version en bas de page. Les champs vides (RCCM, compte contribuable, ARTCI) font disparaître leur mention, et la fiche boutique signale ce qui manque. L'article 15 (blocage) n'est pas imprimé.
- Coût du crédit et TAEG imprimés à 0. L'article 8 imprime le délai de remise immédiate ; l'annexe 3 est recopiée à la main par le client.

### Signer et remettre

- Obligatoires ensemble : photo du contrat signé (une à six images), acompte payé exactement (un ou plusieurs moyens), contrat du jour.
- Appareil `vendu`, numéro de reçu, garantie et délai de rétractation comptés de ce jour. L'argent entre avec le type de caisse `acompte`.
- Reçu 58 mm et A5 : total, acompte, reste à payer, prochaine échéance.

### Payer une échéance (`ventes.vendre`, boutique de la vente)

- Montant libre > 0 et ≤ solde + pénalités du jour. Refusé jusqu'à la fin du délai de rétractation incluse.
- Répartition : de l'échéance la plus ancienne à la plus récente ; dans chacune, pénalité puis montant. Le surplus passe aux suivantes. Un versement partiel est accepté et l'échéance garde son retard.
- Reçu `ABG-E00001` : montant, part de pénalité, reste à payer. Une ou plusieurs parts, chacune avec sa ligne de caisse, type `echeance`.
- Dernier franc payé : crédit `solde`, attestation de fin de paiement en PDF.
- Annulation du dernier paiement (point 2 à confirmer) : lignes inverses, par moyen de paiement, depuis le tiroir ou le coffre. Les pénalités se recalculent comme s'il n'avait pas existé ; un crédit soldé se rouvre.

### Pénalités

- Barème copié au contrat : 1 % par mois commencé, 2 jours de grâce au départ.
- Retard ≤ grâce : 0. Au-delà, les périodes se comptent depuis la date d'échéance. Chaque période commencée ajoute sa pénalité, calculée sur le montant de l'échéance encore impayé quand elle s'ajoute, arrondie au franc inférieur. Barème en montant fixe : ce montant par période, tant qu'il reste un impayé. Plafond appliqué au total de l'échéance s'il est renseigné.
- Une pénalité déjà due ne baisse pas après un paiement partiel ; les suivantes portent sur le reste.
- Exemple : 30 000 F dus le 23 janvier. Payés le 25 : 0 F. Le 26 janvier ou le 23 février : 300 F. Le 24 février : 600 F.
- Le patron réduit ou annule la pénalité non payée, avec motif, avant et après au journal. Une période suivante s'ajoute normalement.

### Relance, défaut, mise en demeure

- Liste des retards triée par nombre de jours, avec « WhatsApp » : message prérempli (boutique, échéances dues, pénalité, total, date).
- « Contacter la référence » ouvre un message qui demande seulement au client de rappeler la boutique : ni montant, ni mot « dette ».
- En défaut : la plus ancienne échéance impayée en retard d'au moins 15 jours, et 3 échéances consécutives impayées ou la dernière date du contrat passée. Un crédit d'une ou deux échéances peut ainsi recevoir une mise en demeure.
- « Mise en demeure envoyée » (`credits.gerer`) ouvre le message prérempli et enregistre la date ; la fiche affiche la fin du délai. Un crédit régularisé efface l'alerte et garde la trace.

### Rétractation et annulation

- **Rétractation** (`credits.gerer`) : jusqu'au dernier jour du délai inclus. Appareil et accessoires reviennent en stock avec leur statut et leur prix d'avant, l'acompte est remboursé par moyen de paiement depuis le tiroir ou le coffre, la vente est annulée.
- **Annulation** (`ventes.annuler`, motif) : règles de l'étape 5 ; tout ce qui a été versé est rendu, pénalités comprises.
- **Abandon** avant signature : comme une vente en attente.
- Les échéances restantes d'un crédit arrêté ne sont plus dues et ne comptent plus comme retard.

### SAV

- Réparation : les échéances restent dues.
- Échange : règles de l'étape 5, complément payé tout de suite. L'échéancier ne change pas ; le reçu d'échange sert d'avenant et cite le contrat et les deux IMEI.
- Remboursement : acompte + part de prix payée + compléments − accessoires gardés, au minimum 0. Le crédit s'arrête.

### Gardes ailleurs

- Un téléphone dont le crédit n'est pas soldé ne peut être ni repris en troc ni racheté, dans aucune boutique. Message sans nom de boutique, sauf au patron.
- Un client avec un crédit en cours ou en préparation ne s'archive pas.
- Un changement de numéro du client sert aux relances ; le contrat garde l'ancien.

### Verrous et jetons

- Ordre : boutique, vente, crédit, échéances, appareils. L'inventaire ouvert ne bloque rien, comme une vente.
- Préparation et paiement portent un jeton : au rejeu, message « déjà utilisé » ; 403 pour le jeton d'une autre boutique ; brouillon vidé. La signature renvoyée deux fois ne fait rien. Un cas par formulaire dans `FormReplayTest`.

## Données

- `customer_identities` (`BelongsToShop`) : `customer_id`, `type`, `number`, `issued_on`, `expires_on`, `photo_path`, `user_id`. Chaque boutique prend la sienne ; une correction ajoute une ligne, la dernière sert. `customers.level` devient `complete`.
- `credit_plans` (`BelongsToShop`) : `sale_id` unique, `customer_id`, `customer_identity_id`, `number` unique, `state`, `deposit`, `rhythm`, `installment_amount`, `reference_name`, `reference_phone`, `reference_link`, `needs_patron`, `patron_approved_by/at`, `issued_on`, `contract` (JSON figé), `template_version`, barème et délais copiés, `signed_at`, `withdrawal_ends_on`, `signed_photos`, `formal_notice_at/by`, `settled_at`, `closed_at`, `lock_consent` (vide, futur blocage).
- `installments` (`BelongsToShop`) : `credit_plan_id`, `position`, `due_on`, `amount`, `paid_amount`, `penalty_paid`, `penalty_waived`. Statut et pénalité due calculés. Remplacées tant que le contrat n'est pas signé, puis jamais supprimées.
- `credit_payments` (`BelongsToShop`, ajout seulement) : `number`, `amount`, `principal`, `penalty`, `balance_after`, `cancels_id`, `reason`, `user_id`, `idempotency_key`.
- `credit_allocations` (ajout seulement) : `credit_payment_id`, `installment_id`, `principal`, `penalty`. Elles donnent la date de chaque part, nécessaire aux pénalités.
- `payments.credit_payment_id`, avec `sale_id` rempli : `Sale::netPaid()` et l'annulation restent justes.
- `shops` : `rccm`, `tax_number`, `mobile_money_phone`. Réglages : jours de rétractation (3 à 7), jours de défaut, délai de mise en demeure, années de conservation, contact données, numéro ARTCI.
- Photos sur le disque privé, `boutiques/{id}/…`, réduites par le navigateur avant l'envoi, servies par une route qui contrôle boutique et droit. Chaque consultation d'une pièce d'identité est inscrite au journal.

## Droits

| Action | Droit |
| --- | --- |
| Préparer, modifier, signer | `credits.creer` et `ventes.vendre` |
| Voir les crédits, encaisser une échéance, relancer, abandonner | `ventes.vendre` |
| Rétractation, mise en demeure | `credits.gerer` (nouveau ; gérant et patron), plus `caisse.coffre` pour le coffre |
| Accord pour un client en retard, pénalité réduite, paiement annulé | patron seul |
| Photo d'identité et contrat signé | `credits.creer` dans la boutique qui les a pris, et patron |

Journal `credit` : préparation, accord ou refus, contrat refait, signature, paiement et annulation, pénalité réduite (avant et après), mise en demeure, rétractation, fin.

## Écrans

1. **Vendre** gagne un troisième onglet, « Crédit ». La barre du bas ne change pas.
2. **Nouveau crédit**, en quatre étapes, gardé dans le navigateur (photo d'identité envoyée à part, dès qu'elle est prise) : article ; client et référence ; échéancier ; vérification.

```
Crédit   1 Article · 2 Client · 3 Échéancier · 4 Vérification
-------------------------------------------------------------
Samsung A15 128 Go                              150 000 FCFA
Acompte                             [    60 000 ]
  Minimum 40 % : 60 000
Reste à payer                                    90 000 FCFA
Rythme        [ Jour ]  [ Semaine ]  [ Mois ]
Montant par semaine                 [     7 500 ]
  Minimum 7 500
12 échéances de 7 500, du 30/12/2026 au 17/03/2027
[Retour]                                          [Continuer]
```

3. **Fiche crédit** : l'étape à faire en premier (imprimer, signer, encaisser), total, versé, reste, prochaine échéance, échéancier avec retards et pénalités, paiements et reçus, client et référence, historique. La fiche vente y renvoie.
4. **Crédits** (menu) : onglets En retard, Cette semaine, En cours, À signer, Soldés ; recherche par client, numéro ou IMEI.
5. **Fiche client** : crédits de la boutique, indicateur de retard, pièce d'identité.
6. **Accueil** : retards, défauts, contrats à signer, crédits à accorder (patron).
7. **Réglages** et **fiche boutique** : champs ci-dessus.

## Tests

Une règle = au moins un test. En particulier : acompte au franc près ; échéanciers des trois rythmes, fin de mois, petit solde, somme exacte ; première date après la rétractation ; pénalité au jour près autour de la grâce et de chaque période, paiement partiel, montant fixe, plafond, rythme jour et semaine ; répartition et surplus ; réglage changé sans effet sur un contrat signé ; retard dans une autre boutique, accord et refus ; contrat de la veille refusé ; photo manquante ; paiement pendant la rétractation ; dernier paiement ; annulation d'un paiement ; rétractation le dernier jour et le lendemain ; chaque décision de SAV ; troc et rachat d'un téléphone non soldé ; double envoi ; droits, cloisonnement et photos d'une autre boutique. Invariants : somme des échéances = solde ; versé = somme des répartitions ; un paiement = une ligne de caisse ; `netPaid()` à 0 après annulation.

**Scénario de fin d'étape** : crédit préparé et signé, une échéance payée à temps, une en retard avec pénalité et versement partiel, relance, puis solde et attestation ; caisse, stock et solde justes au franc.

## Limites connues

- Le contrat doit être relu par un juriste avant la mise en service.
- Les démarches de recouvrement hors de l'app (accord amiable, juge) ne sont pas enregistrées ; seuls la mise en demeure et les paiements le sont.

## Laissé au builder

Noms de routes, vues, classes et index ; textes des écrans et messages ; mise en page dans le style existant ; données d'essai (un crédit à signer, un en cours, un en retard, un soldé) ; mise à jour de CLAUDE.md et report des décisions dans SPEC.md.
