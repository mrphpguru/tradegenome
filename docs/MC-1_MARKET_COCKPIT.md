# MC-1 — Market Cockpit

> Canonical for the Market Cockpit (`/admin/cockpit`). One screen for the
> instruments the owner watches before deciding: live price, advance/decline
> breadth, and per-strike option PCR. Builds on KN-1 (Kotak sidecar feed) and
> KN-2 (live quote seam). Read with `docs/SA-3_MARKET_DATA.md` and
> `docs/KN-1_KOTAK_NEO_FEED.md`.

## 1. Purpose

The owner's pre-trade watch set in one place: **Nifty, Bank Nifty, Natural Gas,
Crude, Dollar Index, USD-INR** — each with price, and (where it applies)
advance/decline breadth and PCR. Derive-on-read; nothing stored (consistent with
the live-quote seam — quotes are never persisted).

## 2. Locked spec (owner decisions, 2026-06-09)

- **As of MD-2 ④, the cockpit's option analytics (PCR, max pain, expected range,
  buildup, support/resistance) come from the latest stored chain capture, not a live
  re-quote.** See `docs/MD-2_OPTION_CHAIN_WAREHOUSE.md`. The PCR definition below
  still holds (computed over stored strikes).

- **PCR = two values** per underlying (owner correction 2026-06-10 — *not* three
  directional bands):
  - `PCR ATM`  = `PE_OI(ATM) ÷ CE_OI(ATM)` — the single ATM strike.
  - `PCR ±5`   = `Σ PE_OI(ATM−5..ATM+5) ÷ Σ CE_OI(ATM−5..ATM+5)` — ONE ratio over the
    whole 11-strike window (5 below + ATM + 5 above), total put OI ÷ total call OI.
  - ATM = strike nearest the front-future LTP. Null when call OI is 0 (render "—").
  - The window's `ΣPE_OI` / `ΣCE_OI` totals are surfaced beside the ratio.
- **Brent → MCX WTI Crude** (`CRUDEOIL`). MCX quotes ₹/barrel; the card converts
  price **and** ATM strike to **USD** via the live USD-INR rate (₹8,690 ÷ 95.27 ≈
  $91.2 == WTI), so it matches the international quote. PCR ratios are unitless and
  unchanged; falls back to ₹ if USD-INR is unavailable. (TwelveData has `WTI/USD`
  spot but no clean Brent/USD spot — only ETFs — so WTI stands in for Brent.)
- **DXY + USD-INR → external feed** (not on Kotak: DXY has no Indian listing;
  USD-INR is the NSE-CDS currency segment, which we don't import). Pending.
- **New page**, not folded into the KN-2 watchlist.
- **Advance/Decline** only on the index baskets (Nifty, Bank Nifty); PCR on the
  four F&O underlyings.

## 3. Why a futures proxy for price

Kotak's REST `getQuote` **rejects index SPOT tokens** ("Please pass valid
neosymbol values") — verified live 2026-06-09. Index/commodity **futures are
quotable scrips**, so the cockpit quotes the **front-month future** as a spot
proxy. True spot LTP needs the NEO websocket (KN-3, not built). The same proxy
already backs the KN-2 watchlist index strip.

## 4. Architecture (`app/Domain/MarketData/`)

- DTOs: `CockpitInstrument` (one row), `PcrBands` (atm/upper/lower + atmStrike +
  expiry), `Breadth` (advances/declines/unchanged/quoted/total).
- `PcrCalculator` — resolves nearest non-expired option expiry, finds ATM nearest
  the reference price, batch-quotes CE+PE legs ATM−5..ATM+5 via `MarketQuoteProvider`,
  folds `oi` into cumulative band ratios. Reads OI only.
- `IndexBreadthService` — advance/decline for an index basket. Constituents live
  in a versioned repo file (`app/Domain/MarketData/Data/index_constituents.json`,
  refresh on rebalance); resolves each to its `<name>-EQ` cash row, batch-quotes,
  counts up/down/flat. `Breadth` separates `total` (listed) from `quoted` so partial
  coverage renders honestly.
- `TwelveDataQuoteProvider implements ExternalQuoteProvider` — USD-INR + DXY from
  TwelveData (`/quote`, batched, cached 300s to protect the free-tier credit budget:
  ~8 req/min, 800/day). **TwelveData's free catalog has no real DXY** (only the
  UUP/UDN ETFs, wrong scale), so `DXY` is a pseudo-symbol **synthesized from its six
  official ICE component pairs** (EUR/USD, USD/JPY, GBP/USD, USD/CAD, USD/SEK,
  USD/CHF) via the published geometric formula `50.14348112 × Π(pair^weight)`;
  change derived from each pair's `previous_close`. All underlyings ride one batch
  call. No `TWELVEDATA_API_KEY` → empty (rows show a "set the key" note).
- `MarketCockpitAssembler` — config-driven tracked set; resolves front futures,
  one batch quote for prices, layers PCR + breadth per underlying, and pulls FX from
  the external provider.
- Surface: `App\Livewire\Market\MarketCockpit` → `livewire.market.market-cockpit`,
  route `/admin/cockpit` (name `cockpit`), sidebar "Cockpit". Polls 30s (heavier
  than the watchlist's 10s — PCR/breadth are multi-leg batch quotes).

## 5. Status

- **Slice 1 — page + prices: SHIPPED & verified live 2026-06-09.** Nifty 23,347,
  Bank Nifty 55,442, Natural Gas 301.40, Crude(WTI) 8,434 via front futures.
- **Slice 2 — PCR cumulative bands: SHIPPED & verified live.** e.g. Bank Nifty
  ATM 0.71 / +5 0.63 / −5 0.85.
- **Slice 3 — advance/decline: SHIPPED & verified live 2026-06-10.** Nifty 31↑/17↓
  (48/50 quoted — TATAMOTORS/LTIM not in the imported master), Bank Nifty 11↑/1↓
  (12/12). Constituents in the versioned JSON.
- **Slice 4 — DXY + USD-INR via TwelveData: SHIPPED & verified live 2026-06-10.**
  USD-INR 95.28, Dollar Index 99.87 (synthesized — see §4). Key is in `.env`
  (gitignored). Degrades to a "set TWELVEDATA_API_KEY" note if the key is absent.

Tests: `tests/Feature/Domain/MarketData/` — `PcrCalculatorTest`,
`IndexBreadthServiceTest`, `TwelveDataQuoteProviderTest` (16 in the group, green).

## 6. MCX expiry parser — FIXED 2026-06-10

`KotakScripMasterImporter::expiry()` had mis-dated **MCX** contracts by +10 years
(`NATURALGAS25JUN26FUT` → 2036-06-25). Root cause confirmed against raw scrip
rows: NSE/BSE carry the date in `pScripRefKey` (regex path, correct) and use the
NEST 1980 epoch; **MCX leaves `pScripRefKey` empty and stores a standard 1970 Unix
epoch** (23:59:59 UTC on expiry day), so the NEST `+315532800` offset over-shot by
a decade. Fix: the epoch fallback is now segment-aware — MCX (`pExchSeg` starts
`mcx`) is read as plain Unix UTC; other segments keep the NEST offset. Cross-checked
UTC date == symbol `DDMMMYY` across the whole MCX universe; `mcx_fo` re-synced.
Guarded by `KotakScripMasterImporterTest::test_mcx_expiry_uses_unix_epoch_not_the_nest_offset`.
