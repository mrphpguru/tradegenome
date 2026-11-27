---
name: trade-setup-tag
description: Doc 66 — Telegram asks which setup each new real lot came from; journal stores funding_wallet + sentinel_setup (live 9 Nov); wallet is NOT tied to strategy
metadata:
  type: project
---

Built 2026-11-09 (doc 66).
- **Telegram question:** the decisions listener asks once per new lot (≤30 min old, either wallet). The matched setup comes first with ✓; the choices are EMA5 / EMA buy / FVG / Stage A / Own idea, and a tap can change the answer.
- **Storage:** answers are saved in `storage/bot-sentinel/decisions/trade_setups.json`.
- **Journal:** account-sync sends wallet + setup + alert key. The journal stores them in the `strategy_executions` columns `funding_wallet`, `sentinel_setup` and `sentinel_setup_key` (Laravel migration 2026_11_09_120000).

**Why:** the owner can use any strategy in either wallet, depending on where the money is. So the wallet is a fact and the setup is asked; neither is inferred from the other.

**How to apply:** never infer the setup from the wallet or guess an untagged trade.

**Also built 9 Nov:**
- `/setups` (period, split and filters) from `SetupOutcomesReport`, counting CoinDCX trades only so every answer is in one currency.
- Real results in /review and in the weekly/monthly/quarterly reviews.
- `/tag` for older untagged trades. A tap posts `trades/tag` at once.
- Journal list and trade page show wallet and setup badges, with setup and wallet filters.
- On 9 Nov all 184 CoinDCX trades were still untagged.

Related: [[two-wallets]], [[trade-decisions]].
