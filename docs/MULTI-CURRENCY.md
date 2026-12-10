# USD and ZiG implementation plan

This work starts from the pre-currency snapshot on main. Build one stage at a time and independently verify it before moving on. Do not run migrations against the current shop database during development. Do not merge, deploy or enable ZiG until the complete workflow is verified on an isolated database and a candidate migration is checked on a backup copy.

## Agreed behavior

- USD is the base for product prices, inventory valuation, profit and combined audit totals. Compute ZiG (ZWG) prices from the saved, effective shop exchange rate. Store originals and converted amounts where applicable. Never change historic postings or reports when a new rate is set.
- Keep currency separate from payment channel: Cash, EcoCash and OneMoney in USD and ZWG, with existing channels retained where applicable. Digital payments never change physical cash. Recorded wallet activity alone does not prove a wallet balance; no provider integration or real money movement is planned.
- The supplier invoice stays in its original currency, with unit cost per item and a calculated total. A purchase does not post cash or receive stock. Each partial payment has an original amount, currency and method, plus the amount credited toward the invoice and any rate used. Multiple payment entries can cover the same purchase. Show the originals and the remaining invoice balance. Only a payment from the till changes its physical cash.
- One business day and till, with separate USD/ZWG opening, expected and counted cash. Close together atomically. Save the native variances and show the overall USD equivalent using the rate saved on that close. A net zero is not evidence that both currencies balanced. Separate shortages and overages across days; flag missing counts distinctly.
- Store exact integer minor units and use explicit rounding for conversion. Do not guess absent rates or historical currencies. Corrections reverse the original posting and rate, preserve the audit trail and do not recalculate prior balances using a new rate.
- Backdated postings use the shop-local original business date, not data-entry day. Keep the original occurrence and the entry timestamp. Preserve role restrictions.

## Stage gates

1. **Currency and rates.** Add USD/ZWG exact conversion and authorized dated rate settings. Test date boundaries, revisions, missing rates, negative variance, invalid amounts and rounding; keep current USD workflow and historical records unchanged.
2. **Till and close.** Add per-currency openings, movements and counts inside the existing till/business-day lock. Test atomicity, a mixed-currency mismatch, no double counting, missing versus zero count, closed-day locks and frozen close FX. Keep new UI disabled until source postings and reporting are ready.
3. **Supplier purchases/payments and stock costing.** Keep invoice pricing separate from payment allocation and native channel. A USD 20 invoice with USD 5 cash and ZWG 200 EcoCash at an example 100 ZWG/USD has USD 13 outstanding. Test overpayment rejection, partial stock receipt, frozen stock cost and exact reversals.
4. **Sales and expenses.** Post the native amount/channel and frozen USD equivalent; only physical cash updates the drawer. Use USD pricing and compute ZiG tender on the saved rate. Test unauthorized posting, original business dates, historical cost/profit and idempotency.
5. **Audit, summaries and documents.** Show original currency/channel and clearly labeled USD equivalent as appropriate in the dashboard, daily summaries, receipts and PDFs. Update the offline sheet. Check actual UI, PDF totals and shopkeeper visibility against the same transactions.
6. **Release verification.** Run a complete legacy and mixed-currency regression. Test migration/rollback on disposable databases, including a backup copy with known USD records. Review baseline comparisons for stock, cash, balances, profit and receipts; verify data stays untouched in the original checkout. Report what remains unverified before enabling the feature.
