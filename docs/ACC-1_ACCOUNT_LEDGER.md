# ACC-1 · Trading account ledger (basic, shipped 2026-11-19)

The owner's ask (19 Nov 2026): "keep records of what I bring in to trading since the start, and the status of my capital
today", maintained in TradeGenome behind login, **basic first but structured so the complete account and a journey
report can be built on it**.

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

## 5 · Later (not built)

Each of these builds on the same three tables:
- manual entries (cash outside a broker, corrections);
- other brokers;
- a daily balance curve from the snapshots;
- the journey report: capital against trades, setups and strategies, through `AnalyticsService`;
- splitting trading into P&L, fees and funding, from trade legs;
- open P&L;
- the coach's month brake measured from the month's start + brought in (owner decision pending).

Tests: `tests/Feature/Domain/Account/AccountLedgerTest.php` (10) and `tests/test_sentinel_account_capital.py` (6).
