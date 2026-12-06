# TradeGenome

**One sentence:** TradeGenome helps one trader find out which trading rules really have an edge, trade them
with discipline, and learn from every trade, on gold, silver, crude, natural gas (CoinDCX), and NIFTY (NSE).

**The promise:** *"Validate your edge. Decode your behaviour."* There are two tracks on one product:
- **Systematic:** idea → backtest → paper → live alerts → one-click → automatic, with the record kept at each step.
- **Discretionary:** journal → review → what my own trades say about me.

Read this page first (2 minutes). Then go to the page that matches what you need:

| You want to know… | Read |
|---|---|
| What is happening **right now**, what is waiting on the owner, what is next | [`docs/task.md`](docs/task.md) |
| **How the project got here** (timeline) and what is live / paused / retired | [`docs/PROGRESS.md`](docs/PROGRESS.md) |
| What **already exists** before you build anything ("I want to… → use this") | [`docs/START_HERE.md`](docs/START_HERE.md) |
| **Every doc**, grouped by status (rule / live / paused / history) | [`docs/INDEX.md`](docs/INDEX.md) |
| The **one to-do list** (every finding, dated) | [`docs/TODO.md`](docs/TODO.md) |
| Rules for AI agents working here | [`CLAUDE.md`](CLAUDE.md) (Claude) · [`AGENTS.md`](AGENTS.md) (Codex and others) |

---

## The product in one picture

```
                 ┌──────────────────────────────── TradeGenome ─────────────────────────────────┐
 Brokers /       │  Laravel (PHP) — the product shell + system of record                        │
 data feeds      │   users · journal · executions · analytics · account ledger · strategy        │
 ─────────────▶  │   registry · auto-trade control panel · the market-data platform              │
 Kotak Neo (NSE) │   (instrument_bars, option chains, calendars, Feed Guard health)             │
 SmartAPI, Fyers │                         ▲   four contracts (market record, engine fact,       │
 CoinDCX (crypto)│                         ▼   strategy, execution)                              │
                 │  Sentinel (Python) — every engine and worker                                 │
                 │   market engines · chart viewers · strategy evaluation · Telegram alert cards │
                 │   · SL / close / trailing with PIN · auto trade · Lens bot · Feed Guard      │
                 └──────────────────────────────────────────────────────────────────────────────┘
```

- **One owner per concept.** Laravel owns the product and the records; Sentinel (Python) owns every engine
  and worker. Never build the same thing on both sides. Plan: [`docs/ONE_PRODUCT_PLAN.md`](docs/ONE_PRODUCT_PLAN.md).
- **Coding rule for every line:** [`docs/SYSTEM_CODING.md`](docs/SYSTEM_CODING.md) (SC-1).
  **Screen rule for every page:** [`docs/DESIGN_SYSTEM.md`](docs/DESIGN_SYSTEM.md) (DS-1).
- **Product principle (frozen):** every decision screen follows **Day → Focus → Trust → Trigger → Self**
  ([`docs/PRODUCT_PRINCIPLE_DECISION_SPINE.md`](docs/PRODUCT_PRINCIPLE_DECISION_SPINE.md)).
- **Doctrine:** describe, never make market calls; always show sample sizes; accuracy before features;
  a strategy is automated only exactly as it was tested.

## Where the code is

| Folder | What |
|---|---|
| `app/`, `routes/`, `resources/`, `database/` | Laravel 13 app (PHP 8.5 on the T40, Livewire 3, Tailwind, MySQL 8) |
| `bots/tradegenome_sentinel/` | Sentinel: the Python engine service (engines, viewers, alerts, auto trade, Lens, Feed Guard) |
| `sidecar/` | Kotak Neo broker sidecar (Python FastAPI around the official SDK) |
| `sidecar-fyers/` | Fyers market-data sidecar (own venv) |
| `config/markets.json` | **The** market registry (every market Sentinel runs) |
| `contracts/` | Shared contracts read by PHP and Python (venues, schemas) |
| `design/` | Design-system tokens and the page checker (`design/check.py`) |
| `deploy/` | systemd units and deploy notes |
| `docs/` | All documentation (start at [`docs/INDEX.md`](docs/INDEX.md)) |
| `docs/memory/` | Shared memory for every bot and AI account (index: `docs/memory/MEMORY.md`) |

## Machines

- **T40** (Dell, Ubuntu): the only live server. Live copy `~/sentinel/tradegenome`: only `git pull` and restarts
  there, **never tests**.
- **Work copy** `~/work/tradegenome`: edit and test here. Experiments: `~/sentinel/tg-<name>` on `exp/<name>` branches.
- Sentinel home page (everything in one place): `https://t40.taila10275.ts.net:8760/` (Tailscale).

## How every session works (people and AI agents alike)

1. `git pull`, read [`docs/task.md`](docs/task.md) and the newest dated lines of [`docs/TODO.md`](docs/TODO.md).
2. Check the data feed is at 100% (`php artisan market:health-json` in the live copy, read-only). Fix what is short first.
3. Find your topic in [`docs/START_HERE.md`](docs/START_HERE.md). **Search, then extend. Never build a parallel copy.**
4. At the end: add a dated line to `docs/TODO.md`, update `docs/task.md` (and `docs/PROGRESS.md` if something
   shipped, paused or retired), then commit and push to `main`. Unpushed work does not exist for the other sessions.

**Always ask the owner first** before changing a strategy rule or alert threshold, anything with real money or
broker orders, deleting data not proven intact elsewhere, or anything outside the plan.
