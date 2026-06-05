# TradeGenome — Secure Contract Note Import (Phase IMP-2)

> Canonical architecture reference for ingesting password-protected
> broker **contract note PDFs** (Kotak Neo) into native executions.
> **Design complete — no code yet.** Extends the `BrokerImport` domain
> created in IMP-1.
> Builds on `docs/IMP-1_BROKER_IMPORT.md`, `docs/SYSTEM_ARCHITECTURE.md`,
> `docs/CODING_STANDARDS.md`, `docs/DATABASE_DESIGN.md`.

## 0. Status & open decisions

This document is the agreed design. **All four decisions (D1–D4) are
confirmed.** Design is locked; implementation may proceed against §11.

| # | Decision | Status / value |
|---|---|---|
| D1 | PDF tooling | **CONFIRMED** — `pdftotext` (poppler/Xpdf) with `-upw` does decrypt **and** extract in one call, behind a swappable, mockable `ContractNoteDecryptor` interface. `qpdf` is **optional** (not needed in MVP — only for producing a decrypted PDF artifact, which D3 discards). Pin `pdftotext` as an explicit dependency; do not rely on the copy bundled with Laragon's Git. |
| D2 | Robustness escape hatch | **CONFIRMED** — PDF-only for MVP. Kotak Neo Trade Book CSV (fill-level) is the documented fallback to add *if* PDF parsing proves too fragile in real use — per OV-1, driven by observed friction, not built ahead. |
| D3 | Encrypted original | **CONFIRMED** — discard after parse. Hash the encrypted bytes for dedup; do not persist any PDF. Retaining the encrypted original as batch evidence is deferred. |
| D4 | Charges / P&L | **CONFIRMED** — P&L derived from fill prices only (gross). No brokerage/STT/GST modeling. Firmly not accounting software, even though the note contains the charge breakdown. |

## 1. Purpose & Scope

Every trading day the trader receives a password-protected, digitally
signed contract note PDF from the broker (Kotak Neo). Re-keying fills
— or even re-keying the IMP-1 Positions CSV — is the real ingestion
bottleneck: if import is painful, replay / analytics / reviews /
strategy intelligence / behavioral reflection all weaken downstream.

**The goal**: a trader uploads the encrypted contract note, enters the
password, and the system reconstructs the day's trading session —
extracting fills, aggregating them into per-instrument candidate legs
with real timestamps, and handing them to the *existing* IMP-1 compose
screen where the trader confirms grouping + strategy. Output is native
`StrategyExecution`s indistinguishable from manually-captured ones.

**In scope (IMP-2)**:
- Single broker, single document: **Kotak Neo contract note PDF**
- Password-protected + digitally signed PDFs (signature does not block
  text extraction; the *user password* is the encryption)
- **NSE F&O *and* MCX commodity option segments** — both appear on real
  notes (`OPTIDX …` on NSE, `OPTFUT …-MCX` on MCX), often in one note
- Fill-level extraction → time-ordered aggregation into closed
  per-instrument positions, with **real timestamps from the note**
- Reuse of the IMP-1 compose screen + `ImportTradeDraftsAction` verbatim

**Out of scope (defer)**:
- Other brokers, other documents (Trade Book CSV — see D2)
- NSE cash, MCX, currency segments of the note (shown but skipped)
- Charges / brokerage / tax modeling (D4)
- AI strategy inference / auto-tagging / auto-journaling (as IMP-1)
- OCR — contract notes are text PDFs, never scanned images
- Auto-detection of trade *structure* — the trader still composes
- Persisting the PDF or password (D3, §3)

## 2. Central architectural insight — reuse the IMP-1 back-half

IMP-1's pipeline is source-agnostic from the compose screen onward:

```
IMP-1:  CSV → KotakNeoPositionsParser → NormalizedRow[] ─┐
                                                          ├─→ compose (trader) → ImportTradeDraftsAction → materialize
IMP-2:  PDF → decrypt → extract → parse → aggregate ─────┘        (UNCHANGED — shared back-half)
```

IMP-2 is a **new front-half** that produces the same `NormalizedRow[]`
contract and hands off at the identical seam:
`App\Livewire\BrokerImport\BrokerImportWorkflow` (compose step) +
`App\Domain\BrokerImport\Actions\ImportTradeDraftsAction`.

**If the design forces changes downstream of the compose screen, that
is a smell — stop and reconsider.**

### The seam: extend `NormalizedRow` with timestamps

`NormalizedRow` today (per-instrument aggregate: weighted buy/sell avg,
net qty, `realizedPnl` from CSV) carries **no timestamps**. Contract
notes do. Add two nullable fields:

- `openedAt: ?CarbonImmutable` — time of first fill on the instrument
- `closedAt: ?CarbonImmutable` — time of last fill on the instrument

These are `null` for the IMP-1 CSV path (unchanged behavior — falls
back to 09:15/15:30 per IMP-1 §7) and populated for the IMP-2 PDF
path. The data-aware timestamp rule (IMP-1 §7) finally has real data:
imported executions get true intraday chronology in replay, and the
manual "trading date" entry on the upload screen is **derived from the
note header** instead of typed.

`realizedPnl` is **derived from the fill prices in the `FillAggregator`**
(gross, no charges — D4), reusing the same truncated weighted-average
prices that become the legs, so the stored P&L stays consistent with the
legs. (Design note: §2 originally assumed P&L would be left null and
derived by `ExecutionLifecycleOrchestrator` on replay. But IMP-1's
`ImportTradeDraftsAction` stores `realized_pnl` directly and never
invokes the orchestrator, so deriving at aggregation — rather than
relying on a replay that does not run — keeps the figure correct and
replay-stable. Contrast IMP-1's CSV path, which trusts the broker's
`Profit/Loss` column and accepts replay divergence.)

## 3. Security architecture (load-bearing)

The hard rules — *never store the password, never log it, never persist
a decrypted file* — drive the whole front-half.

### Password lifecycle

- **A password must NEVER be a public Livewire property.** Public props
  serialize to the browser and persist across requests. Decrypt + parse
  must happen in the **single request** the password is submitted; the
  property is set to `''` before that method returns.
- Exclude the password from the validation error bag; **scrub it from
  any exception message** the decryptor might throw (wrong-password
  errors must carry no echo of the input).
- Never write the password to logs, `pail`, or workflow events.

### Decrypted artifact lifecycle

- Decrypt to a **private, randomly-named temp path outside the web root**
  (`storage_path('app/private/contract-notes/tmp/…')` or `tempnam()`),
  never the public/evidence disk.
- Parse, then **delete in a `finally` block** so a parse exception still
  cleans up. No decrypted bytes survive the request.

### Encrypted original (D3 — discard)

- SHA-256 the **encrypted** bytes (no password needed) for the IMP-1
  dedup warning.
- Do not persist the PDF. Retaining the encrypted original as batch
  evidence is deferred until there's a concrete re-import/audit need.

### Decryptor abstraction (D1)

```
ContractNoteDecryptor (interface)
  extractText(string $encryptedPath, string $password): string  // decrypted plain text, never a file
PdftotextDecryptor (impl)     — shells out to: pdftotext -upw <pw> -raw <in.pdf> -
FakeDecryptor (test double)   — returns canned extracted text; no binary
```

The interface returns **text, not a decrypted file** — with
`pdftotext -upw` the decrypted PDF never touches disk, so D3 ("never
persist decrypted") is satisfied by construction. The interface keeps
the binary **swappable and mockable**: tests run on SQLite with no PDF
binary — they bind `FakeDecryptor` and feed canned extracted text, so
the brittle binary never runs in CI.

**Dependency**: `pdftotext` is present on this dev box (Xpdf 4.00, via
Laragon's Git) and supports `-upw`/`-opw`. Do **not** rely on Git's
bundled copy — pin a poppler/Xpdf `pdftotext` as an explicit, documented
dependency. `qpdf` is **not required** for MVP (it would only be needed
to emit a decrypted PDF artifact, which D3 discards).

## 4. Architectural overview — new pieces

All under the existing `app/Domain/BrokerImport/`:

```
app/Domain/BrokerImport/
├── Decryption/
│   ├── Contracts/ContractNoteDecryptor.php   — interface (D1), returns text
│   ├── PdftotextDecryptor.php                 — pdftotext -upw <pw> (decrypt + extract, one call)
│   └── FakeDecryptor.php                      — test double
├── Parsers/
│   └── KotakNeoContractNoteParser.php         — -raw text → ParsedContractNote (fills + summary)
├── Symbols/
│   └── KotakContractSymbolParser.php          — "OPTIDX/OPTFUT … CE/PE[-MCX]" → ParsedSymbol
├── DTOs/
│   ├── ContractNoteFill.php                   — ONE fill (exchange, side, qty, price, time, order/trade no)
│   ├── ContractSummaryLine.php                — broker's per-contract summary row (cross-check)
│   ├── ParsedContractNote.php                 — { fills, summary }
│   └── NormalizedRow.php                       — EXTENDED with openedAt/closedAt/direction (§2)
├── Services/
│   └── FillAggregator.php                     — fills → FillAggregationResult (rows + carryForward + crossCheck)
├── Exceptions/
│   ├── ContractNoteDecryptionException.php    — wrong password / not encrypted-as-expected
│   └── ContractNoteParseException.php          — table not locatable
└── Enums/
    └── BrokerSource.php                       — ADD case KotakNeoContractNote = 'kotak_neo_contract_note'
```

**Livewire**: extend `BrokerImportWorkflow` (or add a sibling upload
step) so the upload screen accepts a PDF + password, runs decrypt →
parse → aggregate, and lands on the *same* compose step. The
`imported_from` column added in IMP-1 gains the new enum value;
**no new migration** — `imported_from` is already a nullable string.

## 5. PDF → fills parsing (the brittle core)

Contract notes are **text PDFs** — text extraction, never OCR. This
section was rewritten after validating against two real notes: the
original `-layout` + single-line-header design did not survive contact
with reality (see §5.1).

**Extraction mode: `pdftotext -raw`, not `-layout`.** `-raw` emits text
in content-stream order, which lays each fill out as a regular block;
`-layout` scrambles the dense multi-fill sections so badly they can't be
parsed. (`-table` is Xpdf-only — avoided for poppler portability.)

The parser splits the `-raw` text into two regions:

- **Derivative Segment Summary** (one line per contract) → the broker's
  per-contract buy/sell weighted averages → `ContractSummaryLine[]`,
  kept for cross-checking (§6), not imported.
- **Detailed trade table** (after the first `Cl. Corp.` line) → fills.
  Each fill is a regular block:

  ```
  NSEF 1300000151966395 13:24:232078905 13:24:23   ← exch, order no, order-time+trade-no, trade-time
  OPTIDX NIFTY 26/MAY/26 23600                     ← contract description (wraps onto…)
  CE                                               ← …the next line
  B 65 175.4500 0.1538 175.6038 11,414.25          ← side, qty, gross price, brokerage, net, total
  ```

  A small state machine joins the wrapped contract lines, splits the
  glued `order-time + trade-no` token, and emits
  `ContractNoteFill { instrument, exchange, side, qty, price, tradeTime,
  orderNo, tradeNo }`. Exchange comes from the fill's prefix
  (`NSEF`→NSE, `MCX`→MCX, `BSEF`→BSE).

- **Symbol format**: `KotakContractSymbolParser` reads
  `OPT(IDX|FUT) <UND> <DD/MMM/YY> <STRIKE> <CE|PE>[-<EXCH>]` (year is
  explicit; CE→CALL, PE→PUT). This is *not* the IMP-1 Positions-CSV
  symbol, so it is a separate parser from `NseOptionSymbolParser`.
- **Brought-forward (B/F) rows are skipped** — they have no exchange/order
  header (no executed trade in this note), so the state machine never
  emits them as fills.
- **Trading date** is read from the `Trade Date DD/MM/YYYY` header and
  combined with each fill's trade time (so MCX night-session times like
  22:57:52 are preserved).
- **Never silently drop** (IMP-1 invariant): if the detailed table can't
  be located, throw `ContractNoteParseException`; the UI surfaces a
  "couldn't read this note" state. No partial imports.

### 5.1 What the real notes taught us

The synthetic fixture the parser was first built against bore no
resemblance to reality. Real Kotak notes: multi-line wrapped headers,
`Security / Contract description` (not "Contract Description"), wrapped
contract values, the `OPTIDX/OPTFUT … CE/PE` symbol format, an exchange
prefix rather than a suffix, multiple `Cl. Corp.` sections (NSE + MCX in
one note), and B/F opening positions. Both sample notes now parse and
aggregate with **zero cross-check discrepancies** against the broker's
printed summary.

## 6. Fill aggregation → candidate legs

Two distinct layers, preserving IMP-1's "suggest, never decide" line:

**System aggregates fills → candidate legs (new, legitimate):**
- Group `ContractNoteFill`s by instrument, order by `tradeTime`.
- Net buys against sells. Consecutive same-side fills (scaling in)
  collapse into one leg via **weighted-average price** (bcmath, truncate
  not round — project invariant).
- `openedAt` = first fill time; `closedAt` = last fill time.
- Emit one `NormalizedRow` per closed per-instrument position.

**Trader composes legs → trades (unchanged from IMP-1):** synthetics,
hedges, spreads stay a human decision on the compose screen.
`Auto-pair by strike` still applies.

**The hard case — same instrument long-then-short intraday.** Fills must
**split into two executions**, not net to zero. Real notes exercise this
constantly (scalping the same contract repeatedly): the time-ordered
walk reconstructs each round-trip the broker's netted summary hides.

**Summary cross-check.** After aggregation, the broker's printed
per-contract buy/sell quantities (from `ContractSummaryLine[]`) are
compared against the aggregated totals. A contract checked only when it
has both a buy and a sell summary line (a one-sided line means the other
leg was brought forward, so it can't close from this note). Mismatches
are reported as non-blocking `crossCheck` warnings and shown on the
compose screen — they never silently pass.

## 7. Reconstruction workflow & UI

`Upload encrypted PDF → enter password → decrypt(temp) → extract text →
parse fills → aggregate to candidate legs → [SAME IMP-1 compose screen]
→ trader confirms grouping + strategy → ImportTradeDraftsAction →
replay/review ready.`

New UI relative to IMP-1:
- **Upload step** gains a password field (handled per §3) and, after
  decrypt, a header summary: *"This note covers {date} — {N} fills
  across {M} instruments ({segment})."*
- **Fills→legs preview** before composing — e.g. *"3 fills → NIFTY 23500
  CE: buy avg 202.80 @ 09:17, sell avg 216.60 @ 09:45."* This is where
  reconstruction errors get caught before materialization.
- **Compose + Done** steps reused unchanged from IMP-1 §9.

Upgrade over IMP-1: trading date + timestamps come from the note, so the
manual date picker is gone and replay gets real chronology.

## 8. Persistence

Identical to IMP-1 §10. `ImportTradeDraftsAction` runs in one
transaction per batch, creating `ExecutionGroup` → `StrategyExecution`
→ `TradeLeg`, stamping `import_batch_id` + `imported_from =
kotak_neo_contract_note`. Workflow events (`execution.opened` /
`execution.closed`) fire so imported executions are first-class
downstream. The only behavioral change: `opened_at` / `closed_at` come
from the aggregated fill times (data-aware path), and `realized_pnl` is
derived from fill prices at aggregation (D4) using the same averages as
the legs — so a later replay reproduces it and no
`execution.replay_mutated` divergence arises.

## 9. Edge cases

| Case | Handling |
|---|---|
| Wrong password | `ContractNoteDecryptionException` → re-prompt, generic message (no echo), rate-limit attempts |
| PDF not actually encrypted | Allow empty password, skip decrypt |
| Non-extractable text (flattened/scanned note) | Fail clearly — "couldn't read this note as text"; no OCR |
| Multiple segments (F&O + cash + MCX) | MVP = NSE F&O options only; other segments shown but skipped with a visible notice |
| Instrument doesn't net to zero (carry-forward) | Flag as open; IMP-1 materializes closed only — skip with notice |
| Same instrument long-then-short intraday | Split into separate executions (§6, the hard heuristic) |
| Duplicate note re-uploaded | SHA-256 the encrypted bytes → soft warning + "import anyway" (IMP-1 parity) |
| Multi-page note | Concatenate extracted text before table parse |
| Garbled / partial table parse | Surface raw text, never partial-import |
| Decrypt succeeds, zero parseable fills | Same "no importable rows" message as IMP-1 |

## 10. Anti-patterns (do not do)

- **Don't auto-detect trade structure.** Aggregating fills into a single
  instrument's leg is fine; composing legs into synthetics/hedges stays
  the trader's call.
- **Don't model charges / build P&L reconciliation** (D4). Replay derives
  P&L. The note's charge block is not ingested in MVP.
- **Don't persist the PDF or password** (§3). Discard decrypted artifact
  in `finally`; never log the password.
- **Don't run the real PDF binary in tests.** Bind `FakeDecryptor`.
- **Don't build OCR.** Contract notes are text PDFs.
- **Don't add other brokers/segments yet.** `BrokerSource` gains exactly
  one value.
- **Don't generalize beyond two parsers.** A parser *interface* is
  justified now (CSV + PDF are the two real implementations); a
  multi-broker framework is not.

## 11. Recommended MVP implementation order

1. `ContractNoteDecryptor` interface + `PdftotextDecryptor` (`pdftotext -upw`) + `FakeDecryptor`; a fixture encrypted PDF. Tests mock the decryptor.
2. `KotakNeoContractNoteParser`: extracted text → `ContractNoteFill[]`, with real anonymized-note fixtures (the brittle core — build it second, behind the mock).
3. `FillAggregator`: `ContractNoteFill[]` → extended `NormalizedRow[]`, incl. the long-then-short split case.
4. Wire aggregated rows into the **existing** compose screen + `ImportTradeDraftsAction`; light up data-aware timestamps + price-derived P&L.
5. Upload + password UI, security-hardened per §3.
6. Edge-case + encrypted-bytes dedup.
7. Fills→legs preview polish.

## 12. Future phases (preview, not in IMP-2)

- **Trade Book CSV fallback** (D2) — only if PDF parsing proves too
  fragile in real use.
- **Other segments** (cash, MCX, currency) — once the option path is solid.
- **Encrypted-original retention / undo-import** — if a concrete
  re-import or audit need appears.
- **Other brokers** — pluggability already proven by two parsers; add a
  third when a second broker is real.
