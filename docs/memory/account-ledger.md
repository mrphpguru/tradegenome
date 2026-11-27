---
name: account-ledger
description: ACC-1 trading account ledger in TradeGenome (19 Nov 2026) — /admin/account, CoinDCX wallet entries hourly from Sentinel; basic now, owner wants full account + journey report later
metadata:
  type: project
---

Owner 19 Nov 2026: keep a record of money brought into trading since the start and today's capital, **in TradeGenome
behind login**, basic first but structured for a complete account and a "my journey" report later.

Built (a52910b5, doc docs/ACC-1_ACCOUNT_LEDGER.md): app/Domain/Account, tables trading_accounts /
account_transactions / account_balance_snapshots (Laravel migrations), POST internal/sentinel/account/sync,
bots/tradegenome_sentinel/account/capital.py hourly in sentinel@account, page /admin/account.
At 19 Nov: ₹56,000 brought in (7 transfers, 5 Apr–29 Sep), result −₹32,231 (−57.6%), balance ₹23,768.56 = CoinDCX.

Second pass the same day: P&L / fees / funding from CoinDCX positions/transactions (account_trade_entries, keyed by
fill_id; −17,236 P&L, −15,283 fees, +288 funding = −32,231), by market (XAU −25,975 net), balance curve, accounts and
entries kept by hand (broker accounts refuse typed entries), journal trades per month and per setup via AnalyticsService.

**Why:** the owner liked the month brake but wants the capital record behind it.

**How to apply:** later items in the doc's §6 (open P&L, combined total, brake base — owner decision, export). Related:
[[decision-coach-plan]], [[two-wallets]], [[feedback-db-changes-via-laravel-migrations]].
