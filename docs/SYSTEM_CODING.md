# TradeGenome — System Coding Standard (SC-1)

**Owner, 21 Nov 2026:** *"Yes I agree. No duplicate. Laravel product and all engine workers Python, as rich in library.
First write our system coding md so that we always follow it: it will save redo work and duplicates. We will also
have one to-do file, updated with every finding and everything decided for later. We also need to clean garbage code."*

This is the rule for **every line of code in this repository**, PHP and Python. It sits above the chapters that
already exist; each chapter stays canonical for its own area:

| Chapter | Governs |
|---|---|
| `docs/ONE_PRODUCT_PLAN.md` | who owns what (the system design) |
| `docs/CODING_STANDARDS.md` | Laravel / PHP inside `app/` (DTOs, Actions, Services, Repositories, Enums, Livewire) |
| `docs/DESIGN_SYSTEM.md` | every screen (tokens, components, layout by space, checks) |
| `docs/engine-platform/` | every engine (Manifest, Contract, Checklist) |
| `docs/AiBot/TradeGenomeSentinel/81_…` | every strategy's life (experiment → live → retired / deleted) |
| `docs/api-work/14_ONE_FEED_PLATFORM.md` | market data and feeds |
| **`docs/TODO.md`** | **the one to-do list** |

If a chapter and this file disagree, this file wins and the chapter is corrected in the same commit.

---

## 1 · The rules

### R1 · One owner per concept: search before you write

- Every concept has **one** home (`ONE_PRODUCT_PLAN.md` §4).
- Before writing anything, search **both** sides (`app/`, `bots/`, `resources/`, `routes/`, `docs/`) for the concept by
  its name and by its meaning (e.g. "FVG", "fair value gap", "imbalance").
- **If it exists:** extend it, or call it.
- **If it exists twice:** the work is to remove one, not to add a third.
- **A copy is allowed** only as a cache or a projection of the owner's data. It must be rebuilt from the owner, never
  edited by hand, and named so (`*_cache`, `*_view`).

### R2 · Language by role

| Role | Language | Where |
|---|---|---|
| **Product:** users, auth, pages, journal, executions, review, analytics, account, strategy registry, instrument identity, calendar, history store, broker configuration, APIs the engines call | **PHP / Laravel** | `app/`, `resources/`, `routes/`, `database/migrations/` |
| **Workers:** every engine (market facts, structure, liquidity, zones, regime, sessions-in-use), strategy evaluation (backtest = paper = live, same code), feed handlers, alerts / Telegram, broker actions, research, long-running or CPU-heavy jobs | **Python** (rich libraries) | `bots/tradegenome_sentinel/` (the engine service) |

- **No new engine or worker in PHP.** Existing PHP engine code (Price Structure Engine, MD-3 OI engine, acquisition
  jobs) keeps running until its Python owner is proven identical or better (`ONE_PRODUCT_PLAN` C5). Then it is removed
  (R12), never kept beside.
- **No product records owned by Python.**
  - Python reads them through Laravel's API or read-only SQL.
  - Python writes through Laravel's API (the journal already works this way), or to its own `sentinel_*` tables
    (schema by Laravel migrations, R7).

### R3 · Contracts, written once

The two languages meet only through four contracts. Each is **one file in `contracts/`** (JSON Schema), read by tests
on both sides:
1. **Market record:** bar / quote / tick, keyed by `instruments.id` (feed doc 14 §3).
2. **Engine fact:** namespace, type, version axes, as-of time, payload (`docs/engine-platform/01`).
3. **Strategy:** strategy id + version, the same in registry, backtest, paper, live, journal tag.
4. **Execution:** a trade is a Laravel execution; legs, times in UTC.

- A contract change is a new version of the file.
- Both sides' tests run against it in the same commit.
- No field travels between PHP and Python outside a contract.

### R4 · Accuracy first

- A change to **how** something is computed (speed, memory, storage, process, language) must give **identical
  answers**. Prove it with the recorded answers before it goes live, not after:
  - `viewer/answers.py`;
  - `saved-vs-viewer`;
  - a parity test;
  - fact-by-fact comparison.
- A change to **what** is computed is a rule change (R5), never a side effect.
- A difference found is reported with its count and examples, never smoothed over.

### R5 · Versions for every rule

- Every market rule, fact, regime, zone or strategy has a version (`lq-0.5`, `struct-0.1`, `zone-0.1`…).
- Once live, a version is **frozen**.
- A change is a new version **beside** it, compared on the same data. Switching is an owner decision, recorded in the
  rule's doc.
- Facts and results carry the version that made them.

### R6 · Configuration, never hard-coding

- **Hosts, ports, paths:** from the app map only.
- **Instruments, tick sizes, lots, sessions, holidays, expiries:** from instrument identity and the calendar.
- **Thresholds of a rule:** in the rule's versioned parameters.
- **Secrets:** `.env` / secret store only; read by feed handlers and broker-action workers, never by engines or pages.
- **No market is special in code:** no `if symbol == "XAU"` outside a profile or identity row.

### R7 · Data

- **Every schema change, both languages,** is a Laravel migration (recorded in `migrations`). Never raw DDL.
- **Every query that touches user data** is scoped by `user_id`.
- **Facts and market records are append-only.** A later different copy is a revision: kept and counted, never applied
  silently.
- **Times:** UTC in storage; the trader's zone only on screen.
- **Money:** exact decimals (bcmath in PHP, `Decimal` in Python); truncation rules as documented.

### R8 · Tests

- Every change runs the tests of the module it touches (full suite only when asked or truly required).
- **Every bug fixed gets a test** that fails before the fix.
- Guard tests stay on and are never weakened to pass:
  - vocabulary;
  - raw colours;
  - contracts;
  - engine conformance;
  - P3 freeze.
- **Any failing test found is fixed,** whoever broke it. A stale test is corrected to the current truth, with the reason
  in the commit.

### R9 · Words on screen and in alerts

Descriptive, never a market call, never causal or judging (the doctrine + vocabulary guards). Sample sizes always
shown; "not enough data yet (n = X, need Y)" instead of hiding.

### R10 · Experiments are isolated

- Research and new strategies live on `exp/<name>` branches, in their own worktree and folder (doc 81).
- Nothing in main imports, runs, schedules or shows an experiment.
- A reusable piece an experiment needs goes into main under a **neutral name**.

### R11 · Resources (the T40)

- **Measure before and after** any change to a live process: memory, CPU, latency.
- **No extra full-market process beside the live ones** without checking free memory first (lesson, 20 Nov).
- Long or heavy jobs run at low priority, one at a time.

### R12 · No garbage

| Kind | Rule |
|---|---|
| Dead code | deleted, never commented out or left "for later" (git keeps it) |
| Unused imports, functions, classes, routes, views, assets, tables | deleted with their tests and docs references |
| Duplicates | one removed (R1) |
| A feature removed | removed completely: code, tests, jobs, scheduler entries, routes, pages, settings, data folders; one line in its doc's record (SBR, 18 Nov, is the example) |
| An experiment ended | per doc 81: branch, worktree and folder deleted, one line kept |
| Debug output, temporary files, scratch scripts | never committed; scratch lives in the scratchpad |
| A frozen legacy store | kept only while a written plan needs it (e.g. legacy `trades` for Phase 5); otherwise removed |

Every deletion is checked first:
- **Search for references:** code, templates, routes, scheduler, systemd units, docs.
- **Run the touched tests.**

### R13 · Comments and names

- **Comments:** none by default; one line only for a WHY that the code cannot say (a hidden constraint, a measured
  fact, a workaround).
- **Names:** say what a thing is, in the trader's words where the trader sees it.
- **No strategy names on shared pieces** (R10).

### R14 · Docs and the one to-do

- **One canonical doc per concept;** CLAUDE.md lists them.
- **One to-do list:** `docs/TODO.md`.
  - Every finding, open question and "decided to do later" is **added** there as a dated line under its item.
  - Earlier lines are never rewritten or deleted; only ticked `[x]` or marked in progress `[~]`.
- **Decisions** are recorded in the owning doc with the date and the owner's words.

### R15 · Git

- Commit straight to `main` in this repo (owner rule); experiments on `exp/*` only.
- The message says what changed and why.
- Commits end with the attribution line; no model names in commits, code or docs.
- Data the owner wants on both machines is committed (bot data rule); secrets never.

---

## 2 · Definition of done (every change)

1. **R1 search done:** no second owner created.
2. **Right language and place (R2):** contracts respected (R3).
3. **Proven identical (R4)**, or a new version beside the old one (R5).
4. **Nothing hard-coded (R6):** migrations for schema (R7).
5. **The touched module's tests pass;** a new test for every fix (R8).
6. **Screens:** `DESIGN_SYSTEM.md` definition of done; words per R9. A page change runs `design/check.py --page <page>` (no page errors) **before** it is deployed (lesson, 21 Nov).
7. **No garbage left (R12):** nothing commented out, no unused code from this change.
8. **Docs and TODO:** the owning doc updated; findings and "later" items added to `docs/TODO.md` (R14).
9. **Committed and deployed as the owner's rules say;** measured if a live process changed (R11).

---

## 3 · Decisions

| Date | Decision |
|---|---|
| 21 Nov 2026 | SC-1 adopted. Laravel = product; every engine and worker = Python; no duplicates; one to-do file; garbage cleaned (R12). `ONE_PRODUCT_PLAN.md` D-1 … D-6 agreed by the owner. |
