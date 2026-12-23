# Étape 8 — Vente à crédit : plan d'implémentation

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Remettre un téléphone contre un acompte et un contrat signé, puis suivre les échéances, les retards et les pénalités jusqu'au dernier paiement.

**Architecture:** Un crédit est une `Sale` d'un seul appareil avec une ligne `credit_plans`. Avant signature, la vente suit les statuts d'attente existants ; à la signature elle devient `payee` et le crédit porte son propre état. Les paiements sont des documents `credit_payments` répartis par `credit_allocations` (lignes signées, datées) ; pénalités et retards se calculent à la lecture.

**Tech Stack:** Laravel 13, PHP 8.3, MySQL 8.4, Blade + Alpine 3 + Tailwind 4, dompdf.

**Spec:** [design](../specs/2026-12-23-etape-8-credit-design.md), [modèle de contrat](../specs/2026-12-23-etape-8-modele-contrat.md), SPEC.md, CLAUDE.md

## Global Constraints

- Montants entiers FCFA. `sales.total` = prix entier. Aucun frais de crédit. Un troc n'est jamais à crédit.
- Acompte ≥ `ceil(total × credit_acompte_min_pct / 100)` et < total. Minimum par échéance = `ceil(solde ÷ dates possibles)`. Somme des échéances = solde.
- Verrous : boutique, vente, crédit, échéances, appareils. Refus : `StockRuleViolation` ; droits : `allowed()` statique.
- Un non-patron ne lit d'une autre boutique que « en retard », sans nom, montant ni date.
- Un contrat signé ne change plus : barème, délais et valeurs copiés. Un modèle `contracts/vN` en service ne se modifie plus.
- Chaque `Payment` écrit une ligne de caisse. Jetons : section « Forms sent twice ».
- Tests : `bash .superpowers/test.sh --filter=X` ; suite : `bash .superpowers/test-all.sh`. `php vendor/bin/pint` avant chaque commit.

## Review Focus

1. Contrat préparé avant minuit, signé après : refusé, rien n'est écrit, « refaire le contrat » (Task 3, `test_contrat_de_la_veille_refuse`).
2. Petit solde où minimum × dates dépasse le solde : moins d'échéances, aucune à 0 (Task 1, `test_petit_solde`).
3. Deux paiements envoyés de suite pour la même somme avec deux jetons : le second est refusé s'il dépasse ce qui reste dû (Task 4, `test_montant_au_dessus_du_du_refuse`).
4. Patron en vue « toutes les boutiques » : signe et encaisse dans la boutique du crédit (Task 6, `test_patron_en_vue_toutes_encaisse_dans_la_boutique_du_credit`).
5. Client devenu en retard ailleurs entre la préparation et la signature : le crédit repart en attente, sans argent encaissé (Task 3, `test_retard_apparu_avant_la_signature`).

---

### Task 1: Calculs, tables et modèles

**Files:** Create `database/migrations/2026_12_25_080000_create_credits.php`, `…080001_grant_credit_permission.php`, `app/Enums/{CreditState,CreditRhythm,IdentityType}.php`, `app/Support/{CreditSchedule,CreditPenalty}.php`, `app/Models/{CreditPlan,Installment,CreditPayment,CreditAllocation,CustomerIdentity}.php`. Modify `Settings`, `SettingsRequest`, `settings/edit`, `Shop`, `ShopRequest`, `shops/_form`, `CashMovementType` (`acompte`, `echeance`), `nonke_permissions`, `AppServiceProvider` (`credit_plan`, `credit_payment`). Test `tests/Unit/{CreditScheduleTest,CreditPenaltyTest}.php`.

**Produces:**
- `CreditSchedule::dates(CarbonImmutable $start, CreditRhythm $rhythm, int $months, int $withdrawalDays): list<CarbonImmutable>`
- `CreditSchedule::minimum(int $balance, int $dates): int` ; `CreditSchedule::build(int $balance, int $amount, array $dates): list<array{due_on: CarbonImmutable, amount: int}>`
- `CreditPenalty::accrued(int $amount, CarbonImmutable $dueOn, array $parts, array $terms, CarbonImmutable $today): int`, `$parts` = `list<array{on: string, principal: int}>`, `$terms` = `{type, value, rhythm, grace, cap}`
- `CreditPlan` : `balance()`, `penaltiesDue()`, `owed()`, `overdue()`, `daysLate()`, `isLate()`, `isInDefault()`, `minimumDeposit()`, `scopeLate()` ; `Installment` : `remaining()`, `penaltyDue()`, `isOverdue()`
- `Customer::isLateAnywhere()`, `Customer::lateFlags(User): array{here: bool, elsewhere: bool}`

- [ ] Tests : contrat du 23/12/2026, solde 90 000, 3 mois, rétractation 3 j → journalier 87 dates (27/12 → 23/03), min 1 035, dernière 990 ; hebdomadaire 12 (30/12 → 17/03), 7 500 ; mensuel 3 × 30 000. 30 novembre + mensuel → 28 février. `test_petit_solde` : 100 F en 87 dates → 50 échéances de 2 F.
- [ ] Tests pénalité : 30 000 dus le 23/01, 1 %/mois, grâce 2 → 25/01 : 0 ; 26/01 : 300 ; 23/02 : 300 ; 24/02 : 600. Partiel de 10 000 le 01/02 → 24/02 : 500. Montant fixe, plafond, rythmes jour et semaine.
- [ ] Échec, code, succès, commit.

### Task 2: Préparer, accorder, contrat

**Files:** Create `app/Actions/Credits/{RecordCredit,ChangeCreditTerms,ReviewLateCustomer}.php`, `Concerns/WritesCredit.php`. Modify `RecordSale` (lignes partagées dans `ChecksSaleInput`/`WritesSaleStock`), `ReviewDiscount`, `ChangeDiscount`, `CollectSale`, `AbandonSale`. Test `CreditPrepareTest`, trait `BuildsCredits`.

**Produces:** `RecordCredit::handle(User, array $data): CreditPlan`, données `{shop_id, idempotency_key, customer_id, imei, accessories, discount, warranty_days, deposit, rhythm, installment_amount, reference_name, reference_phone, reference_link, approve_late}` ; `ChangeCreditTerms::handle(User, CreditPlan, array)` ; `ReviewLateCustomer::handle(User, CreditPlan, bool $accept, ?string $note)` ; `WritesCredit::advance(User, Sale, CreditPlan)` (statut selon les accords manquants, contrat émis quand il n'en manque aucun).

- [ ] Tests : réservation et contrat `ABG-C0001` ; acompte au franc près ; minimum refusé ; pièce d'identité, adresse et référence exigées ; retard dans l'autre boutique → `en_attente`, gérant refusé, patron accepte ; remise et retard cumulés → deux accords ; refus puis modification ; abandon ; accessoire seul refusé.
- [ ] Échec, code, succès, commit.

### Task 3: Signer, se rétracter, annuler, SAV, gardes

**Files:** Create `app/Actions/Credits/{SignCredit,WithdrawCredit}.php`. Modify `CancelSale`, `RefundAfterSale`, `ExchangeDevice`, `AfterSale::refundableAmount()`, `EntersDevice`, `CustomerController::archive`. Test `CreditSignTest`, `CreditEndTest`.

**Produces:** `SignCredit::handle(User, CreditPlan, array $payments, list<string> $photoPaths): CreditPlan` ; `WithdrawCredit extends CancelSale` (mêmes signatures, `credits.gerer`, avant la fin du délai).

- [ ] Tests : les cinq du Review Focus qui la concernent ; photo obligatoire ; acompte exact, type `acompte` ; réglage changé sans effet ; rétractation le 3e jour acceptée, le 4e refusée ; annulation `netPaid() = 0` ; remboursement SAV = versé sur le prix − accessoires ; échange suit le contrat ; IMEI non soldé refusé en facture et en troc.
- [ ] Échec, code, succès, commit.

### Task 4: Payer, corriger, relancer

**Files:** Create `app/Actions/Credits/{RecordCreditPayment,CancelCreditPayment,WaivePenalty,RecordFormalNotice}.php`, `app/Support/CreditMessages.php`. Test `CreditPaymentTest`.

**Produces:** `RecordCreditPayment::handle(User, CreditPlan, int $amount, array $parts, string $key): CreditPayment` ; `CancelCreditPayment::handle(User, CreditPayment, string $reason, CashPlace): CreditPayment` ; `WaivePenalty::handle(User, Installment, int $amount, string $reason)` ; `RecordFormalNotice::handle(User, CreditPlan)` ; `CreditMessages::{reminder,reference,notice}(CreditPlan): string`, `CreditMessages::link(string $phone, string $text): string`.

- [ ] Tests : paiement refusé pendant la rétractation, permis le lendemain ; pénalité puis montant ; surplus sur la suivante ; solde → `solde` ; annulation du dernier seulement, patron seul, recalcul ; pénalité réduite ; défaut à 3 échéances et 15 jours ; message à la référence sans chiffre ni « dette ».
- [ ] Échec, code, succès, commit.

### Task 5: Documents

**Files:** Create `resources/views/contracts/v1.blade.php`, `contracts/settled.blade.php`, `receipts/_credit-payment.blade.php`, `app/Http/Controllers/CreditDocumentController.php`, `CustomerIdentityController.php`. Modify `receipts/_body`, `receipts/_after-sale`. Test `CreditDocumentTest`.

- [ ] Tests : contrat avec identité, IMEI, échéancier, barème copié ; deux exemplaires ; mentions vides absentes ; attestation seulement si soldé ; photos : 404 pour l'autre boutique, 403 sans `credits.creer`, consultation d'identité au journal.
- [ ] Échec, code, succès, commit.

### Task 6: Écrans

**Files:** Create `app/Http/Controllers/{CreditController,CreditWorkflowController}.php`, `app/Http/Requests/CreditRequest.php`, `resources/views/credits/{create,index,show}.blade.php`, `components/credits/status.blade.php`, `resources/js/credit-form.js`. Modify routes, `Navigation`, `sales/{_tabs,show,index}`, `components/sales/status`, `customers/show`, `dashboard`, `ActivityPresenter`. Test `CreditScreenTest`, `FormReplayTest`, `CreditScopingTest`.

- [ ] Tests : chaque écran par rôle ; préparation et paiement rejoués ; cloisonnement ; Review Focus 4.
- [ ] Échec, code, succès, commit. Vérification dans Edge sur base jetable.

### Task 7: Fin d'étape

- [ ] `CreditScenarioTest` : scénario du design, caisse, stock et solde au franc.
- [ ] `DemoSeeder` : un crédit à signer, un en cours, un en retard, un soldé, créés par les actions.
- [ ] SPEC.md et CLAUDE.md, suite complète, relecture de la branche, PR.
