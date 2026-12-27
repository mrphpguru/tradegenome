# ACC-1 · Trading account ledger (shipped 2026-11-19)

The owner's ask (19 Nov 2026): "keep records of what I bring in to trading since the start, and the status of my capital
today", maintained in TradeGenome behind login, **basic first but structured so the complete account and a journey
report can be built on it**.

**Mockups:** [94](AiBot/TradeGenomeSentinel/mockups/94_account_extras_mockup.html) account extras (built). Owner's words: [mockup list](AiBot/TradeGenomeSentinel/mockups/README.md).

## 1 · Shape

A new bounded context, `app/Domain/Account/`. It holds money, not trades. Trades stay in Execution, and the two meet
only in reports.

| Table (Laravel migrations, one each) | Holds |
|---|---|
| `trading_accounts` | One row per place trading money lives: `(user, broker, product, currency)`. Today these are CoinDCX futures INR and USDT. Later: other brokers, or a manual account for cash. |
| `account_transactions` | Every money movement, **signed** (+ in, − out), at broker precision (`decimal(28,12)`). `kind`: deposit · withdrawal · trading · other. `source`: broker · manual. The broker's own reason is kept. `dedup_key` is unique per user. |
| `account_balance_snapshots` | The balance the broker reported: the last read of each day (trader's timezone). It is the check on the ledger and the start of a daily balance history. |

There is no currency conversion: each account stays in its own currency.

## 2 · Kinds (CoinDCX futures)

| CoinDCX `reason` | Kind |
|---|---|
| `by_universal_wallet` credit / debit | deposit / withdrawal (money moved between the main wallet and futures) |
| `by_futures_order` | trading (realized P&L, fees and funding together; CoinDCX does not split them) |
| anything else | other: counted in the balance, shown apart, never guessed |

## 3 · Feed

Sentinel's account-sync loop (`bots/tradegenome_sentinel/account/capital.py`) runs hourly and does three things:
1. reads `GET /exchange/v1/derivatives/futures/wallets/transactions` and the wallets (read-only);
2. sends them to `POST internal/sentinel/account/sync` (shared key, bound to `sentinel.journal.user_id`);
3. sends the full history the first time, then only entries since the last send minus a 2-day overlap.

CoinDCX gives no entry id. A row is known by its fingerprint (broker, product, currency, ms, type, amount, reason) plus
its place among identical fingerprints in the read, so re-sending a read adds nothing.

To send by hand: `python -m bots.tradegenome_sentinel.account ledger`.

## 4 · The page: `/admin/account` ("Account" in the sidebar)

Derived on read by `AccountStatementBuilder` (read-only, bcmath at 12 places, percentages truncated):

- **Brought in** (and taken out).
- **Trading result**: as a % of what was brought in.
- **Balance today.**
- **Check against the broker**: the ledger's sum against the broker's last balance (within 0.01).
- **Month by month**: start, brought in, result, result % (against start + brought in), end. Months with no trades
  are listed too.
- **Money in and out**: every deposit and withdrawal with its date.

Descriptive words only, with a vocabulary guard test.

## 5 · Built the same day (19 Nov, second pass)

| Part | How |
|---|---|
| **P&L / fees / funding** | New table `account_trade_entries` (migration `2026_11_19_140000`). Each row is CoinDCX's positions/transactions entry (one fill, or one funding payment), keyed by `fill_id`. Checked live: Σ(amount − fee) = the wallet's trading entries, to the paisa (−₹32,231.43 = P&L −₹17,236.48 + fees −₹15,282.86 + funding +₹287.90). Any part the breakdown misses shows as "not in the breakdown". |
| **By market** | The same rows grouped by pair (XAU, NATGAS, ...), with fills and liquidations. |
| **Balance curve** | One point per day (trader's timezone): the balance and the net money brought in. The gap between them is what trading did. Inline SVG with a crosshair and tooltip, no library; colours checked with the dataviz validator in light and dark. |
| **Accounts kept by hand** | `+ Account` creates an account with broker `manual` (cash set aside, a broker not connected yet). Entries are typed on the page (`ManualAccountService`). A broker account takes no typed entries, because its ledger is the broker's and is checked against the broker's balance. Broker entries are never deleted; a typed entry is deleted with a second tap. |
| **Trades behind the money** | `AccountJourneyAssembler` reads the journal's closed CoinDCX trades in that wallet, through `AnalyticsService::setupOutcomes` only (the analytics invariant). Shown per month (trades, won and lost) and per setup (trades, won / lost, win rate, average R, small-sample flag). The journal keeps P&L in USDT, so money stays on the account side and nothing is converted. |

## 6 · Later (not built)

- Open P&L.
- A combined total across accounts of the same currency.
- The coach's month brake measured from the month's start + brought in (owner decision).
- An exportable statement.

Tests: `tests/Feature/Domain/Account/AccountLedgerTest.php` (10), `AccountJourneyTest.php` (6), `tests/test_sentinel_account_capital.py` (7).
