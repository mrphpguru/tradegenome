# 66 · Which setup a real trade came from, and its wallet, in the journal

**Status:** live since 2026-11-09 (question 08:30 IST; results, /tag, journal badges later the same day).

## Why
- Doc 60's "Took it" records only the rule's paper result. A real CoinDCX trade was never linked to the setup behind it,
  so reviews could not show "my real EMA5 trades".
- Since doc 65 a trade can sit in either wallet. **Any strategy can use either wallet** (the owner's decision: it depends
  on where the money is), so the wallet is stored as a fact, never as the setup.

## Flow
1. **A new lot opens** in either wallet. The `decisions` listener sees it in the lots view and asks **once**:
   ```
   🆕 GOLD SHORT 0.002 @ 4130.89 · ₹ INR
   Which setup is this trade?
   ✓ Matches the EMA5 setup sent at 07:10 IST.
   [EMA5 · 07:10 ✓ matches]
   [EMA buy 15M] [FVG after CHoCH]
   [EMA200 trendline F1] [Own idea]
   ```
   The match is the same one Place SL uses (`protect/core.match`): the newest setup on the lot's side, sent at most
   4 hours before the fill, with its SL on the right side and its entry within 1R.
2. **A tap saves the answer** in `storage/bot-sentinel/decisions/trade_setups.json`. The alert key is saved only when
   the tapped setup is the matched one. Another tap changes the answer.
3. **account-sync** (every 15 s) sends `wallet`, `setup` and `setup_key` with the trade. A changed answer is sent again.
4. **The journal** stores them on `strategy_executions`: `funding_wallet`, `sentinel_setup`, `sentinel_setup_key`.
   A newer tag replaces an older one, and a sync without a tag leaves the stored one as it is.

## Rules
- **No answer means untagged.** Nothing is guessed.
- **Lots more than 30 minutes old** when first seen, for example after a restart, are recorded and not asked.
- **Only the owner's chat counts.** A tap from another chat, or for an unknown trade or setup, saves nothing.
- **No orders**, no rule changes.

## Database (Laravel migration)
`2026_11_09_120000_add_wallet_and_sentinel_setup_to_strategy_executions_table`:
- adds three nullable columns
- adds an index on (user_id, sentinel_setup)
- sets the earlier CoinDCX trades to `INR`

Applied with `php artisan tradegenome:db-setup`, the one command that builds Laravel and Sentinel schemas on any machine.

Allowed values are the enums `FundingWallet` (INR, USDT) and `SentinelSetup` (ema5, emabuy, ngfvg, stagea, own). The
endpoint refuses anything else.

## Asking about results (live 2026-11-09)
Answers come from the journal's analytics layer (`SetupOutcomesReport` through `AnalyticsService::setupOutcomes`), as
**closed CoinDCX trades only**, so every answer is in one currency (USDT). Every group shows trades, wins/losses, win
rate, average R (with how many trades have R), and total P&L. A group under 5 trades is flagged as a small sample.
Untagged trades are their own group.

| Telegram | Answers |
|---|---|
| `/setups` | last 30 days, by setup |
| `/setups week · month · quarter · year · all` | that period |
| `/setups wallet` · `both` · `market` | split by wallet, setup × wallet, or market |
| `/setups ema5` (any setup, or `untagged`) | that setup only, split by wallet |
| `/setups inr` · `usdt` | that wallet only |
| `/setups help` | the list above |
| `/review` | the rule's decisions as before, plus your real trades this week by setup |
| weekly / monthly / quarterly review (07:00 IST) | adds "Your real trades (journal), by setup" for the same period |
| `/tag` | asks the setup of up to 8 recent trades (14 days) that have none, older and closed ones too (🏷); `/tag` again for more |

A tap saves the answer here and also tags the journal straight away (`POST internal/sentinel/trades/tag`, by the trade's
key). If the journal does not have the trade yet, the next sync sends it.

## Journal pages
- **Trade list:** a ₹ INR / $ USDT badge and the setup badge (or "setup not tagged") under each CoinDCX trade.
  **Setup** and **wallet** filters, including "Not tagged".
- **Trade page:** the same badges in the header.

## Internal endpoints (shared key, `internal/sentinel/*`)
- `GET analytics/setups?from&to&by&setup&wallet`: the report above. Dates are in the account's timezone, `to` is inclusive.
- `POST trades/tag {key, setup, setup_key?}`: tags one synced trade, whatever its status. 404 if the key is unknown.
- `GET trades/untagged?days=14`: recent CoinDCX trades without a setup, newest 20.

## Tests
- `tests/test_sentinel_setup_tag.py` (5): asked once with the match first, old lots not asked, tap / change / alert
  link, foreign or unknown taps refused, and wallet + tag sent and re-sent on change.
- `tests/Feature/Domain/Execution/BrokerTradeTagTest.php` (2): stored, changed, kept, and unknown values refused.
- `SetupOutcomesTest.php` (5): by setup / wallet / both, tag later by key, untagged list, CoinDCX only, descriptive labels, no key → 401.
- `ExecutionIndexSetupFilterTest.php` (1): badges and the setup / wallet filters.
- 6 more Python tests for `/setups` parsing, periods, text, and `/tag`.
- The related Python set (254), Laravel Execution + Analytics + Livewire (198) pass. The one failure,
  `ComputeExecutionExcursionActionTest`, fails the same way without these changes.
