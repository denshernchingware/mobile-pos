# Point of Sale Mobile | Implementation Plan

## Purpose and current status

This is a shop record-keeping and remote monitoring system. The shopkeeper records what happened; the owner checks sales, stock, expenses, supplier balances, and till cash from another device. The first interface is the **Filament web panel**. **Laravel owns the data and business rules.** Later, the **Expo React Native** app calls Laravel's authenticated JSON APIs. It never calls Filament routes or computes its own balances.

- Verified baseline: Laravel 13.46.0, Filament 5.12.5, local SQLite, starter migrations and tests. Laravel returned HTTP 200 for `/admin/login` internally. Herd's `.test` hostname was not verified; for local development, use `php artisan serve` and `http://127.0.0.1:8000/admin/login` if needed.
- MVP: sales, stock received and balances, expenses, cash movements, daily summaries, and a change history.
- Next after MVP: physical stock-count workflow if not piloted yet, supplier purchases and payables, expanded analytics and exports. A basic stock count is included in the MVP reconciliation step below; a full stocktake workflow is later.
- Out of scope: customer checkout, payment processing, receipt printing, AI, offline sync, and mobile scaffolding during the backend phase. A stable sale reference is useful now; a downloadable digital receipt can follow later.
- Starting assumptions: one shop, one configured currency, one till, and whole-unit quantities. Decide the shop's actual currency and IANA timezone before using real records. Do not infer the shop timezone from where the owner is viewing it. If weighed items are required, agree on a fixed quantity precision before stock entry.

## How to run this plan

Select **one numbered step per prompt**. Build only its named outcome, add its tests, demo it in Filament where relevant, and stop. Steps are ordered by dependency. Do not scaffold future steps just to mark progress. Split any step further if its acceptance checks cannot fit a focused change. Mark a checkbox only after reporting what ran and what passed; a manual check you could not perform stays open.

## Rules that apply to every step

1. **Same backend for both clients.** Put posted business operations in Laravel actions/services. Filament resources and future controllers call those same actions. Apply policy checks on the server; hiding a button is not authorization. Resolve totals, actor and timestamps from trusted server-side inputs, not from values the client claims.
2. **Dated, attributable records.** Use a business date or occurrence time for reporting, and a separate recorded timestamp and authenticated actor for accountability. Store instants in UTC; interpret day/week/month boundaries in the shop timezone. Start the reporting week on Monday unless the owner chooses otherwise.
3. **No silent edits.** Drafts can be edited under policy. Posted sales, receipts, expenses, purchases, payments and cash movements cannot be overwritten or deleted through ordinary forms. Use linked reversals and replacements or explicit adjustment entries, with reason, actor and time. Keep the original visible and prevent repeat reversal. Audit identity and before/after values where relevant; never include passwords, tokens or secrets.
4. **Reliable postings.** Post related rows, ledgers, and audit entries in one DB transaction. Use deliberate concurrency controls, unique identifiers and idempotency for posting actions. A replay returns the original result; a reused submission ID with different data is rejected. Quantities and amounts must be valid. Avoid negative available stock by default. Use exact money arithmetic (minor units or fixed precision, never floats) and define rounding once.
5. **Separate sales, profit, stock and cash.** Declared card/mobile-money sales count toward sales, not till cash. Cash expenses reduce the till exactly once; noncash expenses still count as expenses. A bank deposit or owner withdrawal reduces till cash but is not an operating expense. Inventory purchases and supplier repayments are not operating expenses or a second cost of goods sold; their cash impact is recorded only if paid from the till.
6. **Keep financial figures explainable.** Inventory comes from movements (a cached balance may be rebuilt). Use a consistent valuation method, proposed moving weighted-average cost, fixed precision with explicit rounding. Freeze the cost and selling price on each posted sale line. Later product changes cannot rewrite prior profit. If a cost is missing or unreliable, show the affected sales and label profit/valuation incomplete rather than treating cost as zero. For delayed/backdated postings, enforce the rules for closed days and do not silently recalculate posted sales or closes.

## Backend and Filament: MVP build order

### [x] Step 01A | Owner and shopkeeper access

- Keep the existing Filament panel. Add a simple owner/shopkeeper permission model and apply a policy to panel access. Give the owner management/reporting rights and the shopkeeper entry rights as modules appear. No public registration or privilege escalation through user-editable fields. Keep local credentials out of code and deploy configuration.
- **Done when:** Owner and assigned shopkeeper can sign in; a guest, inactive account and unrelated user cannot access protected pages; only the owner can assign privileges. Feature tests cover allowed and denied cases.

### [x] Step 01B | Shop settings and audit foundation

- Add a minimal single-shop settings record (currency, timezone, till label) and an append-only audit writer. Record actor, action, affected record, time, relevant before/after values and reason where required. Expose owner-only audit history as each module starts writing events.
- **Done when:** A settings update is attributed and visible to the owner; the shopkeeper cannot access privileged audit views; day-boundary tests distinguish the occurrence date from the recorded timestamp. No products or transactions yet.

### [x] Step 02 | Product catalog only

- Add the product model, active/archive status, unique SKU, name, unit, default sale price and low-stock threshold. Optionally capture a default cost for entry suggestions; it is not evidence of received inventory or historical sale cost. Build a basic Filament form and table. Archive products with history instead of deleting them.
- **Done when:** The permitted user can create/search/archive a product. Duplicate SKU and invalid amounts are rejected. Editing a product cannot set a stock balance.

### [x] Step 03 | Opening stock and movement ledger

- Add posted inventory opening entries and the movement ledger. Each row links to its source, quantity direction, actor and business time. Opening entries record actual counted quantity and cost when known; require a setup entry before an item is sold. Reopening through editing is not allowed; the correction is a separate posting. Show the system quantity in Filament.
- **Done when:** Opening 10 units shows 10. Retrying the same opening submission creates one movement and one audit event. An invalid receipt or failed transaction does not partially post. No purchase/payable workflow in this step.

### [x] Step 04 | Stock received

- Record receipt reference/date, product lines, quantities and actual unit costs. Record supplier as a reference for now. Posting a receipt increases stock and updates inventory valuation using the agreed method; do not infer payment or an unpaid balance from a receipt. Preserve the index from receipt to inventory movements.
- **Done when:** Opening 10 at 4 and receiving 5 at 7 yields 15 units valued at 75 and an average cost of 5. An invalid line rolls back the entire receipt, and a retry cannot receive it twice.

### [x] Step 05 | Sales and declared tender

- Build a Filament Record Sale page for products, quantity, selling price, date/time and declared payment method. Save one stable reference, actor, lines and frozen cost. Post stock out and audit entries atomically. Keep a recorded Cash or noncash tender at this step; the till integration is Step 06. No payment gateway, no receipt printer.
- **Done when:** Selling 2 units at 10 each from Step 04 leaves 13 units, records sales of 20 and cost of 10, and does not change prior costs when a product price changes. Duplicate submit cannot create another sale or decrement stock twice. Oversell and unauthorized posting are rejected, including competing sales for the last available stock.

### [x] Step 06 | Till opening and cash movements

- Add one opening balance per till/business day and a dated cash movement ledger. Support additions, withdrawals and deposits. Link each posted cash sale to one till inflow by its sale ID, in the same transaction. Do not post a noncash sale to the till. Any earlier test sales that need carryover must be linked exactly once; do not invent opening cash or bulk rewrite history. No counted close yet.
- **Done when:** Opening 100 + cash sales 80 − one bank deposit 50 = expected till cash 130. A mobile-money sale of 60 brings recorded sales to 140 and leaves expected till cash at 130. Duplicate submit cannot duplicate a till entry.

### [x] Step 07 | Operating expenses

- Record date, category (rent, electricity, transport, food, wages or other), amount, description, reported payment source, and actor. MVP records expenses when paid; unpaid/accrual expense tracking is not included. A till-paid expense creates one linked cash outflow; an externally paid expense creates none. Keep both records and their audit history in one transaction.
- **Done when:** Cash expense 10 reduces the expected 130 to 120, and an externally paid operating expense of 15 leaves expected cash unchanged. Total operating expenses are 25. Replaying either expense cannot create extra rows.

### [x] Step 08A | Daily cash close

- Store closing cash physically counted, who counted and when, expected balance at close, and the variance. Treat counts as observations, not cash movements. Keep the close immutable; block late entries into a closed day until a controlled correction workflow is implemented. Do not carry an assumed balance into the next day without recording the next opening count.
- **Done when:** Expected 120 and counted 115 saves variance −5 without changing the till ledger. Matching figures yield zero. The next day has its own opening and close. Report a discrepancy as something to investigate, not proof of loss.

### [x] Step 08B | Basic physical stock counts and discrepancy view

- Record a dated physical count and expected quantity at that point, with actor and discrepancy. Counting alone does not change system stock. If the owner later confirms damaged or missing stock, Step 09 posts the adjustment with its reason.
- **Done when:** System 13 vs count 12 shows −1 and leaves the system quantity unchanged; existing counts remain understandable after a new sale.

### [x] Step 09A | Stock and cash adjustments with history

- Give the owner explicit actions for damaged/missing stock, confirmed stock count differences and cash corrections. Require reason and preserve original records; add linked transactions and history instead of editing old rows. For closed days, post a traceable current-period correction unless a separate, owner-approved reopen workflow is later built.
- **Done when:** Applying the −1 confirmed stock discrepancy posts one adjustment and results in 12 units, but the historical count and original stock movements remain unchanged. A confirmed cash correction links to the original, requires a reason, and is posted once. A shopkeeper cannot bypass the policy.

### [x] Step 09B | Sale, receipt and expense corrections

- Add owner-only reversal and replacement actions, one record type at a time if needed. Propagate the original posting effects to the appropriate stock and cash ledgers and audit history. Protect against double reversal and restoring/undoing stock that is no longer available for a reversal. Do not reopen dates or mutate snapshots silently.
- **Done when:** Reversing one cash sale restores its stock and reverses its till inflow once. Correcting a stock receipt or a paid expense leaves original and replacement linked, and reports use the net effect. A failed reversal leaves all original records intact.

### [x] Step 10A | Owner daily summary

- Add a Filament owner-only daily summary showing posted sales, expenses and expected till cash versus counted cash. Include date filters, drill-through to records, and empty-state behavior. Use consistent date and reversal rules; no manual KPI fields.
- **Done when:** Two different business days produce their own totals, and the data behind every total can be traced to its records. A separate owner session can see a sale entered by the shopkeeper. Do not call that remote access until verified on a second device against the same hosted backend.

### [x] Step 10B | Owner KPIs and history

- Add today/week/month sales, sales by product/tender, operating expenses, estimated gross profit (net recorded sales less frozen cost of goods sold), estimated net profit (gross profit less operating expenses), low-stock items, inventory value, stock discrepancies, and record activity by actor/time. Show missing costs and stock-value uncertainty. Show unpaid supplier balances only after Step 11, not as zero before they are tracked.
- **Done when:** Sale of 2 at 10 with cost 5 each and operating expenses of 3 gives sales 20, cost 10, gross profit 10 and estimated net profit 7. Changing current product cost does not change that day's result. Unauthorized users cannot read owner KPIs. Check boundaries at midnight and month/week changes.
- **Pilot gate:** Run the sales, receiving, expense, till close, discrepancy and correction workflow with test data. Before a remote pilot, verify authorized access over HTTPS on a second device and verify backup and restore on the target database. Do not publish the current local credentials or sample transactions.

## After MVP: separately authorized work

### [x] Step 11A | Suppliers and purchase documents

- Add suppliers and purchase headers/lines (quantity, unit cost, total, reference and dates). Link receipts to purchases, supporting partial receipts. A purchase record alone must not duplicate a stock receipt, and goods receipt must not imply a payment.
- **Done when:** Ordering 10 and receiving 6 records 6 in stock; posting or linking the purchase does not increase stock a second time.

### [x] Step 11B | Partial supplier payments and balances

- Add dated payment allocations, paid/unpaid balance by purchase and supplier, and payment sources. Post to till only if paid from the till. Extend controlled corrections and audit trail to purchase documents and payments.
- **Done when:** A 100 purchase paid 40 then 30 has 30 outstanding; repeated submission records one payment only. Repayment neither adds inventory nor reduces profit as an operating expense. The owner can drill down from unpaid balance to invoices and payments.

### [x] Step 12A | Downloadable sale receipts

- Add role-checked digital sale receipts from posted snapshots. Indicate reversals without altering the original.

### [x] Step 12B | Selected period PDF reports

- Add digital receipts or selected-period PDF exports only when requested. Filters and exports must use the same report logic as the dashboard. Product-pair analysis and a full multi-item stocktake are separate backlog items, not blockers for the MVP.

### [ ] Step 13A | Laravel mobile API contract

- Once the core flows are stable, agree which tasks move to mobile first. Version the authenticated JSON routes. Define request and response schemas, authorization, error shapes, pagination, and idempotency. Start with authentication and read-only catalog; add one write endpoint at a time using existing Laravel actions. Filament continues as the web admin.
- **Done when:** API tests cover allowed, denied, invalid and repeated requests. An identical sale through Filament or API creates the same economic records; neither client has a separate stock or cash formula.

### [ ] Step 13B | Expo integration

- Implement a small end-to-end mobile flow only after its API is verified. Start with sign-in and record a sale, with clear pending/saved/failed states. Keep the sale reference stable across retries. Verify on a real phone and confirm the owner sees the same record in Filament on another device. Do not process a payment.

## Default verification and handoff

Run targeted feature tests, then `php artisan test`. Check `php artisan migrate:status` for the intended local DB and use `php artisan route:list --path=admin` when the panel changes. Test policies, failed validation, rollback, repeat submission and reporting arithmetic where relevant. Use fictional test data and an isolated test database; never run destructive migration commands on the shop database. Before changes that affect concurrency or SQL behavior, also test on the production database engine in a disposable environment.

At the end of each step report: what changed, migrations introduced, tests run and outcome, exact Filament demo path, and any blocker. Stop and wait for the next instruction.

**First build prompt:** Read `AGENTS.md` and `docs/IMPLEMENTATION.md`. Implement **Step 01A only**. Keep the existing Filament panel. Show me the access tests and how to verify the two roles. Do not build any other module.
