# Étape 9 : rapports, évolution et exports — plan

**But** : six rapports, page Évolution (stock compris), comparaison et tableau de bord regroupé, exports en tâche de fond.
**Design** : [2026-12-24-etape-9-rapports-design.md](../specs/2026-12-24-etape-9-rapports-design.md). Exécution directe dans la session.

## Contraintes

- Chaque calcul reçoit une liste explicite de boutiques (`ReportFilters::$shopIds`) et ignore la portée automatique : une tâche de fond n'a pas d'utilisateur.
- Montants entiers en FCFA. Écran, PDF et Excel lisent le même `ReportResult`.
- Pas de `proc_open` en production. Tests jamais sur la base `nonke`.

## Points à surveiller, chacun avec son test

1. Réserve puis abandon le même jour : le stock d'hier ne bouge pas.
2. Appareil perdu en transfert, puis retrouvé (mouvements de quantité 0) : le stock retombe juste.
3. Échange sur un échange, puis remboursement : bénéfice final égal à la seule réparation.
4. Droit retiré ou gérant changé de boutique entre la demande d'export et la tâche ou le téléchargement.
5. Client dont le nom commence par « = » : texte dans l'Excel, pas formule.

## Tâches

- [x] **1. Copies à la vente.** Migration : `sale_items.condition`, `sale_items.purchase_id`, `after_sales.replacement_condition`, `after_sales.replacement_purchase_id`, reprise des lignes existantes, index, table `report_exports`. Écritures : `WritesSaleStock::addLines`, `RecordTradeIn`, `ExchangeDevice`. Réglage `stock_dormant_jours`. Tests : `ReportCopiesTest`.
- [x] **2. Calculs de base** (`app/Support/Reports`) : `ReportFilters`, `ProfitEvents::query(array $shopIds)`, `StockTimeline` (`devices()`, `accessories()`), `DebtTimeline` (`customers()`, `suppliers()`). Tests : `ProfitEventsTest`, `StockTimelineTest`.
- [x] **3. Six rapports et comparaison** : `Report` (abstraite), `Section`, `Column`, une classe par rapport, `ReportRegistry`. Tests : `ReportsTest` (recoupements, droits, cloisonnement).
- [x] **4. Évolution** : `Trend` (période, chiffres, courbes, classements), `TrendSignals::for(...)`. Tests : `TrendTest`, chaque seuil des deux côtés.
- [x] **5. Écrans** : `ReportController`, vues génériques, graphiques SVG, menu, tableau de bord regroupé. Tests : `ReportScreenTest`.
- [x] **6. Exports** : `ReportExport`, `GenerateReportExport`, Excel, PDF, planificateur, nettoyage. Tests : `ReportExportTest`, cas de `FormReplayTest`.
- [x] **7. Fin** : `ReportScenarioTest`, mesure de vitesse sur 50 000 ventes, données d'essai, CLAUDE.md, SPEC.md, Edge, suite complète, PR.
