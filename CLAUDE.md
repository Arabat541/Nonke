# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project state

Laravel 13 app, built stage by stage on one git branch per stage (`etape-1-fondations`, …). [SPEC.md](SPEC.md) (in French) is the owner-validated source of truth: read the relevant section before implementing anything, and do not contradict a decision recorded there without asking. All 12 "Hypothèses à confirmer" are checked, so they are confirmed requirements. Each stage has a design doc in `docs/superpowers/specs/` and a task plan in `docs/superpowers/plans/`.

## Commands

PHP, Node and MySQL come from Laragon and are not on the Git Bash PATH. Prefix shell commands with:

```sh
export PATH="/c/laragon/bin/php/php-8.3.37-Win32-vs16-x64:/c/laragon/bin/nodejs/node-v22:/c/laragon/bin/mysql/mysql-8.4.3-winx64/bin:$PATH"
# Composer: php /c/laragon/bin/composer/composer.phar …
```

- Tests (MySQL database `nonke_test`, set in phpunit.xml): `php artisan test`; one test: `php artisan test --filter=test_name` or `--filter=ClassName`.
- Format: `php vendor/bin/pint`.
- Front: `npm run build` (or `npm run dev`). Serve: `php artisan serve`.
- Fresh local DB with demo data: `php artisan migrate:fresh --seed && php artisan db:seed --class=DemoSeeder` (patron `0101010101`, gérant/vendeur `020202020x` and `030303030x`, password `password`; the Abengourou gérant has `stock.acheter`; one purchase per shop, one received transfer, one transfer in alert, one validated inventory with a gap in the second shop; a few customers, one paid sale per shop, one pending sale with an over-cap discount in the first shop, one cancelled sale in the second, all created through the sales actions; in the first shop, all through the stage 5 actions and dated the two previous days: a closing finished the day before yesterday, yesterday's count waiting for the gérant's verification, two recurring expenses (one approved, the rent waiting for the patron), a partly paid purchase, one SAV per decision: refund, exchange with complement, repair).
- First patron in production: `php artisan nonke:create-patron`. `DatabaseSeeder` only seeds roles/permissions and settings (idempotent, safe in production).
- In Git Bash, set `MSYS_NO_PATHCONV=1` before passing a URL path like `/` to a PHP script, or it is rewritten to a Windows path.

## Stack and environment

- Laravel 13 + PHP 8.3 (pinned: `config.platform.php = 8.3.0`) + MySQL 8.4, Blade + Alpine.js 3 + Tailwind 4 (`@tailwindcss/vite`). Production on Hostinger (PHP 8.3 per site; `exec`/`proc_open` disabled, so queues run on the database driver via cron). Code goes in `domains/<domain>/app_laravel`, only `public/` exposed, like the owner's other projects. Production `.env`: `APP_ENV=production`, `APP_DEBUG=false`, `SESSION_SECURE_COOKIE=true`; run `php artisan storage:link` (shop logos). `ForceHttps` middleware redirects http→https in production; proxies are trusted.
- Packages: `spatie/laravel-permission` 8, `spatie/laravel-activitylog` **4.12** (v5 needs PHP 8.4). `barryvdh/laravel-dompdf` (A5 receipts). Still to add when needed: `maatwebsite/excel`.
- Locale: French UI (`lang/fr`), currency FCFA, timezone `Africa/Abidjan`. Mobile-first UI (sellers work standing, big buttons, short inputs).
- MySQL tests: a plain `Schema::create` inside a test commits the RefreshDatabase transaction and leaks data; use `$table->temporary()` for test-only tables (see `tests/Fixtures/ScopedThing.php`). Shop factory uses neutral city names on purpose.

## How stage 1 implemented the invariants

- `App\Support\ShopContext` gives the current shop: the user's shop for gérant/vendeur, the session choice (or null = all shops) for the patron, `runAs()` for jobs. `App\Models\Concerns\BelongsToShop` adds the global scope and forces `shop_id` on create/update for non-patrons; put it on every shop-scoped model. Never write those models with `saveQuietly()`, `createQuietly()`, `insert()`, `upsert()` or a query-builder `update(['shop_id' => …])`: they skip the model events that force `shop_id`. `ShopContext` is bound `scoped` (one per request/job) and caches its resolution; `select()` resets it.
- Permissions are direct per-user permissions (role defaults copied by `App\Actions\CreateUser` from `config/nonke_permissions.php`); roles carry none. `Gate::before` gives the patron everything. Permission names contain dots: read labels with `config('nonke_permissions.labels')[$name]`, never `config('...labels.'.$name)`.
- Journal rows carry the shop of the record changed (`tapActivity()` on Shop/User), `null` for shared settings and context switches.
- Shared settings: `App\Support\Settings` (`get`, `setMany` logs changed keys once). Journal: `App\Models\Activity` (shop-scoped, nullable `shop_id`), rendered by `App\Support\ActivityPresenter`.
- UI: one brand color defined in `resources/css/app.css` (`--color-primary`), system font, components `x-layouts.app`, `x-field`, `x-number-field`, `x-page-header`, `x-icon`. Phones stored as 10 digits (`App\Support\Phone::normalize`), shown by pairs (`Phone::format`), money with `fcfa()`.

## How stage 2 implemented stock

- Shared catalog: `PhoneModel` (brand, name, category) and `Accessory`; per-shop stock: `Device` (one row per IMEI, enums in `app/Enums`), `Product` (accessory line: quantity, `average_cost`, `sale_price`, `alert_threshold`), `Purchase` (« arrivage »), `StockMovement` (append-only: throws on update/delete). Morph aliases `device`, `product`, `purchase`.
- Write stock only through actions in `app/Actions/Stock` (`RecordPurchase`, `SetDevicePrice`, `SetProductPrice`, `CorrectDevice`): one transaction, `lockForUpdate`, a movement per change, quantity cached on `products` and always equal to the sum of its movements. Rule failures throw `App\Exceptions\StockRuleViolation` (field => message), turned into validation errors by controllers.
- IMEI lookups that must cross shops use `Device::withoutGlobalScope('shop')`; never tell a gérant/vendeur which shop holds an IMEI. To change a row's shop as a non-patron, call `$model->moveToShop($id)` before saving (the trait otherwise reverts it).
- Prices: new device = patron only (`prix.fixer_neuf` is in `config('nonke_permissions.patron_only')`, never grantable); used device and accessory = `prix.fixer_occasion`; stock purchases = `stock.acheter` (off by default). Costs are shown only with `marges.voir`, including in history (`App\Support\StockHistory`). Price changes are logged (log `prix`, updates only); patron corrections under log `stock`.
- Mobile bottom bar shows at most 5 entries (`Navigation::bottom`), the rest under `/menu`.

## How stage 3 implemented transfers and inventory

- `StockTransfer` is not `BelongsToShop`: its own global scope `shop` shows a transfer to both its sending and receiving shop. Items (`StockTransferItem`) point to the sender's `device`/`product` row and keep `previous_status` (restored on cancel, receipt, return) and `unit_cost`. Costs are never shown on transfer screens.
- During transit a device stays in the sending shop with status `en_transit`; `ReceiveTransfer` moves it with `moveToShop()` and keeps its sale price and costs. Accessories leave the sender at send time and join the receiver's product line (created if missing, weighted average cost, sender's price if none).
- Actions in `app/Actions/Stock`: `SendTransfer` (idempotency key, number `{receipt_prefix}-T0001`), `CancelTransfer`, `ReceiveTransfer`, `SettleTransfer` (patron only, note required), `MarkDeviceFound`, `OpenInventory`, `RecordInventoryScan`, `RecordInventoryCount`, `ReviewInventory` (read-only comparison), `ValidateInventory`, `CancelInventory`. Each exposes a static `allowed()` used by controllers and views instead of policies (`Gate::before` would bypass status checks for the patron).
- Device status `perdu` (missing after a transfer settlement or an inventory): not sellable, not listed in stock by default. Movement types `transfert_retour` and `perte` (quantity 0, the trace of a loss whose quantity already left); `ajustement` for inventory gaps and found devices.
- `App\Support\InventoryGuard::lockAndEnsure()` (inside the action's transaction: locks the shop rows, as `OpenInventory` does, then checks): while a shop has an open inventory, no transfer in or out, no settlement and no purchase. An inventory cannot open while a transfer of that shop is in transit. Counting is blind (expected quantities never sent to the counting page); `inventory_counts` are keyed by `accessory_id` so an accessory missing from the shop can be counted; results are frozen in `inventory_lines` and `inventories.below_threshold`.
- Transfer alert computed on read: `StockTransfer::alert()` / `isAlert()` against the `transfert_alerte_heures` setting (no scheduled job).

## How stage 4 implemented customers and cash sales

- `Customer` is shared (no `shop_id`, `origin_shop_id` only), keyed by a unique normalized phone, archived never deleted; journal log `client`.
- `Sale` (shop-scoped) statuses: `en_attente` (discount over the cap, waiting for validation), `refusee`, `a_encaisser`, `payee`, `abandonnee`, `annulee`. While pending, its devices are `reserve` (not sellable, not in the default stock list, `?statut=reserve` shows them; the device sheet links to the pending sale) and accessory quantity has already left the product line (movement `vente`); abandoning (or cancelling) puts them back (`annulation`, reason « Vente abandonnée »); a refusal does not move stock (the sale stays held).
- Actions in `app/Actions/Sales`: `RecordSale` (idempotency key; under the cap, or by an author with `remises.valider`, it is paid at once), `ReviewDiscount`, `ChangeDiscount`, `CollectSale`, `AbandonSale`, `CancelSale` (reason required). Each exposes a static `allowed()` used by controllers and views. Shared code in `Concerns/WritesSaleStock`. Journal log `vente` (« Remise accordée/validée/refusée/modifiée », « Vente abandonnée/annulée »), rendered by `ActivityPresenter::saleRows`.
- Lock order is always shop, then sale, then lines/items (same as inventory actions), so a sale and an inventory validation never deadlock. Selling during an inventory is allowed (`InventoryGuard` blocks only transfers and purchases); the inventory corrects itself.
- `payments` are append-only: a cancel writes `remboursement` rows, never edits or deletes. Since stage 5 it refunds the net per bucket (collected − already refunded, capped by `netPaid()`) from the place chosen at cancel time, not a mirror of each original payment. `Sale::netPaid()` = collected − refunded.
- Receipt number `{receipt_prefix}-V00001` is assigned when the sale is paid (at record or at `CollectSale`), under the shop lock; pending sales show « Vente en attente n° id » (`displayNumber()`).
- The discount is split across lines in proportion to their price (`App\Support\DiscountSplit`, remainder to the largest line); lines copy `unit_price`, `unit_cost`, `discount_share`, `line_total`, so later price changes never alter past margins. Costs/margins only with `marges.voir`.
- Inventory marks: `inventories.opened_movement_id` (last movement id when opened) and `inventory_counts.movement_mark` (last movement id when that quantity was entered). `ReviewInventory` reads the movements after the mark: accessory difference = counted + moved since the mark − current quantity, so selling during the count needs no recount. Outcomes `non_verifie` (expected device not scanned that moved since opening and came back, e.g. reserved then abandoned or sale cancelled), `sorti` (scanned device sold since opening, or reserved at any time), `a_recompter` (counted + moved < 0, the count cannot be right; validation refuses until recounted). `ValidateInventory` locks the shop first.
- Receipts: `ventes.ticket` (HTML sized for 58 mm thermal paper, print from the browser) and `ventes.pdf` (A5 via dompdf), both from the shop record, `--color-primary`, cancelled sales stamped « ANNULÉE » with the reason.
- Stock history (`StockHistory`) links `vente`/`annulation` movements to `ventes.show` for users with `ventes.vendre`. Stock list default excludes `vendu`, `reserve` and `perdu`.

## How stage 5 implemented cash and after-sales

- `cash_movements` (shop-scoped, append-only) is the single cash ledger: `place` (`tiroir`/`coffre`, enum `CashPlace`), `method` + `network` = the « poche » (`CashBucket`: `especes`, `orange`, `mtn`, `moov`, `wave`), signed `amount` (never 0), `type` (`CashMovementType`), `reason`, morph `source` (`payment`, `purchase`, `after_sale`, `recurring_expense`, `cash_closing`, `cash_collection`). Write it only through `App\Support\Cash::write()` / `recordPayment()` inside a transaction that locked the `shops` row first (`Concerns/LocksShop`); `Cash::balances()` sums per bucket, `Cash::available()` is what an outflow may take.
- Every `Payment` writes exactly one cash line (same signed amount, bucket, reference) in the same transaction: sale collection → `vente`, SAV complement → `complement_sav`, refund → `remboursement` in the chosen place. Tested as an invariant.
- Balance rule: an outflow is refused if its place/bucket would go below 0 (`StockRuleViolation` on `amount`); `ecart_cloture`, `vers_coffre` (closing transfer), `ecart_collecte`, `ajustement` bypass it. While a closing is open (`CashClosing::open()`), the drawer only counts lines after its `movement_mark`: the counted money is reserved for the safe.
- Closing in three steps, one open closing per shop: `CountCash` (`caisse.compter_cloturer`, blind: expected amounts never shown before the count; freezes `movement_mark`, `expected`, `counted`, `differences`; note required for a gap; a recount replaces it) → `ReviewCashCount` (`caisse.verifier`, never the counter, patron included; approve or send back with a reason) → `CloseCash` (writes `ecart_cloture` then the pair `vers_coffre`/`depuis_tiroir` per bucket: the drawer lines up to `movement_mark` then net to 0, lines after the mark stay in the drawer for the next period; `vers_coffre` bypasses the balance rule since it moves exactly the verified count). A finished closing never changes; corrections are patron `AdjustCash` lines in the current period.
- Safe: `MoveSafeToDrawer` (pair `vers_tiroir`/`depuis_coffre`); any outflow from the safe needs `caisse.coffre` (gérant + patron by default). `CollectSafe` (patron, `caisse.collecter`) writes `ecart_collecte` then `collecte` per bucket, safe back to 0, row in `cash_collections`. `caisse.collecter` and `caisse.ajuster` are `patron_only`. Free expense `RecordExpense` needs `caisse.sortie`; mobile money lines typed by hand need a reference. `RecordExpense`, `MoveSafeToDrawer`, `AdjustCash` and `CollectSafe` take the form's idempotency key (`LocksShop::onceInShopTransaction`: key on the cash line, on the `depuis_coffre` line for a safe move, on `cash_collections.idempotency_key` for a collection); a replay writes nothing. An empty safe cannot be collected. Closing/collection notes are 255 characters max.
- Supplier payments: `PaySupplier` (`stock.acheter`, idempotency key, type `fournisseur`, source the purchase); `purchases.total` is frozen at `RecordPurchase` (later `CorrectDevice` does not change it); payments ≤ total, `Purchase::remaining()`. Not blocked by an open inventory.
- Recurring expenses (`recurring_expenses`, declared by the patron on the shop sheet): due when `active` and `next_due_on` ≤ today (computed on read). `ApproveRecurringExpense` takes the due date shown (`dueOn` must equal `next_due_on`, so a double submit or a stale screen is refused), gérant only if `approvable_by_manager` and at the planned amount, patron any amount; `next_due_on` advances one week or one month (`addMonthNoOverflow`). `SkipRecurringExpense` (patron, note required) advances without cash.
- SAV (`after_sales`, number `{receipt_prefix}-S0001`, journal log `sav`), actions in `app/Actions/AfterSales`: `OpenAfterSale` (`ventes.vendre`; paid sale, device still `vendu`, warranty end = paid day + `warranty_days` ≥ today, no other open SAV; a replacement device chains via `previous_after_sale_id` with the original warranty end), `StartRepair`/`FinishRepair` (cost ≥ 0, `reparation_sav` outflow if > 0, device stays `vendu`, sale line cost untouched), `ExchangeDevice` (replacement sellable, priced, same shop; price ≥ `exchangeFloor()` = original `unit_price` + earlier complements, never cheaper; complement paid like a sale, `payments.after_sale_id`, `sale_id` null), `RefundAfterSale` (amount = `refundableAmount()` = `line_total` + earlier complements, never typed), `RefuseAfterSale` (note required). Decisions need `sav.valider`. Exchange and refund set `returned_at`/`after_sale_id` on the sale line and put the returned device back as `a_reparer`, `occasion`, no sale price (movement `sav` +1); the replacement leaves with `sav` −1 and its cost copied.
- `Sale::netPaid()` includes SAV complements and refunds. `CancelSale($actor, $sale, $reason, CashPlace)` refunds the net per bucket (collected − already refunded) from the chosen place, restocks only lines without `returned_at`, and refuses while a SAV is open/in repair or after an exchange.
- `ReviewInventory` treats `sav` movements like sales: an expected device that moved is `non_verifie`, a scanned replacement that left in an exchange is `sorti`, a returned device entered after opening is present if scanned and `non_verifie` (never `perdu`) if not.
- End-of-stage proof: `tests/Feature/CashDayScenarioTest.php` (a full day, closing and collection to the franc).

## Build order

Ten stages, in order, one git branch per stage, each delivered with tests and validated by the owner before the next (see "Plan de construction par étapes" in SPEC.md): 1 foundations & shops → 2 catalog & stock → 3 transfers & inventory → 4 customers & cash sale → 5 cash register & after-sales → 6 suppliers → 7 trade-in → 8 credit → 9 reports → 10 hardening & go-live. Stage 6 (added 2026-12-22) starts from [docs/superpowers/specs/2026-12-22-etape-6-fournisseurs-cadrage.md](docs/superpowers/specs/2026-12-22-etape-6-fournisseurs-cadrage.md); it keeps stage 5's purchase payment from the cash (`PaySupplier`, `purchases.total`) and turns it into a supplier-ledger payment with source "caisse", migrating existing ones. Remote locking, offline mode, auto SMS/WhatsApp, mobile-money APIs and detailed repair tracking are out of V1.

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

**Output.** Receipts as 58 mm thermal ticket and A5 PDF; credit contract PDF. Brand colors blue and white: primary blue `#1D4ED8` (validated by the owner on 2026-12-19), white background; reuse `--color-primary` for receipts and contracts; no logo yet, print the name only. Private files (ID photos, contracts) stored outside the public folder, in a per-shop directory. Reports filterable by shop(s); PDF/Excel exports run as background jobs; index shop + date on large tables; paginate everywhere.
