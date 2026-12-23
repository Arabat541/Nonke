<?php

/*
| Droits de l'application et valeurs par défaut par rôle.
| Source : SPEC.md, tableau « Rôles, permissions et écrans ».
| À la création d'un compte, les droits par défaut de son rôle sont copiés
| sur le compte ; le patron les coche ou décoche ensuite un par un.
*/

return [
    'labels' => [
        'ventes.vendre' => 'Vendre et faire un troc',
        'marges.voir' => "Voir les prix d'achat, de reprise et les marges",
        'remises.accorder' => "Accorder une remise jusqu'au plafond",
        'remises.valider' => 'Valider une remise au-dessus du plafond',
        'prix.fixer_occasion' => "Fixer les prix de vente des appareils d'occasion et des accessoires de sa boutique",
        'prix.fixer_neuf' => "Fixer le prix de vente d'un appareil neuf",
        'reparations.saisir_cout' => 'Saisir un coût de réparation',
        'credits.creer' => 'Créer une vente à crédit',
        'credits.gerer' => 'Gérer les crédits en difficulté (rétractation, mise en demeure)',
        'ventes.annuler' => 'Annuler une vente',
        'caisse.sortie' => 'Enregistrer une sortie de caisse',
        'depenses.approuver' => 'Approuver une dépense récurrente prévue par le patron',
        'caisse.compter_cloturer' => 'Compter la caisse et clôturer la journée',
        'caisse.verifier' => 'Vérifier le comptage de la caisse',
        'caisse.coffre' => "Sortir de l'argent du coffre",
        'caisse.collecter' => 'Collecter le coffre',
        'caisse.ajuster' => 'Corriger la caisse (ajustement)',
        'rapports.voir' => 'Voir les rapports',
        'sav.valider' => 'Valider un SAV (retour sous garantie)',
        'transferts.valider' => 'Valider les transferts de stock (envoi et réception)',
        'inventaires.faire' => 'Faire et valider un inventaire de stock',
        'parametres.gerer' => 'Modifier les paramètres, les déductions et les utilisateurs',
        'stock.acheter' => 'Enregistrer un achat de stock',
        'fournisseurs.gerer' => 'Créer et modifier les fiches fournisseurs',
        'fournisseurs.payer' => 'Payer un fournisseur depuis la caisse de sa boutique',
        'fournisseurs.retourner' => 'Renvoyer un article au fournisseur et noter sa réponse',
    ],

    'groups' => [
        'Vente' => ['ventes.vendre', 'remises.accorder', 'remises.valider', 'credits.creer', 'credits.gerer', 'ventes.annuler'],
        'Prix et marges' => ['marges.voir', 'prix.fixer_occasion', 'prix.fixer_neuf', 'reparations.saisir_cout'],
        'Caisse' => ['caisse.sortie', 'depenses.approuver', 'caisse.compter_cloturer', 'caisse.verifier', 'caisse.coffre', 'caisse.collecter', 'caisse.ajuster'],
        'Stock et SAV' => ['stock.acheter', 'sav.valider', 'transferts.valider', 'inventaires.faire', 'fournisseurs.gerer', 'fournisseurs.payer', 'fournisseurs.retourner'],
        'Pilotage' => ['rapports.voir', 'parametres.gerer'],
    ],

    /*
    | Droits réservés au patron : jamais cochables pour un gérant ou un vendeur
    | (SPEC : « pour un appareil neuf, le patron seul enregistre le prix » ; collecte du coffre et
    | ajustement de caisse : décision du patron, étape 5).
    */
    'patron_only' => ['prix.fixer_neuf', 'caisse.collecter', 'caisse.ajuster'],

    'roles' => [
        'patron' => 'Patron',
        'gerant' => 'Gérant',
        'vendeur' => 'Vendeur',
    ],

    'defaults' => [
        'patron' => '*',
        'gerant' => [
            'ventes.vendre', 'remises.accorder', 'remises.valider', 'prix.fixer_occasion',
            'credits.creer', 'credits.gerer', 'depenses.approuver', 'caisse.verifier', 'caisse.coffre', 'sav.valider',
            'transferts.valider', 'inventaires.faire', 'fournisseurs.retourner',
        ],
        'vendeur' => [
            'ventes.vendre', 'remises.accorder', 'credits.creer', 'caisse.compter_cloturer',
        ],
    ],
];
