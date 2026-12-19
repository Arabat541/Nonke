# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project state

Greenfield. The only file so far is [SPEC.md](SPEC.md) (in French): the full, owner-validated spec for **Nonké**, a multi-shop phone store app (sale, trade-in, credit, cash register, stock transfers). SPEC.md is the source of truth: read the relevant section before implementing anything, and do not contradict a decision recorded there without asking. All 12 "Hypothèses à confirmer" are checked, so they are confirmed requirements.

When the Laravel project is scaffolded, add the real build/test/lint commands to this file.

## Stack and environment

- Laravel (latest stable) + PHP + MySQL, Blade + Alpine.js + Tailwind. Production on Hostinger (shared hosting first, Cloud/VPS later).
- Local dev runs under Laragon on Windows (`c:\laragon\www\Nonké`; note the accented path).
- Packages planned, to verify before use: `spatie/laravel-permission`, `spatie/laravel-activitylog`, `barryvdh/laravel-dompdf`, `maatwebsite/excel`.
- Tests: `php artisan test`; single test: `php artisan test --filter=TestName`.
- Locale: French UI, currency FCFA, timezone `Africa/Abidjan`. Mobile-first UI (sellers work standing, big buttons, short inputs).

## Build order

Nine stages, in order, one git branch per stage, each delivered with tests and validated by the owner before the next (see "Plan de construction par étapes" in SPEC.md): 1 foundations & shops → 2 catalog & stock → 3 transfers & inventory → 4 customers & cash sale → 5 cash register & after-sales → 6 trade-in → 7 credit → 8 reports → 9 hardening & go-live. Remote locking, offline mode, auto SMS/WhatsApp, mobile-money APIs and detailed repair tracking are out of V1.

## Architecture invariants (cross-cutting, easy to get wrong)

**Multi-shop scoping.** One database, many shops (design for >10). Roles: `patron` (owner, `shop_id` null, sees all shops, picks the shop he views), `gérant` and `vendeur` (fixed to one shop, cannot change it).
- Shop-scoped tables carry `shop_id` and must be filtered automatically on every query (global scope): devices, products, stock_movements, sales, trade_ins, payments, credit_plans, installments, cash_movements, recurring_expenses, cash_closings, activity_logs.
- Shared (no `shop_id`): phone_models, deduction_rules, settings, customers (customers keep only an origin shop).
- A test must prove a seller of shop A never reads shop B's data.
- Cross-shop exceptions: a customer's overdue installments are visible in all shops as a flag only (no detail); ID-document photos are visible only in the shop that took them and to the patron.
- Receipt/contract numbering uses a per-shop prefix. Shop name, address, phones are read from the shop record, never hard-coded. Adding a shop requires no code change.

**Permissions.** Per-user toggleable permissions on top of role defaults (table in SPEC.md "Rôles, permissions et écrans"). Notable asymmetries: only the patron sets the price of a **new** device (a new device without a price cannot be sold); the gérant cannot count the cash; whoever counted the cash cannot verify their own count; cost price/margins are hidden from gérant and vendeur.

**Money and integrity.**
- All amounts are integers in FCFA, no decimals.
- Sale, trade-in, and installment payment each run in a single DB transaction.
- Each sale/trade-in form carries a unique idempotency token (no duplicates on double click or reload); in-progress cart persisted in the browser.
- Sales, customers, devices are never deleted, only archived/cancelled. A cancelled sale requires a reason, restocks items, and corrects the cash.
- Sale lines copy selling price and cost price at sale time; later price changes never alter past profit.
- Every price change, discount, cancellation, validation (after-sales, inventory, expense approval, cash count verification, closing) and ID-photo view goes to the activity log with before/after values.

**Devices.** Phones/tablets tracked one per row by IMEI (15 digits, unique, manual entry; bad Luhn check = warning, not block). Accessories tracked by quantity. Device statuses: en stock, à réparer, prêt à vendre, en transit, vendu. Cost price: new = purchase price; used = trade-in price + repair cost. A transferred device keeps its selling price. Schema must already include a lock status per device and a lock-consent field per credit plan (for the future remote-lock module), brand-agnostic.

**Core business rules** (each must have automated tests; details in SPEC.md "Règles métier"):
- Trade-in: suggested price = starting value − sum of condition-form deductions, floored at 0. Final price above suggested by more than the discount cap (default 5%) → pending validation by patron/gérant. Top-up = sold device price − final trade-in price; negative → refused (shop never pays out). Four blocking checks: iCloud/Google account not released, unrepairable, missing original box (or box IMEI mismatch), active third-party credit (e.g. Easybuy). Traded-in device enters stock as "à réparer".
- Discount above cap (setting, default 5%) → sale pending until patron/gérant validates.
- Credit: min deposit 40%, max 3 months, daily/weekly/monthly rhythm, min per installment = balance ÷ possible installments, rounded up to the franc. Penalty: 1% of the unpaid installment amount per started month late, after 2 grace days, configurable, never on the total balance. Payments settle the penalty first, then the installment. Credit refused if the customer is late in any shop, unless the patron approves.
- Cash closing in three steps: vendeur counts → gérant/patron verifies (not the counter) → vendeur closes. A closed day is immutable without patron approval. Recurring expenses approved by gérant only at the planned amount; anything else needs the patron.
- All tunables (discount cap, min deposit, max credit length, penalty scale, transfer alert delay, deductions) live in `settings`/`deduction_rules`, editable by the patron, shared by all shops.

**Output.** Receipts as 58 mm thermal ticket and A5 PDF; credit contract PDF. Brand colors blue and white (exact blue to be validated in stage 1); no logo yet, print the name only. Private files (ID photos, contracts) stored outside the public folder, in a per-shop directory. Reports filterable by shop(s); PDF/Excel exports run as background jobs; index shop + date on large tables; paginate everywhere.
