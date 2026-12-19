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
| Blocage à distance | Module ultérieur, hors V1. Toutes les marques sont concernées, avec un dispositif par marque ou par famille de marques. |
| Droits d’accès | Le patron active ou retire chaque droit pour chaque utilisateur. Un gérant ou un vendeur ne voit que sa boutique. |
| Rapports | Caisse du jour, bénéfice par téléphone, stock et alertes, historique des trocs et des dettes. |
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
- Stock par boutique : entrées (achat, troc, transfert), sorties (vente, transfert), état de chaque appareil (en stock, à réparer, prêt à vendre, en transit, vendu).
- Inventaire de stock par boutique, fait et validé par le gérant.
- SAV : retour sous garantie d’un appareil vendu, décision validée par le gérant (réparation, échange ou remboursement).
- Vente comptant, avec acompte ou à crédit, avec remise plafonnée, garantie libre et reçu.
- Troc : formulaire d’état, prix de reprise suggéré, complément en argent, entrée du téléphone repris en stock.
- Réparation interne simple : un coût ajouté au prix de revient de l’appareil.
- Clients : fiche simple, ou fiche complète pour un crédit, commune à toutes les boutiques.
- Caisse : encaissements par moyen de paiement, sorties d’argent, clôture de la journée comptée par le vendeur, vérifiée par le gérant ou le patron, puis clôturée par le vendeur.
- Crédit : acompte minimum de 40 %, échéancier sur trois mois au plus à rythme journalier, hebdomadaire ou mensuel, contrat PDF, personne de référence, liste des retards avec pénalités et message WhatsApp préparé.
- Les quatre rapports du patron.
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

- Tables : shops, stock\_transfers et stock\_transfer\_items. Chaque utilisateur porte un shop\_id, laissé vide pour le patron qui voit toutes les boutiques.
- Colonne shop\_id sur devices, products, stock\_movements, sales, trade\_ins, payments, credit\_plans, installments, cash\_movements, recurring\_expenses, cash\_closings et activity\_logs. Les modèles, les déductions, les réglages et les fiches clients n’en portent pas : ils sont communs, et une fiche client garde seulement sa boutique d’origine. Le prix de vente suit la ligne de l’appareil ou de l’accessoire, donc sa boutique. Un transfert change la boutique de l’appareil, pas son prix.
- Le filtre de boutique s’applique automatiquement à chaque requête. Un test vérifie qu’un vendeur de la boutique A ne lit jamais une donnée de la boutique B.
- Le statut d’un appareil gagne la valeur « en transit ».

**Montée en charge (plus de dix boutiques)**

- Index sur la boutique et la date pour toutes les grandes tables, pagination partout.
- Rapports regroupés calculés par requêtes d’agrégation, exports PDF et Excel lancés en tâche de fond.
- Hébergement : les trois boutiques de départ restent sur le compte Hostinger existant si le test de charge de l’étape 9 le confirme ; un plan Hostinger Cloud ou un VPS dès que le réseau dépasse quelques boutiques, à confirmer sur la charge réelle.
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
7. Le client paie le complément (espèces, mobile money, acompte possible). À la validation, le téléphone cédé sort du stock et le téléphone repris y entre au statut « à réparer », avec son prix de reprise comme prix de revient.
8. L’app imprime un seul reçu : les deux IMEI, le prix de reprise, le complément payé, le client, sa déclaration de provenance et la garantie.
9. Quand le téléphone repris est réparé, un utilisateur autorisé saisit le coût de réparation. Il s’ajoute au prix de revient et le statut passe à « prêt à vendre ». Un appareil sans réparation passe directement à ce statut.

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

### Caisse

- Chaque encaissement et chaque sortie porte un moyen de paiement. Pour le mobile money : le réseau, le montant et la référence de transaction.
- Les sorties (achat de stock, dépenses de la boutique) exigent un motif. Le patron peut déclarer pour une boutique des dépenses récurrentes (le loyer ou l’électricité, par exemple) : libellé, montant prévu, rythme, et la case « approuvable par le gérant ». À chaque échéance, la dépense apparaît « à approuver » ; le gérant l’approuve au montant prévu, et l’app l’enregistre comme sortie de caisse, avec le libellé pour motif et le gérant pour auteur. Un autre montant, ou une dépense non déclarée, demande le patron. Chaque approbation est tracée dans le journal d’activité.
- La clôture de la journée se fait en trois temps. Un vendeur de la boutique compte toujours les espèces et enregistre le montant compté. L’app compare le solde d’espèces calculé et le montant compté, et l’écart est enregistré avec une note. Le gérant ou le patron vérifie ensuite que le comptage est exact, et celui qui a compté ne vérifie pas son propre comptage. Le vendeur clôture la caisse seulement après cette vérification. Une journée clôturée ne se modifie plus sans l’accord du patron.

## Modèle de données

La base compte une vingtaine de tables autour de trois objets : l’appareil suivi par IMEI, la vente et le troc. Les noms de tables suivent les conventions Laravel.

| Table | Contenu |
| --- | --- |
| users, roles, permissions | Comptes avec boutique de rattachement, rôles et droits réglables par utilisateur |
| customers | Nom, numéro de téléphone, adresse, pièce d’identité (type, numéro, photo), niveau de fiche (simple ou complète), boutique d’origine |
| phone\_models | Marque, modèle, catégorie (téléphone, tablette, autre) |
| devices | Un appareil par ligne : modèle, IMEI unique, neuf ou occasion, statut, prix de revient, coût de réparation, prix de vente (vide pour un appareil neuf tant que le patron ne l’a pas enregistré), origine (achat ou troc) |
| products | Accessoires : nom, catégorie, quantité en stock, seuil d’alerte, prix d’achat, prix de vente |
| stock\_movements | Chaque entrée et sortie de stock : article, quantité, motif, document lié |
| sales | Client, vendeur, total, remise, statut, garantie en jours, validation par le patron ou le gérant, motif d’annulation |
| sale\_items | Appareil ou accessoire vendu, quantité, prix de vente et prix de revient copiés au moment de la vente |
| trade\_ins | Vente liée, appareil repris, valeur de départ, total des déductions, prix suggéré, prix final, complément, validation par le patron ou le gérant si le prix de reprise dépasse le plafond, déclaration de provenance du client (téléphone à lui, non volé, sans crédit chez un tiers) |
| trade\_in\_checks | Réponses du formulaire d’état pour un troc, avec la déduction appliquée à chaque réponse |
| deduction\_rules | Groupe, point contrôlé, réponse, montant de déduction réglable |
| payments | Montant, moyen, réseau et référence mobile money, vente ou échéance liée, utilisateur |
| credit\_plans | Vente à crédit : acompte, rythme (jour, semaine ou mois), nombre d’échéances, minimum par échéance, personne de référence, photo du contrat signé, consentement au blocage |
| installments | Échéance : date, montant, montant payé, pénalité, pénalité payée, statut (à venir, payée, en retard) |
| cash\_movements | Entrées et sorties de caisse avec moyen de paiement et motif |
| recurring\_expenses | Dépenses récurrentes d’une boutique : libellé, montant prévu, rythme, prochaine échéance, approuvable par le gérant, active ou non |
| cash\_closings | Clôture du jour : solde calculé, montant compté, écart, note, compté par, vérifié par, date de vérification, clôturé par, date de clôture |
| settings | Plafond de remise, acompte minimum, durée maximale d’un crédit, barème des pénalités de retard, délai d’alerte des transferts, autres réglages communs à toutes les boutiques |
| activity\_logs | Qui a fait quoi, sur quel objet, valeur avant et après |
| inventories, inventory\_lines | Boutique, date, gérant, article compté (IMEI ou accessoire), quantité attendue et comptée, écart, motif, validation |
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
| Annuler une vente | Oui | Non | Non |
| Enregistrer une sortie de caisse | Oui | Non | Non |
| Approuver une dépense récurrente prévue par le patron | Oui | Oui | Non |
| Compter la caisse et clôturer la journée | Oui | Non | Oui |
| Vérifier le comptage de la caisse | Oui | Oui | Non |
| Voir les rapports | Oui | Non | Non |
| Valider un SAV (retour sous garantie) | Oui | Oui | Non |
| Valider les transferts de stock (envoi et réception) | Oui | Oui | Non |
| Faire et valider un inventaire de stock | Oui | Oui | Non |
| Modifier les paramètres, les déductions et les utilisateurs | Oui | Non | Non |

**Écrans**

L’interface est pensée d’abord pour le téléphone, puis adaptée à l’ordinateur. Les boutons restent grands et les saisies courtes, car le vendeur travaille debout devant le client.

- Connexion.
- Tableau de bord du patron : ventes du jour, caisse, retards de crédit, stock bas.
- Nouvelle vente : recherche par IMEI saisi à la main ou par nom, panier, remise, paiement, reçu.
- Nouveau troc, en quatre étapes : téléphone voulu et client, téléphone repris et formulaire d’état, prix et complément, paiement et reçu.
- Stock : appareils et accessoires, filtres par statut, alertes de seuil, prix de vente modifiables par le patron et le gérant (pour un appareil neuf, par le patron seul).
- Fiche appareil : IMEI, historique complet (achat ou troc, réparation, vente), prix de revient.
- Clients : liste, fiche, historique d’achats et de dettes, indicateur de retard dans une autre boutique.
- Crédits et retards : échéanciers, retards triés, message WhatsApp préparé.
- Caisse : mouvements du jour, sorties, dépenses récurrentes à approuver, clôture en trois temps (comptage, vérification, puis clôture).
- Rapports.
- Paramètres : plafond de remise, acompte minimum, durée maximale d’un crédit, barème des pénalités de retard, délai d’alerte des transferts, déductions du formulaire d’état, utilisateurs et droits.
- Journal d’activité.

## Rapports du patron

Quatre rapports répondent aux questions du patron, tous réservés au droit « voir les rapports ». Chacun s’exporte en PDF et en Excel.

| Rapport | Contenu | Filtres |
| --- | --- | --- |
| Caisse du jour | Entrées, sorties et solde par moyen de paiement, écart à la clôture | Date, utilisateur |
| Bénéfice par téléphone | IMEI, modèle, prix de revient (achat ou reprise + réparation), prix de vente, bénéfice | Période, neuf ou occasion, vendeur |
| Stock et alertes | Appareils par statut, ancienneté en jours, accessoires sous le seuil d’alerte | Statut, catégorie |
| Trocs et dettes | Liste des trocs (téléphones, prix de reprise, complément), soldes dûs par client, échéances en retard et pénalités | Période, client, statut |

## Stack, sécurité, hébergement et sauvegardes

La base technique est Laravel + MySQL sur Hostinger, avec Blade, Alpine.js et Tailwind comme dans ton ERP actuel. Les points ci-dessous fixent ce que Claude Code doit mettre en place.

**Stack**

- Laravel (version stable la plus récente que tu utilises déjà), PHP, MySQL.
- Paquets à vérifier avant usage : spatie/laravel-permission pour les droits, spatie/laravel-activitylog pour le journal, barryvdh/laravel-dompdf pour les PDF, maatwebsite/excel pour les exports.
- Tests automatiques sur chaque règle de la section « Règles métier » : calcul du prix suggéré, troc refusé si le complément est négatif, troc bloqué pour un compte verrouillé, un téléphone non réparable, une boîte absente ou non conforme ou un crédit chez un tiers, IMEI vendu deux fois, annulation, prix d’un appareil neuf réservé au patron, échéancier, pénalité de retard, imputation d’un paiement, dépense récurrente approuvée par le gérant, clôture de caisse en trois temps.

**Fiabilité pendant les coupures**

- Chaque formulaire de vente ou de troc porte un jeton unique : un double clic ou un rechargement ne crée pas deux ventes.
- Le panier en cours se garde dans le navigateur, pour reprendre après une coupure sans tout ressaisir.

**Sécurité et données personnelles**

- HTTPS partout, mots de passe hachés, limitation des tentatives de connexion, session qui expire.
- Les photos de pièces d’identité et de contrats sont stockées hors du dossier public et visibles seulement avec le droit adapté.
- Le journal d’activité enregistre les prix modifiés, les remises, les annulations, les validations de SAV, d’inventaire, d’approbation de dépense, de vérification du comptage et de clôture de caisse, et les consultations de pièces d’identité.
- Les photos de pièces d’identité sont des données personnelles : vérifier les obligations liées à la loi ivoirienne sur la protection des données (autorité ARTCI) avant la mise en service.

**Hébergement et sauvegardes**

- Production sur Hostinger, sur le compte Hostinger existant du patron, avec un nom de domaine à acheter plus tard chez Hostinger, pour tout le réseau de boutiques. D’ici là, les essais se font sur l’adresse provisoire fournie par Hostinger. L’hébergement doit monter en gamme avec le nombre de boutiques (voir la section « Plusieurs boutiques »).
- Sauvegarde quotidienne de la base et des fichiers privés vers un stockage externe, conservée 30 jours.
- Un test de restauration complet avant la mise en service, puis un par trimestre.

## Plan de construction par étapes

Neuf étapes, dans cet ordre, chacune livrée avec ses tests et validée par toi avant de passer à la suivante. Claude Code travaille sur une branche par étape.

1. **Fondations et boutiques.** Projet Laravel, connexion, boutiques, rattachement des utilisateurs, filtre automatique par boutique, rôles et droits, réglages communs, journal d’activité, mise en page pensée pour le téléphone. Fin : le patron crée deux boutiques et un vendeur dans chacune, et chaque vendeur ne voit que sa boutique.
2. **Catalogue et stock.** Modèles communs, appareils par IMEI, accessoires, mouvements de stock par boutique, fiche appareil. Fin : ajouter un téléphone et un accessoire dans une boutique, puis lire leur historique.
3. **Transferts de stock.** Création, envoi, statut « en transit », réception, alerte si un transfert reste non reçu après 24 heures, écarts, inventaire de stock validé par le gérant. Fin : un téléphone passe d’une boutique à l’autre en gardant son prix, et son historique le montre, puis un inventaire règle un écart de stock.
4. **Clients et vente comptant.** Fiches clients, panier, remise plafonnée avec validation du patron ou du gérant, garantie, paiements, reçu thermique et PDF, annulation. Fin : une vente complète imprimée, stock à jour.
5. **Caisse.** Encaissements, sorties avec motif, dépenses récurrentes prévues et approuvées par le gérant, clôture de la journée en trois temps (comptage par le vendeur, vérification par le gérant ou le patron, clôture par le vendeur), boutique par boutique, SAV sous garantie avec réparation, échange ou remboursement validé par le gérant. Fin : la caisse du jour tombe juste sur des données d’essai, remboursement de SAV compris.
6. **Troc.** Déductions réglables, formulaire d’état, prix suggéré, assistant en quatre étapes, entrée du téléphone repris, coût de réparation. Fin : un troc de bout en bout, toutes les règles testées.
7. **Vente à crédit.** Acompte, échéancier sur trois mois au plus au rythme du client, contrat PDF, personne de référence, contrôle des retards dans toutes les boutiques, retards et pénalités, message WhatsApp, paiement d’échéance. Fin : un crédit suivi jusqu’à son dernier paiement.
8. **Rapports et exports.** Les quatre rapports avec filtre boutique, tableau de bord regroupé, exports PDF et Excel. Fin : chaque chiffre recoupe la caisse et le stock, boutique par boutique et au total.
9. **Durcissement et mise en service.** Revue de sécurité, test de charge avec des données simulées de plus de dix boutiques, sauvegarde et test de restauration, suppression des données d’essai, fiches boutique complétées par le patron (logo, adresse et numéros de chaque boutique ; le nom Nonké et les couleurs bleu et blanc sont déjà connus), achat du nom de domaine chez Hostinger et branchement à l’application, prise en main. Fin : un essai de deux semaines en parallèle du cahier papier à Abengourou, sans écart, avant l’ouverture des deux autres boutiques de départ.

Le blocage à distance forme un projet à part, à lancer une fois la V1 stable.