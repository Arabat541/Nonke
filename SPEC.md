# Spec de l’app boutique de téléphones : vente, troc et crédit

Dec 18, 2026 · @Elysé Assandé

## Résumé et décisions

L’app gère un réseau de boutiques, à commencer par celle d’Abengourou, qui vendent des téléphones neufs et d’occasion et pratiquent le troc avec complément en argent. Elle sert aussi à suivre la caisse, les dettes clients et les ventes à crédit. Voici ce qui a été décidé.

| Sujet | Décision |
| --- | --- |
| Boutique | Plusieurs boutiques d’un même propriétaire dans une seule application, en commençant par Abengourou. Trois boutiques au départ, sous le nom Nonké, les suivantes sans date fixée. L’application est prévue pour plus de dix boutiques. Catalogue, réglages et fiches clients communs, stock, ventes et caisse propres à chaque boutique, avec transferts de stock et rapports regroupés. Application construite de zéro. |
| Canal de vente | Ventes en boutique uniquement. Pas de site public, pas de panier et pas de commande en ligne. |
| Catalogue | Téléphones neufs, téléphones d’occasion, accessoires, tablettes et autres. |
| Troc | Reprise d’un ancien téléphone avec complément en argent payé par le client. |
| Prix de reprise | Le vendeur remplit un formulaire d’état, l’app suggère un prix, le prix final se négocie. |
| Après la reprise | Le téléphone est réparé avant revente. La V1 ajoute seulement le coût de réparation au prix de revient. |
| Client en troc | Informations simples : nom, numéro de téléphone, IMEI du téléphone repris. |
| Paiement | Espèces, mobile money, acompte ou paiement en plusieurs fois. Reçu imprimé ou PDF. |
| Remise | Le vendeur accorde une remise jusqu’à un plafond. Au-delà, le patron ou le gérant de la boutique doit valider. |
| Garantie | Durée libre, saisie à chaque vente. |
| Vente à crédit | Acompte minimum de 40 %, échéancier sur trois mois au plus, rythme au choix du client, contrat PDF avec identité complète, personne de référence, relances et pénalités de retard (1 % par mois, après 2 jours de grâce). |
| Fournisseurs | Fiches fournisseurs communes à toutes les boutiques, arrivage rattaché à un fournisseur, achat payé comptant, en partie ou à crédit avec une date limite, dette suivie par fournisseur et par boutique, paiements depuis la caisse, par la banque ou hors caisse, retour d’un article défectueux sous garantie fournisseur (avoir, remplacement, réparation). Ajouté le 22 déc. 2026, comme étape 6. |
| Blocage à distance | Module ultérieur, hors V1. Toutes les marques sont concernées, avec un dispositif par marque ou par famille de marques. |
| Droits d’accès | Le patron active ou retire chaque droit pour chaque utilisateur. Un gérant ou un vendeur ne voit que sa boutique. |
| Rapports | Caisse du jour, bénéfice par téléphone, stock et alertes, historique des trocs et des dettes, dettes fournisseurs, achats et qualité par fournisseur. |
| Technique | Laravel + MySQL sur Hostinger. |
| Délai | Pas de date : la qualité passe avant la vitesse. |

## Hypothèses à confirmer

Douze points n’ont pas eu de réponse claire pendant l’entretien. Claude Code les construira comme ci-dessous, sauf correction. Coche chaque ligne que tu valides.

- [x] **Plusieurs boutiques, un seul propriétaire.** Une seule base de données regroupe toutes les boutiques, chacune avec son stock, ses ventes et sa caisse. Aucune revente de l’app à d’autres commerces.
- [x] **Pas de réparation pour les clients.** La réparation ne sert qu’à remettre en état les téléphones repris en troc.
- [x] **Utilisateurs : le patron, des gérants et des vendeurs.** Le patron voit toutes les boutiques. Un gérant ou un vendeur est rattaché à une seule boutique. Les techniciens et les clients n’ont pas de compte.
- [x] **En ligne uniquement.** Pas de mode hors-ligne, mais aucune vente ne doit être perdue ou doublonnée après une coupure de connexion.
- [x] **Pas de catalogue obligatoire de prix de référence.** Le vendeur saisit une valeur de départ du téléphone repris, l’app retire les déductions du formulaire d’état, puis le prix se négocie.
- [x] **Déductions réglables.** Le patron fixe, pour toutes les boutiques, le montant retiré pour chaque défaut du formulaire (écran cassé, batterie faible, compte verrouillé...).
- [x] **Plafond de remise réglable.** Valeur de départ : 5 % du prix, identique dans toutes les boutiques, modifiable par le patron. Au-delà, le patron ou le gérant de la boutique valide. Le plafond s’applique aussi à un prix de reprise supérieur au prix suggéré.
- [x] **Devise FCFA, langue française, fuseau Africa/Abidjan.**
- [x] **Mobile money saisi à la main.** Le vendeur note le réseau, le montant et la référence. Aucune connexion automatique aux services Orange, MTN, Moov ou Wave.
- [x] **Relances de retard sans envoi automatique.** L’app liste les échéances dépassées et prépare un message WhatsApp que le vendeur envoie d’un clic.
- [x] **Reçus en ticket thermique 58 mm et en PDF A5.** Les deux imprimantes sont déjà en boutique : une imprimante thermique 58 mm pour les tickets et une HP Laser 400 pour les pages A5. Il n’y a ni lecteur de codes-barres ni lecture de l’IMEI par la caméra : l’IMEI se saisit à la main.
- [x] **Sauvegarde quotidienne de la base** vers un stockage externe, avec un test de restauration avant la mise en service.

## Périmètre de la V1

La V1 couvre plusieurs boutiques, la vente, le troc, le stock avec transferts, la caisse et le suivi du crédit, avec des droits d’accès réglables. Tout le reste attend une version suivante.

**Dans la V1**

- Boutiques, comptes utilisateurs (un gérant ou un vendeur n’appartient qu’à une seule boutique), rôles (patron, gérant, vendeur) et droits réglables par utilisateur.
- Catalogue : téléphones et tablettes suivis un par un par IMEI, accessoires suivis par quantité.
- Fournisseurs : fiche commune, arrivage rattaché à un fournisseur, dette par fournisseur et par boutique, paiements depuis la caisse, par la banque ou hors caisse, retours fournisseur réglés par avoir, remplacement ou réparation, garantie fournisseur visible sur la fiche appareil.
- Stock par boutique : entrées (achat, troc, transfert), sorties (vente, transfert, retour fournisseur), état de chaque appareil (en stock, à réparer, prêt à vendre, en transit, vendu, chez le fournisseur, rendu au fournisseur, rendu au client).
- Inventaire de stock par boutique, fait et validé par le gérant.
- SAV : retour sous garantie d’un appareil vendu, décision validée par le gérant (réparation, échange ou remboursement).
- Vente comptant, avec acompte ou à crédit, avec remise plafonnée, garantie libre et reçu.
- Troc : formulaire d’état, prix de reprise suggéré, complément en argent, entrée du téléphone repris en stock.
- Réparation interne simple : un coût ajouté au prix de revient de l’appareil.
- Clients : fiche simple, ou fiche complète pour un crédit, commune à toutes les boutiques.
- Caisse : encaissements par moyen de paiement, sorties d’argent, clôture de la journée comptée par le vendeur, vérifiée par le gérant ou le patron, puis clôturée par le vendeur.
- Crédit : acompte minimum de 40 %, échéancier sur trois mois au plus à rythme journalier, hebdomadaire ou mensuel, contrat PDF, personne de référence, liste des retards avec pénalités et message WhatsApp préparé.
- Les six rapports du patron.
- Journal d’activité : qui a modifié un prix, accordé une remise ou annulé une vente.
- Sauvegarde quotidienne.

**Après la V1**

- Blocage à distance des téléphones vendus à crédit.
- Mode hors-ligne.
- Envoi automatique de SMS ou de messages WhatsApp.
- Connexion automatique aux services de mobile money.
- Suivi détaillé des réparations (statuts, pièces, techniciens).

**Préparer le blocage à distance dès maintenant.** La base de données de la V1 prévoit, pour chaque vente à crédit, un champ de consentement écrit de l’acheteur au blocage et, pour chaque appareil, un statut de verrouillage. Le blocage lui-même passera par un dispositif officiel (par exemple Samsung Knox Guard ou le contrôle de verrouillage d’appareil de Google, à vérifier avant de coder) et par une clause du contrat relue par un juriste local. Toutes les marques de téléphones pourront être vendues à crédit. Le dispositif de verrouillage dépendant de la marque, le module devra en prévoir un par marque ou par famille de marques, à vérifier marque par marque avant de coder. La V1 ne retient donc aucune marque : la marque vient de la fiche du modèle, et le statut de verrouillage de l’appareil reste le même quel que soit le dispositif.

## Plusieurs boutiques

L’application gère trois boutiques au départ, sans date fixée pour les suivantes, et elle est prévue pour plus de dix boutiques d’un même propriétaire dans une seule base de données. Chaque boutique a son stock, ses ventes et sa caisse, tandis que le catalogue, les réglages et les fiches clients sont communs.

| Élément | Portée |
| --- | --- |
| Catalogue de modèles | Commun à toutes les boutiques |
| Déductions du formulaire d’état, plafond de remise, acompte minimum, durée maximale d’un crédit, barème des pénalités de retard, délai d’alerte des transferts | Communs à toutes les boutiques, modifiés par le patron |
| Stock et prix de vente (appareils et accessoires) | Propres à chaque boutique, avec transferts entre boutiques. Le prix de vente est porté par chaque appareil ou article du stock et fixé par le patron ou par le gérant de la boutique, sauf pour un appareil neuf dont le patron seul enregistre le prix. Un appareil transféré garde son prix |
| Ventes, trocs et crédits | Propres à chaque boutique |
| Fiches clients et dettes | Fiches communes à toutes les boutiques. Chaque dette reste rattachée à la boutique de la vente, et un retard est signalé dans toutes les boutiques |
| Fiches fournisseurs et dettes fournisseurs | Fiches communes à toutes les boutiques. Chaque achat, paiement, avoir et retour appartient à une boutique ; un gérant ou un vendeur ne voit jamais ceux d’une autre boutique |
| Caisse et clôture du jour | Propres à chaque boutique |
| Numérotation des reçus et des contrats | Préfixe propre à chaque boutique |
| Utilisateurs | Gérants et vendeurs rattachés à une seule boutique, patron sur toutes |
| Rapports | Par boutique, et regroupés pour le patron |

**Rôles**

- Patron : voit et gère toutes les boutiques, les réglages communs, les utilisateurs et les rapports regroupés.
- Gérant : un par boutique. Il a les droits d’un vendeur, sauf le comptage de la caisse, et, en plus, valide les remises au-dessus du plafond, valide les SAV, valide les transferts de stock, fait les inventaires, approuve les dépenses récurrentes prévues de sa boutique, vérifie le comptage de la caisse avant la clôture et fixe les prix de vente des appareils d’occasion et des accessoires de sa boutique, mais pas celui des appareils neufs, que le patron seul enregistre. Ses autres droits suivent le tableau des droits par défaut, et le patron peut en ouvrir d’autres pour un gérant précis.
- Vendeur : travaille dans sa boutique, avec les droits par défaut du tableau des rôles. Il accueille les clients, vend les articles, encaisse la somme due, compte toujours la caisse en fin de journée et la clôture une fois le comptage vérifié par le gérant. Il n’y a pas de rôle de caissier à part.
- Un gérant ou un vendeur n’a qu’une boutique, fixée par le patron : il ne la choisit pas et ne peut pas en changer. Chaque vente, troc ou mouvement de caisse est enregistré automatiquement avec cette boutique. Seul le patron choisit la boutique qu’il consulte, ou toutes.

**Transferts de stock**

1. Le gérant de la boutique d’envoi crée un transfert : appareils (par IMEI) ou accessoires (par quantité), et boutique de destination.
2. À l’envoi, les appareils passent au statut « en transit » et ne peuvent se vendre dans aucune boutique. Les quantités d’accessoires sortent du stock d’envoi. Un transfert encore en transit 24 heures après l’envoi déclenche une alerte, visible du patron et des gérants des deux boutiques.
3. Le gérant de la boutique de destination confirme la réception article par article. À la confirmation, les articles entrent dans son stock et le prix de revient de chaque appareil le suit.
4. Un article manquant ou en trop laisse le transfert « à régler ». Le patron le clôture avec une note.
5. Un transfert s’annule tant qu’il n’est pas reçu. Il apparaît dans l’historique de la fiche appareil. Un appareil transféré garde son prix de vente.

**Rapports regroupés**

Chaque rapport accepte un filtre boutique : une, plusieurs ou toutes. Le patron dispose en plus d’un tableau de bord regroupé : ventes du jour par boutique, soldes de caisse, retards de crédit, stock bas et transferts en transit, ceux en alerte signalés. Une comparaison des boutiques sur une période affiche les ventes, le bénéfice et le nombre de trocs. Un gérant ou un vendeur ne voit que sa boutique.

**Écrans ajoutés**

- Sélecteur de la boutique consultée, réservé au patron.
- Liste des boutiques et fiche boutique (nom, logo, ville, adresse, numéros, préfixe de reçu, imprimante de tickets 58 mm, imprimante A5, dépenses récurrentes).
- Le nom commercial est Nonké : il est saisi dans la fiche de chaque boutique au départ, et le patron peut le changer. Le logo sera créé plus tard : d’ici là, les reçus et les contrats impriment le nom seul. Les couleurs de l’application, des reçus et des contrats sont le bleu et le blanc, pour toutes les boutiques ; la teinte exacte du bleu est à valider à l’étape 1. L’adresse et les numéros sont propres à chaque boutique : le patron les saisit dans la fiche de la boutique quand il les aura choisis. Les reçus et les contrats lisent le nom, l’adresse et les numéros dans la fiche boutique, sans rien d’écrit en dur dans le code.
- Transferts : créer, recevoir, régler un écart, voir les transferts en alerte.
- Tableau de bord regroupé du patron.

**Données ajoutées**

- Tables : shops, stock\_transfers et stock\_transfer\_items. Les tables des fournisseurs sont décrites dans « Modèle de données » : suppliers est commune, les dettes, paiements et retours fournisseur portent un shop\_id. Chaque utilisateur porte un shop\_id, laissé vide pour le patron qui voit toutes les boutiques.
- Colonne shop\_id sur devices, products, stock\_movements, sales, trade\_ins, payments, credit\_plans, installments, cash\_movements, recurring\_expenses, cash\_closings et activity\_logs. Les modèles, les déductions, les réglages et les fiches clients n’en portent pas : ils sont communs, et une fiche client garde seulement sa boutique d’origine. Le prix de vente suit la ligne de l’appareil ou de l’accessoire, donc sa boutique. Un transfert change la boutique de l’appareil, pas son prix.
- Le filtre de boutique s’applique automatiquement à chaque requête. Un test vérifie qu’un vendeur de la boutique A ne lit jamais une donnée de la boutique B.
- Le statut d’un appareil gagne la valeur « en transit ».

**Montée en charge (plus de dix boutiques)**

- Index sur la boutique et la date pour toutes les grandes tables, pagination partout.
- Rapports regroupés calculés par requêtes d’agrégation, exports PDF et Excel lancés en tâche de fond.
- Hébergement : les trois boutiques de départ restent sur le compte Hostinger existant si le test de charge de l’étape 10 le confirme ; un plan Hostinger Cloud ou un VPS dès que le réseau dépasse quelques boutiques, à confirmer sur la charge réelle.
- Fichiers privés (pièces d’identité, contrats) rangés dans un dossier par boutique.
- Trois boutiques ouvrent au départ : Abengourou et deux autres. Hypothèse : Abengourou démarre seule pendant l’essai de deux semaines, avant l’ouverture des deux autres. Les boutiques suivantes n’ont pas de date.
- Le patron ajoute une boutique lui-même, sans développeur : il remplit sa fiche boutique, crée son gérant et ses vendeurs, puis saisit son stock et ses prix. Les trois boutiques de départ ne sont pas un cas particulier dans le code.

## Règles métier

Le troc est le cœur de l’app : un seul écran fait sortir un téléphone, entrer l’ancien et encaisser la différence. Les règles ci-dessous sont celles que Claude Code doit appliquer et tester.

### Vente

- Un téléphone ou une tablette se vend par IMEI, une seule fois. L’app refuse un IMEI absent du stock ou déjà vendu.
- Un accessoire se vend par quantité. La vente est refusée si le stock est insuffisant.
- Une vente validée ne se supprime jamais. Elle s’annule avec un motif, et l’annulation remet l’article en stock et corrige la caisse.
- Prix de revient d’un appareil neuf = prix d’achat. D’un appareil d’occasion = prix de reprise + coût de réparation.
- Bénéfice d’une vente = prix de vente final − prix de revient.
- Le prix de vente d’un appareil ou d’un accessoire est fixé par le patron ou par le gérant de sa boutique, jamais par un vendeur, sauf le prix d’un appareil neuf : le patron seul l’enregistre, sans passer par le gérant. Chaque changement est inscrit au journal d’activité avec l’ancien prix, le nouveau prix, l’auteur et la date. Un prix inférieur au prix de revient demande une confirmation, sans montrer le prix de revient au gérant. Un changement de prix ne touche pas les ventes déjà enregistrées. Le prix est porté par chaque appareil (suivi par son IMEI) et par chaque ligne d’accessoires, donc propre à la boutique qui détient le stock. À l’entrée en stock, l’app propose le prix du dernier appareil du même modèle entré dans cette boutique, et le patron ou le gérant l’accepte ou le change pour chaque appareil d’occasion et chaque accessoire. Pour un appareil neuf, seul le patron enregistre le prix : tant qu’il ne l’a pas fait, l’appareil reste sans prix et ne peut pas être vendu, et l’app en dresse la liste pour le patron. Un appareil transféré garde son prix : seul un changement fait ensuite par le patron, ou par le gérant de la boutique qui le reçoit pour un appareil d’occasion, le modifie, avec la trace habituelle au journal d’activité.
- Un inventaire compare le stock de l’app au stock compté dans la boutique : appareils lus par IMEI, accessoires comptés par quantité. Le gérant le valide, et chaque écart devient un mouvement de stock d’ajustement avec motif, tracé dans le journal d’activité. Le résultat de chaque inventaire validé est visible du patron, avec les articles sous leur seuil d’alerte, pour qu’il décide d’un éventuel réapprovisionnement.
- Un SAV s’ouvre sur une vente encore sous garantie : le vendeur note l’appareil, son IMEI et le motif du retour, puis le gérant valide la décision : réparation, échange ou remboursement. Une réparation note son coût sur le SAV. Un échange remet l’appareil retourné en stock à l’état « à réparer » et sort l’appareil de remplacement, par IMEI. Un remboursement, au plus égal au prix payé, sort de la caisse avec motif et remet aussi l’appareil retourné en stock. Le gérant rembourse seul, sans validation du patron : ce remboursement ne demande pas le droit d’enregistrer une sortie de caisse. Chaque décision est tracée dans le journal d’activité.

### Troc

1. Le vendeur choisit dans le stock le téléphone voulu par le client. Son prix de vente s’affiche.
2. Il saisit le téléphone repris (marque, modèle, IMEI) et le client (nom, numéro de téléphone). Le client déclare que le téléphone est à lui, n’est pas volé et n’est pas à crédit chez un tiers, et le vendeur contrôle le carton et l’absence de verrou de crédit.
3. Il saisit une valeur de départ pour le téléphone repris, puis remplit le formulaire d’état.
4. L’app calcule le prix de reprise suggéré : valeur de départ moins la somme des déductions du formulaire. Le résultat ne descend pas sous zéro.
5. Vendeur et client négocient. Le vendeur saisit le prix de reprise final. S’il dépasse le prix suggéré de plus du plafond de remise (5 % au départ), le troc reste en attente jusqu’à la validation du patron ou du gérant de la boutique.
6. Complément à payer = prix de vente du téléphone cédé − prix de reprise final. S’il est négatif, l’app refuse le troc : la boutique ne rend pas d’argent.
7. Le client paie le complément en entier (espèces, mobile money, en un ou plusieurs moyens). Un troc n’est jamais à crédit et n’accepte pas d’acompte (décision du 23 déc. 2026). À la validation, le téléphone cédé sort du stock et le téléphone repris y entre au statut « à réparer », avec son prix de reprise comme prix de revient.
8. L’app imprime un seul reçu : les deux IMEI, le prix de reprise, le complément payé, le client, sa déclaration de provenance et la garantie.
9. Quand le téléphone repris est réparé, un utilisateur autorisé saisit le coût de réparation, payé depuis le tiroir ou le coffre de la boutique (décision du 23 déc. 2026). Il s’ajoute au prix de revient et le statut passe à « prêt à vendre ». Un appareil sans réparation passe directement à ce statut, avec un coût de 0.

**Décisions du 23 déc. 2026 sur le troc**

- Si le téléphone remis en troc a un problème sous garantie, la boutique ne donne pas d’argent : elle le répare à ses frais, ou le remplace par un autre identique (même modèle, même capacité, même état) sans rien faire payer. À défaut d’identique, le client prend un téléphone au moins aussi cher et paie la différence.
- Si l’ancien téléphone du client est encore en boutique et que le client le souhaite, on le lui rend avec son complément, même s’il a déjà été réparé. Il passe au statut « rendu au client ». La même règle vaut pour l’annulation d’un troc.
- Si l’ancien téléphone n’est plus en boutique, on ne rend jamais d’argent : le client prend un autre téléphone. Celui qui peut annuler une vente ouvre alors un SAV même sans garantie ou après sa fin *(choix du builder)*.
- Un vendeur peut ajouter au catalogue, pendant un troc, le modèle apporté par le client.
- Les déductions valent 0 F au départ ; le patron saisit ses montants dans les réglages. L’app prévient le vendeur tant qu’elles sont toutes à 0.

**Formulaire d’état.** Quatre groupes de contrôle, chaque point ayant trois réponses : correct, défaut léger, défaut grave. Chaque réponse a une déduction réglable par le patron, à zéro pour « correct ».

| Groupe | Points contrôlés |
| --- | --- |
| Écran | Fissures, taches ou pixels morts, réponse du tactile, luminosité |
| Batterie et charge | Santé de la batterie, port de charge, charge qui tient |
| Boîtier, boutons, caméras | Dos et bords, boutons physiques, caméras, haut-parleur, micro |
| Verrouillage, IMEI, accessoires | Compte iCloud ou Google libéré (bloquant), téléphone réparable (bloquant s’il ne l’est pas), IMEI lu et noté, boîte d’origine fournie (bloquant si absente), téléphone sans crédit en cours chez un tiers comme Easybuy (bloquant sinon), chargeur fourni |

Quatre cas bloquent la validation du troc : un compte iCloud ou Google non libéré, un téléphone trop endommagé pour être réparé, l’absence de la boîte d’origine (le carton), et un téléphone encore à crédit chez un tiers, comme Easybuy. Le vendeur ne peut pas valider le troc tant que l’un d’eux est constaté. La provenance du téléphone se prouve par une simple déclaration : le client déclare que le téléphone est à lui et n’est pas volé, et le carton sert de preuve. Le vendeur contrôle que l’IMEI inscrit sur le carton est celui du téléphone ; sinon le carton ne compte pas, comme une boîte absente. L’app enregistre la déclaration avec la date et le vendeur. Le client déclare aussi que le téléphone n’est pas à crédit chez un tiers, et le vendeur contrôle sur le téléphone qu’aucune application ni aucun verrou de crédit de ce type n’est présent. Il n’y a pas de vérification de l’IMEI auprès d’un service officiel ni d’une plateforme de crédit.

### Remise

Le patron fixe un plafond en pourcentage. Un vendeur accorde une remise jusqu’à ce plafond. Au-delà, la vente reste en attente jusqu’à la validation du patron ou du gérant de la boutique dans l’app. Le même plafond s’applique à un prix de reprise supérieur au prix suggéré (voir le troc). Chaque remise est enregistrée avec l’utilisateur qui l’accorde et le montant.

### Garantie

Le vendeur saisit une durée en jours à chaque vente. Zéro signifie sans garantie. Le reçu imprime la durée et la date de fin.

### Vente à crédit

- Un acompte minimum, en pourcentage du prix, est exigé avant de remettre l’appareil. Valeur de départ : 40 %, modifiable par le patron.
- L’échéancier fixe le nombre d’échéances, leurs dates et leurs montants. Leur somme est égale au solde après acompte. La durée totale ne dépasse pas trois mois, valeur modifiable par le patron. Le client choisit le rythme : journalier, hebdomadaire ou mensuel. L’app calcule le minimum à verser à chaque échéance : le solde divisé par le nombre d’échéances possibles en trois mois, arrondi au franc supérieur. Le client peut payer davantage.
- Le contrat PDF reprend l’identité complète de l’acheteur (nom, numéro, adresse, pièce d’identité avec photo), la personne de référence (nom, numéro, lien avec l’acheteur), l’IMEI, l’échéancier et un espace de signature. La photo du contrat signé est jointe à la vente.
- Une échéance impayée à sa date passe « en retard ». La liste des retards se trie par nombre de jours. Un bouton ouvre WhatsApp avec un message prérempli.
- Une échéance en retard porte une pénalité calculée par l’app d’après un barème réglable par le patron : pourcentage ou montant fixe, délai de grâce, rythme d’application et plafond. Valeurs de départ : 1 % du montant impayé de l’échéance par mois de retard commencé, une fois le délai de grâce de 2 jours dépassé ; le retard se compte depuis la date d’échéance. La pénalité ne porte que sur la somme due et non payée, jamais sur le solde total du crédit, et le plafond est laissé vide.
- La pénalité s’ajoute au solde dû et figure sur la fiche de l’échéance, dans la liste des retards et dans le message WhatsApp. Le patron peut la réduire ou l’annuler, avec trace dans le journal d’activité. Un paiement règle d’abord la pénalité de l’échéance, puis le montant de l’échéance. Le contrat PDF mentionne le barème, qui est à faire relire par un juriste local avant la mise en service.
- Avant d’accorder un crédit, l’app cherche les échéances en retard du client dans toutes les boutiques. S’il en a, le crédit est refusé, sauf accord du patron. Une autre boutique voit seulement l’indicateur « en retard », sans le détail. Les pièces d’identité restent visibles seulement dans la boutique qui les a prises et pour le patron.
- Un paiement d’échéance crée un encaissement en caisse et réduit le solde dû.

**Précisions décidées à l’étape 8** (validées par toi le 23 déc. 2026 ; le détail est dans le [design de l’étape 8](docs/superpowers/specs/2026-12-23-etape-8-credit-design.md))

- Déroulé : le vendeur prépare le crédit (le téléphone est mis de côté), imprime le contrat en deux exemplaires, le fait signer, le photographie, encaisse l’acompte, puis remet le téléphone. Un contrat vaut pour le jour où il est imprimé ; signé un autre jour, il se refait en un clic.
- Un contrat porte un seul appareil, avec des accessoires si le client en veut. Les frais de crédit sont à 0.
- Un contrat signé ne change plus : ni un nouveau réglage, ni un nouveau numéro du client ne le modifie.
- Rétractation : avec la remise immédiate du téléphone, demandée par écrit, le client peut renoncer pendant 3 jours (réglable de 3 à 7). Aucune échéance n’est encaissée pendant ce délai. L’acompte est rendu en entier.
- Une remise au-dessus du plafond et un client en retard sont deux accords distincts. Seul le patron accorde un crédit à un client en retard.
- Un crédit s’encaisse seulement dans la boutique de la vente.
- Client en défaut : 15 jours de retard, et au moins 3 échéances consécutives impayées ou la dernière date du contrat passée. L’app prépare la mise en demeure sur WhatsApp et suit son délai de 7 jours.
- Le message à la personne de référence ne parle jamais d’argent.
- Un paiement saisi par erreur : le patron seul annule le dernier, avec un motif, et l’argent ressort de la caisse.
- Vente annulée : tout ce qui a été versé est rendu, pénalités comprises. SAV remboursé : le client reprend ce qu’il a versé sur le prix, moins les accessoires qu’il garde ; les pénalités payées ne sont pas rendues.
- Un téléphone encore à crédit ne peut être ni repris en troc ni racheté, dans aucune boutique. Un client avec un crédit ouvert ne s’archive pas.
- Au dernier franc payé, l’app imprime une attestation de fin de paiement.
- La boutique ne reprend jamais le téléphone d’un client en défaut, car il l’a déjà payé en partie et utilisé (décision du 23 déc. 2026). Après la mise en demeure, elle peut exiger tout le solde et le recouvrer par voie légale : accord amiable, puis juge (article 10 du contrat).
- Le contrat doit être relu par un juriste avant la mise en service, avec la durée de conservation des données (5 ans).

### Caisse

- Chaque encaissement et chaque sortie porte un moyen de paiement. Pour le mobile money : le réseau, le montant et la référence de transaction.
- Les sorties (paiement d’un fournisseur, dépenses de la boutique) exigent un motif. Le paiement d’un fournisseur suit les règles de la section « Fournisseurs ». Le patron peut déclarer pour une boutique des dépenses récurrentes (le loyer ou l’électricité, par exemple) : libellé, montant prévu, rythme, et la case « approuvable par le gérant ». À chaque échéance, la dépense apparaît « à approuver » ; le gérant l’approuve au montant prévu, et l’app l’enregistre comme sortie de caisse, avec le libellé pour motif et le gérant pour auteur. Un autre montant, ou une dépense non déclarée, demande le patron. Chaque approbation est tracée dans le journal d’activité.
- La clôture de la journée se fait en trois temps. Un vendeur de la boutique compte toujours les espèces et enregistre le montant compté. L’app compare le solde d’espèces calculé et le montant compté, et l’écart est enregistré avec une note. Le gérant ou le patron vérifie ensuite que le comptage est exact, et celui qui a compté ne vérifie pas son propre comptage. Le vendeur clôture la caisse seulement après cette vérification. Une journée clôturée ne se modifie plus sans l’accord du patron.

### Fournisseurs

Le fournisseur est commun à tout le réseau, mais chaque dette, chaque paiement et chaque retour appartient à une boutique, comme une vente. Le détail (approches, actions, reprise, tests) est dans le design de l’étape 6.

Décision du 23 déc. 2026 : le paiement d’un arrivage depuis la caisse (tiroir ou coffre), construit à l’étape 5 avec le total figé de l’arrivage, est conservé. L’étape 6 le transforme en « paiement fournisseur, source caisse » inscrit au grand livre fournisseur et y reprend les paiements déjà enregistrés.

Autres décisions du 23 déc. 2026, reportées dans les règles ci-dessous : l’avoir revient à la boutique qui a acheté, un retour envoyé par erreur s’annule, un accessoire accepte une réponse partielle, l’état d’un appareil qui revient du fournisseur, la correction de compte et son plancher, les moyens de paiement, le nom « facture fournisseur ». Dans l’application, « arrivage » s’affiche « facture fournisseur » : une facture est un seul enregistrement, qui met tous ses articles en stock d’un coup. Dans ce document, « arrivage » désigne la facture fournisseur. Les points marqués *(choix du builder)* ont été fixés dans le design de l’étape 6, sans décision explicite du patron.

**Fiche fournisseur**

- Commune à toutes les boutiques, jamais supprimée, seulement archivée. Contenu : nom (unique), contact, téléphone et second numéro (facultatifs), ville et adresse, délai de paiement habituel en jours (0 = comptant), garantie habituelle en jours (0 = sans garantie), note libre.
- Un nom proche d’un fournisseur existant demande une confirmation. Un fournisseur se crée depuis la liste ou directement depuis l’arrivage.
- Un fournisseur archivé ne se choisit plus pour un nouvel arrivage et garde son historique. L’archivage est refusé tant qu’une boutique lui doit de l’argent ou qu’il lui doit un avoir.

**Achat et dette, à l’arrivage**

- Le fournisseur se choisit dans la liste : il est obligatoire, le texte libre disparaît.
- Le total de l’arrivage est figé à l’enregistrement : somme des prix d’achat des appareils, plus quantité × prix unitaire des accessoires.
- Règlement à l’arrivage : payé en entier, payé en partie (montant saisi) ou à crédit. Le montant payé ne dépasse pas le total.
- Date limite de paiement : date de l’arrivage + délai habituel du fournisseur, modifiable, jamais avant la date de l’arrivage. Elle est toujours enregistrée, même payé comptant, car une correction peut rouvrir un reste dû *(choix du builder)*. Garantie de l’arrivage : garantie habituelle du fournisseur, modifiable ; fin de garantie d’un appareil = date de l’arrivage + garantie.
- Reste dû d’un arrivage = total − paiements imputés − avoirs imputés ± corrections + frais de réparation. Son état se calcule à la lecture : payé, payé en partie, à payer, en retard (date limite dépassée et reste dû > 0). Aucune pénalité ni intérêt fournisseur.
- Solde d’un fournisseur pour une boutique = somme des restes dus de ses arrivages − avoirs disponibles. Le patron voit aussi le total du réseau.
- Quand le patron corrige le prix d’achat d’un appareil, la différence corrige le reste dû de son arrivage, dans le compte de la boutique qui l’a acheté, avec la trace au journal ; le total facturé reste figé, et un reste dû négatif devient un avoir disponible.
- Une erreur de saisie se rattrape par une correction de compte : patron seul, montant en plus ou en moins sur un arrivage, motif obligatoire. Elle ne touche ni la caisse, ni le stock, ni le total facturé. Pas d’annulation d’arrivage ni de réponse du fournisseur en V1.
- Plancher des corrections : une correction ne fait jamais descendre la valeur d’un arrivage (total + corrections) sous 0 ; la ramener à 0 exactement est permis. La même règle vaut pour un prix d’achat corrigé. Une correction en plus n’a pas de plafond.
- Si une correction ou des frais de réparation rouvrent un arrivage soldé, sa date limite devient la date du jour + le délai habituel du fournisseur, pour qu’il ne naisse pas « en retard » *(choix du builder)*.

**Paiements fournisseur**

- Un paiement porte : fournisseur, boutique, montant > 0, date, moyen (espèces ou mobile money avec réseau et référence, hors caisse compris), source et note facultative.
- Source « caisse de la boutique » : le paiement crée une sortie de caisse du même montant et du même moyen, avec le motif « Paiement fournisseur {nom} ». Il est refusé si le solde de la caisse dans ce moyen est insuffisant.
- Source « banque » (décision du 23 déc. 2026, qui remplace « ni virement, ni chèque ») : virement ou chèque, avec la référence du virement ou le numéro du chèque obligatoire. Aucun mouvement de caisse ; la date peut être antérieure. Réservé au patron. L’app ne suit pas le solde du compte bancaire. L’annulation d’un tel paiement ne touche pas la caisse non plus.
- Source « hors caisse » : argent payé par le patron lui-même. Aucun mouvement de caisse ; la date peut être antérieure. Réservé au patron.
- Imputation : le paiement règle les arrivages de ce fournisseur dans cette boutique, de la date limite la plus ancienne à la plus récente, sauf si l’auteur choisit un arrivage précis. Un paiement supérieur au solde dû est refusé (pas d’avance au fournisseur en V1).
- Un paiement ne se modifie ni ne se supprime. Une erreur se corrige par une annulation (patron, motif obligatoire) qui écrit une ligne inverse et, si le paiement venait de la caisse, rentre le montant dans la caisse en cours. Un jeton unique par formulaire empêche un double paiement.

**Retours fournisseur**

1. Ouverture : la boutique choisit les articles à renvoyer, avec un motif obligatoire. Un appareil se choisit par IMEI : il est dans la boutique, en stock, prêt à vendre ou à réparer, et son dernier achat vient de ce fournisseur. Un accessoire se choisit par arrivage : quantité ≤ quantité achetée sur cet arrivage − déjà rendue, et ≤ stock.
2. Envoi : l’appareil passe au statut « chez le fournisseur » (ni vendable, ni transférable). L’accessoire sort du stock. L’app avertit sans bloquer si la garantie fournisseur est dépassée. Un retour envoyé par erreur s’annule tant qu’aucune ligne n’a de réponse : tout revient à l’état d’avant.
3. Réponse du fournisseur, ligne par ligne : *avoir* (montant proposé = prix d’achat de la ligne, modifiable à la baisse ; l’appareil passe « rendu au fournisseur ») ; *remplacement* (nouvel IMEI du même modèle, neuf ou d’occasion selon la saisie, entré au même prix d’achat ; il reprend le prix de vente de l’appareil rendu si l’état est le même, sinon il attend son prix ; aucun argent ne bouge) ; *réparé* (l’appareil est de nouveau vendable : « prêt à vendre » s’il était « à réparer », sinon son statut d’avant ; des frais facturés s’ajoutent à son coût de réparation et au solde dû) ; *refusé* (l’appareil revient « à réparer », donc invendable jusqu’à l’étape 7, qui construira la fin de réparation). Un accessoire accepte une réponse partielle : sur 5 chargeurs renvoyés, 3 en avoir et 2 refusés. Un accessoire refusé est remis en stock ou jeté *(choix du builder)*. « Réparé » ne concerne que les appareils.
4. Le retour se clôt quand chaque ligne a sa réponse. Un retour encore chez le fournisseur après un délai réglable par le patron (14 jours au départ) apparaît en alerte.

- Un avoir revient à la boutique qui a acheté l’article, même si une autre boutique le renvoie après un transfert ; la même règle vaut pour les frais de réparation facturés et pour le remboursement d’un avoir. Le retour et les mouvements de stock restent dans la boutique qui renvoie.
- Un avoir s’impute d’abord sur le reste dû le plus ancien de ce fournisseur dans cette boutique ; sinon il reste « avoir disponible », et le prochain arrivage le consomme avant tout paiement *(choix du builder)*. Le fournisseur peut aussi le rembourser : entrée de caisse « Remboursement fournisseur », ou par la banque, ou hors caisse, selon la même règle de source.
- Un accessoire rendu sort au coût moyen de sa ligne ; l’avoir vaut le prix unitaire de l’arrivage.
- Pendant un inventaire ouvert, l’envoi et les réponses qui bougent le stock sont refusés, comme un arrivage. Un appareil repris en troc n’a pas de fournisseur et ne se renvoie jamais.
- Un appareil rendu par un client en SAV et encore sous garantie fournisseur le signale sur sa fiche, avec « Renvoyer au fournisseur ». Rien n’est automatique.

## Modèle de données

La base compte une vingtaine de tables autour de trois objets : l’appareil suivi par IMEI, la vente et le troc. Les noms de tables suivent les conventions Laravel.

| Table | Contenu |
| --- | --- |
| users, roles, permissions | Comptes avec boutique de rattachement, rôles et droits réglables par utilisateur |
| customers | Nom, numéro de téléphone, adresse, niveau de fiche (simple ou complète), boutique d’origine |
| phone\_models | Marque, modèle, catégorie (téléphone, tablette, autre) |
| devices | Un appareil par ligne : modèle, IMEI unique, neuf ou occasion, statut, prix de revient, coût de réparation, prix de vente (vide pour un appareil neuf tant que le patron ne l’a pas enregistré), origine (achat ou troc), dernier arrivage (pour le fournisseur et la fin de garantie fournisseur) |
| products | Accessoires : nom, catégorie, quantité en stock, seuil d’alerte, prix d’achat, prix de vente |
| stock\_movements | Chaque entrée et sortie de stock : article, quantité, motif, document lié |
| sales | Client, vendeur, total, remise, statut, garantie en jours, validation par le patron ou le gérant, motif d’annulation |
| sale\_items | Appareil ou accessoire vendu, quantité, prix de vente et prix de revient copiés au moment de la vente |
| trade\_ins | Vente liée, appareil repris, valeur de départ, total des déductions, prix suggéré, prix final, complément, validation par le patron ou le gérant si le prix de reprise dépasse le plafond, déclaration de provenance du client (téléphone à lui, non volé, sans crédit chez un tiers) |
| trade\_in\_checks | Réponses du formulaire d’état pour un troc, avec la déduction appliquée à chaque réponse |
| device\_repairs | Réparation terminée d’un appareil du stock : coût, tiroir ou coffre, moyen, note, auteur |
| deduction\_rules | Groupe, point contrôlé, réponse, montant de déduction réglable |
| payments | Montant, moyen, réseau et référence mobile money, vente ou échéance liée, utilisateur |
| customer\_identities | Pièce d’identité d’un client, prise par une boutique : type, numéro, délivrance, expiration, photo privée |
| credit\_plans | Vente à crédit : numéro de contrat, état, acompte, rythme (jour, semaine ou mois), montant par échéance, personne de référence, accord du patron, contrat figé avec son barème et ses délais, photos du contrat signé, fin de rétractation, mise en demeure, consentement au blocage |
| installments | Échéance : date, montant, montant payé, pénalité payée, pénalité annulée par le patron ; le statut et la pénalité due se calculent à la lecture |
| credit\_payments, credit\_allocations | Paiement d’échéance en ajout seul : numéro de reçu, montant, part du prix et part de pénalité, reste à payer, annulation liée ; et sa répartition par échéance |
| cash\_movements | Entrées et sorties de caisse avec moyen de paiement et motif |
| recurring\_expenses | Dépenses récurrentes d’une boutique : libellé, montant prévu, rythme, prochaine échéance, approuvable par le gérant, active ou non |
| cash\_closings | Clôture du jour : solde calculé, montant compté, écart, note, compté par, vérifié par, date de vérification, clôturé par, date de clôture |
| settings | Plafond de remise, acompte minimum, durée maximale d’un crédit, barème des pénalités de retard, délai d’alerte des transferts, autres réglages communs à toutes les boutiques |
| activity\_logs | Qui a fait quoi, sur quel objet, valeur avant et après |
| inventories, inventory\_lines | Boutique, date, gérant, article compté (IMEI ou accessoire), quantité attendue et comptée, écart, motif, validation |
| suppliers | Fiche fournisseur commune : nom, contact, numéros, ville et adresse, délai de paiement et garantie habituels, note, archivage |
| purchases | Arrivage : fournisseur (et copie de son nom), numéro de facture, date, total figé, date limite de paiement, garantie fournisseur en jours |
| supplier\_ledger\_entries | Grand livre fournisseur en ajout seul : boutique, fournisseur, arrivage concerné, type (achat, paiement, avoir, correction, frais de réparation, remboursement d’avoir, annulation), montant signé |
| supplier\_payments | Paiement fournisseur en ajout seul : montant, moyen, réseau et référence mobile money, source (caisse, banque ou hors caisse), date, annulation liée |
| supplier\_returns, supplier\_return\_lines | Retour fournisseur numéroté par boutique, motif, articles renvoyés avec leur prix d’achat, réponse par ligne (avoir, remplacement, réparé, refusé), montant de l’avoir, appareil de remplacement, frais |
| after\_sales | SAV : vente et appareil concernés, motif du retour, décision (réparation, échange ou remboursement), coût de réparation, appareil de remplacement, montant remboursé, validée par, date |

**Règles de données**

- Tous les montants sont des entiers en FCFA, sans décimales.
- L’IMEI compte 15 chiffres et doit être unique. Une clé de contrôle invalide déclenche un avertissement, pas un blocage. L’IMEI se saisit à la main, sans lecteur de codes-barres ni lecture par la caméra.
- Le prix de revient est copié sur chaque ligne de vente : un changement de prix ultérieur ne modifie pas les bénéfices passés.
- Une vente, un troc ou un paiement d’échéance s’enregistre dans une seule transaction de base de données : tout passe ou rien ne passe.
- Les ventes, les clients et les appareils ne se suppriment pas. Ils s’archivent.

## Rôles, permissions et écrans

Trois rôles existent au départ : patron, gérant et vendeur. Le gérant est décrit dans la section « Plusieurs boutiques ». Le patron peut activer ou retirer chaque droit pour chaque utilisateur, le tableau donne les valeurs par défaut.

| Droit | Patron | Gérant par défaut | Vendeur par défaut |
| --- | --- | --- | --- |
| Vendre et faire un troc | Oui | Oui | Oui |
| Voir les prix d’achat, de reprise et les marges | Oui | Non | Non |
| Accorder une remise jusqu’au plafond | Oui | Oui | Oui |
| Valider une remise au-dessus du plafond | Oui | Oui | Non |
| Fixer les prix de vente des appareils d’occasion et des accessoires de sa boutique | Oui | Oui | Non |
| Fixer le prix de vente d’un appareil neuf | Oui | Non | Non |
| Saisir un coût de réparation | Oui | Non | Non |
| Créer une vente à crédit | Oui | Oui | Oui |
| Gérer les crédits en difficulté (rétractation, mise en demeure) | Oui | Oui | Non |
| Annuler une vente | Oui | Non | Non |
| Enregistrer une sortie de caisse | Oui | Non | Non |
| Approuver une dépense récurrente prévue par le patron | Oui | Oui | Non |
| Compter la caisse et clôturer la journée | Oui | Non | Oui |
| Vérifier le comptage de la caisse | Oui | Oui | Non |
| Voir les rapports | Oui | Non | Non |
| Valider un SAV (retour sous garantie) | Oui | Oui | Non |
| Valider les transferts de stock (envoi et réception) | Oui | Oui | Non |
| Faire et valider un inventaire de stock | Oui | Oui | Non |
| Créer et modifier les fiches fournisseurs | Oui | Non | Non |
| Payer un fournisseur depuis la caisse de sa boutique | Oui | Non | Non |
| Renvoyer un article au fournisseur et noter sa réponse | Oui | Oui | Non |
| Modifier les paramètres, les déductions et les utilisateurs | Oui | Non | Non |

Droits fournisseurs : les montants (total, reste dû, solde, paiements, avoirs) se voient avec le droit de voir les prix d’achat et les marges, ou avec le droit de payer un fournisseur, pour sa boutique seulement, car on ne paie pas une dette sans la voir. Les prix ligne par ligne demandent toujours le droit de voir les prix d’achat et les marges. Un gérant sans ce droit note un avoir sans voir le prix d’achat : il choisit le montant entier, sans qu’aucun montant s’affiche, ou saisit celui que le fournisseur accorde *(choix du builder)*. Pour un appareil transféré, un gérant ne voit pas quelle boutique reçoit l’avoir. À confirmer : le nom du fournisseur lui est aussi masqué sur la fiche d’un appareil acheté par une autre boutique. Un utilisateur qui peut enregistrer un arrivage crée un fournisseur manquant depuis l’arrivage. Payer depuis la caisse avec le droit dédié ne demande pas le droit général de sortie de caisse. Sont réservés au patron : paiement et remboursement d’avoir hors caisse, annulation d’un paiement, correction de compte, archivage d’un fournisseur, retour d’un appareil acheté par une autre boutique.

**Écrans**

L’interface est pensée d’abord pour le téléphone, puis adaptée à l’ordinateur. Les boutons restent grands et les saisies courtes, car le vendeur travaille debout devant le client.

- Connexion.
- Tableau de bord du patron : ventes du jour, caisse, retards de crédit, stock bas.
- Nouvelle vente : recherche par IMEI saisi à la main ou par nom, panier, remise, paiement, reçu.
- Nouveau troc, en quatre étapes : téléphone voulu et client, téléphone repris et formulaire d’état, prix et complément, paiement et reçu.
- Stock : appareils et accessoires, filtres par statut, alertes de seuil, prix de vente modifiables par le patron et le gérant (pour un appareil neuf, par le patron seul).
- Fiche appareil : IMEI, historique complet (achat ou troc, réparation, vente), prix de revient.
- Clients : liste, fiche, historique d’achats et de dettes, indicateur de retard dans une autre boutique.
- Nouveau crédit, en quatre étapes : article, client et référence, échéancier, vérification. Fiche crédit : contrat à imprimer, signature, paiements, échéancier et pénalités.
- Crédits et retards : échéanciers, retards triés, message WhatsApp préparé.
- Caisse : mouvements du jour, sorties, dépenses récurrentes à approuver, clôture en trois temps (comptage, vérification, puis clôture).
- Fournisseurs : liste (recherche, solde et retard avec le droit de voir les montants), fiche fournisseur (coordonnées, bouton Appeler et lien WhatsApp, arrivages et reste dû, paiements, avoirs, retours), payer un fournisseur, nouveau retour fournisseur, fiche retour avec la réponse ligne par ligne. Onglet « Factures fournisseurs » du stock, qui liste toutes les factures de la boutique. Nouvel arrivage avec choix du fournisseur et bloc « Règlement » ; fiche arrivage avec reste dû et état ; fiche appareil avec fournisseur et fin de garantie fournisseur. Accueil : fournisseurs à payer cette semaine, paiements en retard, retours en alerte.
- Rapports.
- Paramètres : plafond de remise, acompte minimum, durée maximale d’un crédit, barème des pénalités de retard, délai d’alerte des transferts, délai avant qu’un appareil dorme, déductions du formulaire d’état, utilisateurs et droits.
- Journal d’activité.

## Rapports du patron

Six rapports répondent aux questions du patron, tous réservés au droit « voir les rapports ». Chacun s’exporte en PDF et en Excel.

| Rapport | Contenu | Filtres |
| --- | --- | --- |
| Caisse du jour | Entrées, sorties et solde par moyen de paiement, écart à la clôture | Date, utilisateur |
| Bénéfice par téléphone | IMEI, modèle, prix de revient (achat ou reprise + réparation), prix de vente, bénéfice | Période, neuf ou occasion, vendeur |
| Stock et alertes | Appareils par statut, ancienneté en jours, accessoires sous le seuil d’alerte | Statut, catégorie |
| Trocs et dettes | Liste des trocs (téléphones, prix de reprise, complément), soldes dûs par client, échéances en retard et pénalités | Période, client, statut |
| Dettes fournisseurs | Solde par fournisseur et par boutique, à payer dans les 7 et 30 jours, en retard avec le nombre de jours, avoirs disponibles | Boutique, fournisseur, état |
| Achats et qualité par fournisseur | Montant acheté, nombre d’appareils et d’accessoires, appareils rendus et taux de retour, avoirs obtenus, bénéfice des appareils vendus venant de ce fournisseur | Période, boutique, fournisseur, neuf ou occasion |

Le rapport « Bénéfice par téléphone » gagne une colonne et un filtre fournisseur ; dans « Caisse du jour », les paiements fournisseur et les remboursements d’avoir apparaissent comme des lignes à part. Le total du rapport « Dettes fournisseurs » égale la somme du grand livre fournisseur, boutique par boutique et au total. Le tableau de bord regroupé gagne une tuile « À payer aux fournisseurs ».

**Décisions du 23 déc. 2026 sur les rapports**

- **Évolution de l’activité** : une page en plus des six rapports, pour décider. Elle compare la période choisie (mois en cours, mois dernier, semaine, 30 jours) à la précédente sur le même nombre de jours, et montre dans le temps les ventes, le bénéfice, les dépenses, l’argent encaissé, les dettes des clients et des fournisseurs, et le stock (nombre, valeur, entrées et sorties). Elle liste les modèles qui rapportent, ceux qui dorment, les boutiques, les vendeurs, les pertes, et ce qu’il faut surveiller, sans jamais affirmer la cause.
- **Bénéfice d’un crédit** : compté en entier le jour où le téléphone est remis, avec le reste dû affiché à côté.
- **Annulation, remboursement, échange** : comptés à leur propre date. Un mois passé ne change plus.
- **Résultat estimé** = bénéfice + pénalités encaissées − dépenses payées par la caisse, corrigé des écarts de caisse. Une dépense payée hors caisse n’y est pas : ce n’est pas un résultat comptable.
- Bénéfice, comparaison des boutiques, Évolution et achats par fournisseur demandent aussi le droit de voir les marges. Les autres rapports cachent les coûts sans ce droit, à l’écran comme dans les fichiers.
- Un appareil « dort » après 60 jours en vente, délai réglable par le patron.
- Fichiers : PDF jusqu’à 1 000 lignes, Excel jusqu’à 20 000, visibles de leur auteur seul et supprimés après 7 jours.

## Stack, sécurité, hébergement et sauvegardes

La base technique est Laravel + MySQL sur Hostinger, avec Blade, Alpine.js et Tailwind comme dans ton ERP actuel. Les points ci-dessous fixent ce que Claude Code doit mettre en place.

**Stack**

- Laravel (version stable la plus récente que tu utilises déjà), PHP, MySQL.
- Paquets à vérifier avant usage : spatie/laravel-permission pour les droits, spatie/laravel-activitylog pour le journal, barryvdh/laravel-dompdf pour les PDF, maatwebsite/excel pour les exports.
- Tests automatiques sur chaque règle de la section « Règles métier » : calcul du prix suggéré, troc refusé si le complément est négatif, troc bloqué pour un compte verrouillé, un téléphone non réparable, une boîte absente ou non conforme ou un crédit chez un tiers, IMEI vendu deux fois, annulation, prix d’un appareil neuf réservé au patron, échéancier, pénalité de retard, imputation d’un paiement, dépense récurrente approuvée par le gérant, clôture de caisse en trois temps, dette fournisseur (total figé, imputation des paiements, avoir), retour fournisseur.

**Fiabilité pendant les coupures**

- Chaque formulaire de vente ou de troc porte un jeton unique : un double clic ou un rechargement ne crée pas deux ventes.
- Le panier en cours se garde dans le navigateur, pour reprendre après une coupure sans tout ressaisir.

**Sécurité et données personnelles**

- HTTPS partout, mots de passe hachés, limitation des tentatives de connexion, session qui expire.
- Les photos de pièces d’identité et de contrats sont stockées hors du dossier public et visibles seulement avec le droit adapté.
- Le journal d’activité enregistre les prix modifiés, les remises, les annulations, les validations de SAV, d’inventaire, d’approbation de dépense, de vérification du comptage et de clôture de caisse, et les consultations de pièces d’identité.
- Les photos de pièces d’identité sont des données personnelles : vérifier les obligations liées à la loi ivoirienne sur la protection des données (autorité ARTCI) avant la mise en service.

**Hébergement et sauvegardes**

- Décision du 24 déc. 2026 : Nonké reste sur le compte actuel, qui porte aussi d’autres sites sous le même utilisateur. Le risque est accepté : un de ces sites piraté pourrait lire les fichiers de Nonké, pièces d’identité comprises.
- Production sur Hostinger, sur le compte Hostinger existant du patron, avec un nom de domaine à acheter plus tard chez Hostinger, pour tout le réseau de boutiques. D’ici là, les essais se font sur l’adresse provisoire fournie par Hostinger. L’hébergement doit monter en gamme avec le nombre de boutiques (voir la section « Plusieurs boutiques »).
- Sauvegarde quotidienne de la base et des fichiers privés vers un stockage externe, Backblaze B2 (décision du 23 déc. 2026), conservée 30 jours pour la base ; chaque photo ou contrat n’est envoyé qu’une fois et reste gardé. Les sauvegardes contiennent des pièces d’identité : espace B2 privé, fichiers chiffrés avant l’envoi, clés B2 seulement dans le `.env` du serveur. La clé secrète qui ouvre les sauvegardes n’est jamais sur le serveur : le patron la garde ailleurs. Mode d’emploi : `docs/mise-en-service.md`.
- Un test de restauration complet avant la mise en service, puis un par trimestre.

## Plan de construction par étapes

Dix étapes, dans cet ordre, chacune livrée avec ses tests et validée par toi avant de passer à la suivante. Claude Code travaille sur une branche par étape.

1. **Fondations et boutiques.** Projet Laravel, connexion, boutiques, rattachement des utilisateurs, filtre automatique par boutique, rôles et droits, réglages communs, journal d’activité, mise en page pensée pour le téléphone. Fin : le patron crée deux boutiques et un vendeur dans chacune, et chaque vendeur ne voit que sa boutique.
2. **Catalogue et stock.** Modèles communs, appareils par IMEI, accessoires, mouvements de stock par boutique, fiche appareil. Fin : ajouter un téléphone et un accessoire dans une boutique, puis lire leur historique.
3. **Transferts de stock.** Création, envoi, statut « en transit », réception, alerte si un transfert reste non reçu après 24 heures, écarts, inventaire de stock validé par le gérant. Fin : un téléphone passe d’une boutique à l’autre en gardant son prix, et son historique le montre, puis un inventaire règle un écart de stock.
4. **Clients et vente comptant.** Fiches clients, panier, remise plafonnée avec validation du patron ou du gérant, garantie, paiements, reçu thermique et PDF, annulation. Fin : une vente complète imprimée, stock à jour.
5. **Caisse.** Encaissements, sorties avec motif, dépenses récurrentes prévues et approuvées par le gérant, clôture de la journée en trois temps (comptage par le vendeur, vérification par le gérant ou le patron, clôture par le vendeur), boutique par boutique, SAV sous garantie avec réparation, échange ou remboursement validé par le gérant. Fin : la caisse du jour tombe juste sur des données d’essai, remboursement de SAV compris.
6. **Fournisseurs.** Fiches fournisseurs communes, arrivage rattaché à un fournisseur, achat comptant, en partie ou à crédit avec date limite, grand livre fournisseur par boutique, paiements depuis la caisse, par la banque ou hors caisse, retours fournisseur (avoir, remplacement, réparation), garantie fournisseur sur la fiche appareil, reprise des arrivages déjà saisis. Fin : un arrivage à crédit chez un grossiste, payé en deux fois dont une depuis la caisse, puis un téléphone défectueux renvoyé contre un avoir ; le solde du fournisseur, le stock et la caisse du jour tombent justes.
7. **Troc.** Déductions réglables, formulaire d’état, prix suggéré, assistant en quatre étapes, entrée du téléphone repris, coût de réparation. Fin : un troc de bout en bout, toutes les règles testées.
8. **Vente à crédit.** Acompte, échéancier sur trois mois au plus au rythme du client, contrat PDF, personne de référence, contrôle des retards dans toutes les boutiques, retards et pénalités, message WhatsApp, paiement d’échéance. Fin : un crédit suivi jusqu’à son dernier paiement.
9. **Rapports et exports.** Les six rapports avec filtre boutique, page « Évolution de l’activité », tableau de bord regroupé, exports PDF et Excel. Fin : chaque chiffre recoupe la caisse et le stock, boutique par boutique et au total.
10. **Durcissement et mise en service.** Revue de sécurité, test de charge avec des données simulées de plus de dix boutiques (arrivages à crédit et paiements fournisseur compris), saisie des fiches fournisseurs réelles avant l’essai, sauvegarde et test de restauration, suppression des données d’essai, fiches boutique complétées par le patron (logo, adresse et numéros de chaque boutique ; le nom Nonké et les couleurs bleu et blanc sont déjà connus), achat du nom de domaine chez Hostinger et branchement à l’application, prise en main. Fin : un essai de deux semaines en parallèle du cahier papier à Abengourou, sans écart, avant l’ouverture des deux autres boutiques de départ.

Le blocage à distance forme un projet à part, à lancer une fois la V1 stable.