# INDEX — every doc, grouped by status

**Last checked:** 16 Dec 2026. Each doc sits in exactly one group:

| Group | Meaning |
|---|---|
| **A · Start** | Read every session |
| **B · Rules** | Binding: follow them when you build |
| **C · Sentinel** | The live Python engine: specs of what runs today |
| **D · Laravel** | Shipped product features: read before you touch that code |
| **E · Market data** | The data platform (candles, chains, brokers, feeds) |
| **F · Paused** | Designed, not built or not used. Don't restart without the owner. Reuse ideas from here |
| **G · History** | Background and records. True when written, not current |

**When you add a doc,** add its line here in the same commit. **When a doc stops being current,** move its line
(and, if it is a to-do / hand-over / scratch file, the file itself into `docs/archive/`).
Sentinel docs keep their number: the next new one is **114** (108 is a mockup only).

---

## A · Start
| Doc | What |
|---|---|
| [`../README.md`](../README.md) | What TradeGenome is, the two halves, machines, how sessions work |
| [`task.md`](task.md) | **Now:** active work, waiting on the owner, next in order |
| [`TODO.md`](TODO.md) | **The one to-do list** (dated lines, never rewritten) |
| [`PROGRESS.md`](PROGRESS.md) | Timeline and status board (live / waiting / paused / retired) |
| [`START_HERE.md`](START_HERE.md) | "I want to… → it exists here": search before building |
| [`memory/MEMORY.md`](memory/MEMORY.md) | Shared memory for every bot and AI account |

## B · Rules
| Doc | What |
|---|---|
| [`SYSTEM_CODING.md`](SYSTEM_CODING.md) | **SC-1** the rule for every line of PHP and Python; definition of done §2 |
| [`DESIGN_SYSTEM.md`](DESIGN_SYSTEM.md) | **DS-1** the rule for every screen (chapters: Sentinel docs 83 look, 90 layout) |
| [`ONE_PRODUCT_PLAN.md`](ONE_PRODUCT_PLAN.md) | Laravel = product + records; Sentinel = every engine/worker; road C1–C8 |
| [`PRODUCT_PRINCIPLE_DECISION_SPINE.md`](PRODUCT_PRINCIPLE_DECISION_SPINE.md) | FROZEN: Day → Focus → Trust → Trigger → Self |
| [`TX-1_BEAT_01_DAY.md`](TX-1_BEAT_01_DAY.md), [`TX-2_BEAT_02_FOCUS.md`](TX-2_BEAT_02_FOCUS.md) | FROZEN beats 1 and 2 of the spine |
| [`PRODUCT_VISION.md`](PRODUCT_VISION.md) | Positioning, persona, module scope |
| [`TRADEGENOME_TRADER_LIFECYCLE_ROADMAP.md`](TRADEGENOME_TRADER_LIFECYCLE_ROADMAP.md) | North-star 12-phase trader lifecycle; feed-first decision §8 |
| [`SYSTEM_ARCHITECTURE.md`](SYSTEM_ARCHITECTURE.md) | Laravel architecture, domain layout, queues/events (May; Sentinel side is in C) |
| [`CODING_STANDARDS.md`](CODING_STANDARDS.md) | Laravel patterns: DTOs, Actions, Services, Repositories, Livewire |
| [`DATABASE_DESIGN.md`](DATABASE_DESIGN.md) | Schema, indexes, FKs (every schema change = a Laravel migration) |
| [`architecture/SCHEDULER_DOCTRINE.md`](architecture/SCHEDULER_DOCTRINE.md) | How scheduled jobs are declared and watched |
| Sentinel [81](AiBot/TradeGenomeSentinel/81_STRATEGY_CREATION_AND_DELETION_RULE.md) | Strategy lifecycle: plan → experiment → live → retire / delete |
| Sentinel [101](AiBot/TradeGenomeSentinel/101_AUTO_TRADING_DEVELOPMENT_RULE.md) | Auto trading: paper → manual → DRY → One-click → Auto; automate exactly as tested |
| Sentinel [76](AiBot/TradeGenomeSentinel/76_SESSION_ANALYSIS_EVERY_STRATEGY.md) | Session analysis for every strategy |
| Sentinel [86](AiBot/TradeGenomeSentinel/86_ALERT_CARDS.md) | One Telegram card per setup |
| Sentinel [102](AiBot/TradeGenomeSentinel/102_CHART_STORY_RULE.md) | Chart story: every mark on a candle explained |
| Sentinel [90](AiBot/TradeGenomeSentinel/90_SCREEN_AND_LAYOUT_RULE.md), [83](AiBot/TradeGenomeSentinel/83_APP_DESIGN.md) | Screen/layout rule; app look |

## C · Sentinel (`AiBot/TradeGenomeSentinel/`, code `bots/tradegenome_sentinel/`)
**Platform and operations**
| Doc | What |
|---|---|
| [11](AiBot/TradeGenomeSentinel/11_LIVE_VIEWER.md) | Live market view + replay from any candle |
| [31](AiBot/TradeGenomeSentinel/31_MULTI_INSTRUMENT_ARCHITECTURE.md) | Multi-instrument architecture (add a market) |
| [46](AiBot/TradeGenomeSentinel/46_ENGINE_MAP.md) | Which structure engine drives what |
| [53](AiBot/TradeGenomeSentinel/53_HOME_PAGE.md) | Home page: one address for everything |
| [68](AiBot/TradeGenomeSentinel/68_CRYPTO_LIVE_RECORDING.md) | BTC / ETH viewers and recording (viewers paused) |
| [70](AiBot/TradeGenomeSentinel/70_LIVE_BUILD_WATCH.md), [77](AiBot/TradeGenomeSentinel/77_LIVE_CHART_HISTORY_AND_WEEKEND_CANDLES.md) | Live build watch; chart history and weekend candles |
| [71](AiBot/TradeGenomeSentinel/71_TWO_MACHINES_T40_OPTIPLEX.md) | T40 live server + workbench |
| [75](AiBot/TradeGenomeSentinel/75_GLOBAL_SESSION_CATALOG.md) | One session catalog for Sentinel and Laravel |
| [92](AiBot/TradeGenomeSentinel/92_VIEWER_MEMORY_PLAN.md), [96](AiBot/TradeGenomeSentinel/96_LIVE_COMPUTE_PLAN.md) | Viewer memory; live compute per market, bar by bar |
| [103](AiBot/TradeGenomeSentinel/103_NIFTY_LIVE_MARKET_PLAN.md) | NIFTY as a live market (steps 1–7 done 4 Dec) |
| [06](AiBot/TradeGenomeSentinel/06_ARCHIVE_INGESTION.md) | Archive ingestion into MySQL |

**Market engines and chart**
| Doc | What |
|---|---|
| [28](AiBot/TradeGenomeSentinel/28_FVG_OB_ZONES_ZONE_0_1_SPEC.md) | FVG / OB zones `zone-0.1` |
| [32](AiBot/TradeGenomeSentinel/32_TRADER_DECISION_VIEW.md), [37](AiBot/TradeGenomeSentinel/37_PAGE_LAYOUT.md) | Trader decision view; page layout |
| [39](AiBot/TradeGenomeSentinel/39_STRUCT_0_2_CHOCH_SPEC.md), [40](AiBot/TradeGenomeSentinel/40_STRUCT_0_3_PROTECTED_SWINGS_SPEC.md) | Structure: CHoCH, protected swings |
| [69](AiBot/TradeGenomeSentinel/69_FIXED_TIMEFRAME_EMA.md), [72](AiBot/TradeGenomeSentinel/72_MTF_BIAS_DAILY_AND_TRADER_VIEW.md) | Fixed-timeframe EMA; multi-timeframe bias |
| [73](AiBot/TradeGenomeSentinel/73_PHONE_COMMAND_BAR_AND_TRADE_DECK.md) | Phone command bar, session clocks, trade deck |
| [89](AiBot/TradeGenomeSentinel/89_TRADE_STORY.md) | Trade Story view |
| [62](AiBot/TradeGenomeSentinel/62_NEWS_RISK.md) | News Risk Engine (live) |

**Strategies**
| Doc | What |
|---|---|
| [48](AiBot/TradeGenomeSentinel/48_STRATEGY_LIBRARY.md), [49](AiBot/TradeGenomeSentinel/49_STRATEGY_TRACKING.md) | Strategy library; tracking page `/strategies` (periods §9) |
| [`strategy_library/`](AiBot/TradeGenomeSentinel/strategy_library/) | Every strategy's versions, research and `LEARNINGS.md` |
| [`strategy_library/GRADE_STUDY_2026-12-14.md`](AiBot/TradeGenomeSentinel/strategy_library/GRADE_STUDY_2026-12-14.md) | Grade study of every live strategy × market (thumb rule, doc 106 §6) |
| [47](AiBot/TradeGenomeSentinel/47_EMA5_SNAPBACK_SPEC.md), [78](AiBot/TradeGenomeSentinel/78_EMA5_SILVER.md), [85](AiBot/TradeGenomeSentinel/85_EMA5_CRUDE.md) | EMA5 snap-back: gold, silver, crude (live) |
| [50](AiBot/TradeGenomeSentinel/50_EMA_BUY_15M.md) | EMA buy 15M, gold (live) |
| [67](AiBot/TradeGenomeSentinel/67_EMA200_TRENDLINE_F1.md) | EMA200 trendline F1, gold (live) |
| [58](AiBot/TradeGenomeSentinel/58_NATGAS_FVG_AFTER_CHOCH_PAPER_SPEC.md), [59](AiBot/TradeGenomeSentinel/59_NIGHT_SESSION_FVG_PAPER_SPEC.md) | FVG after CHoCH (live); night-session variant |
| [104](AiBot/TradeGenomeSentinel/104_RSI_5232_NIFTY.md) | RSI 52/32 NIFTY options (paper from 7 Dec) |
| [112](AiBot/TradeGenomeSentinel/112_ASIA_SWEEP_FVG.md) | Asia sweep FVG 5M, gold (paper from 11 Dec; 13–17 NY box sweep → 5M shift + FVG limit; not automated) |
| [113](AiBot/TradeGenomeSentinel/113_BACKTEST_QUEUE.md) | Backtest queue: request → rules (strategies/lab) → test bench (fees, 1,000 same-risk random runs, sealed last 2 months, 2nd market) → tested-only / testing public pages (contract v9) + nightly queue note to the owner (BUILT 13 Dec) |
| [107](AiBot/TradeGenomeSentinel/107_NEWS_BRACKET.md) | News bracket, gold + silver around Fed / CPI / jobs (paper from 10 Dec; not automatable in 1.0; what every trade records §4) |
| [109](AiBot/TradeGenomeSentinel/109_LATE_ENTRY_PLAN.md) | Take a missed setup late: what "still live" means per strategy, the hand path today (enter + Place SL with PIN), "↻ Take it late" / reply "take" (LIVE 10 Dec 20:17 IST; D1–D4 answered) |
| [110](AiBot/TradeGenomeSentinel/110_STRATEGY_FACTORY_PLAN.md) | Strategy factory: 100+ strategies still fast — live result contract (from doc 96 §7.1), one shared strategy runner, numbers on trade close, backtest queue, public results site, auto archive; the speed rule (PLAN, owner yes 10 Dec; step 1 built 10 Dec: job strategy-stats) |
| [111](AiBot/TradeGenomeSentinel/111_STRATEGY_TRUTH_LAB_PLAN.md) | Strategy Truth Lab: public, education-only tests of popular strategies (claim vs test, verdict, replay, paper, leaderboard, request + vote); no recommendations, no signals, no paid alerts (owner 11 Dec; LIVE at https://thetradegenome.com since 13 Dec, §10) |
| [106](AiBot/TradeGenomeSentinel/106_BIAS_RECORD.md) | RULE: the bias record — every market's label runs + every strategy setup's bias (9 Dec) |
| [105](AiBot/TradeGenomeSentinel/105_ASIA_BOX_BREAKOUT.md) | Asia box breakout, gold (paper from 9 Dec; auto trade with its own 16:00 London time exit) |
| [55](AiBot/TradeGenomeSentinel/55_NATGAS_REPORT_AND_LEVEL_RULES_SPEC.md), [56](AiBot/TradeGenomeSentinel/56_NATGAS_FIRST_CHOCH_SPEC.md), [57](AiBot/TradeGenomeSentinel/57_NATGAS_FIRST_CHOCH_TRAILING_SPEC.md) | Earlier natgas rule specs (frozen; 58 is the live one) |
| [74](AiBot/TradeGenomeSentinel/74_SBR_SWEEP_BREAK_RETEST_SPEC.md), [80](AiBot/TradeGenomeSentinel/80_SWEEP_SHIFT_STRATEGY_PLAN.md), [100](AiBot/TradeGenomeSentinel/100_TREND_RIDER_PLAN.md) | Plans that were tested and dropped (record only) |

**Trading actions, alerts, account, coach, auto trade**
| Doc | What |
|---|---|
| [34](AiBot/TradeGenomeSentinel/34_ALERTS.md) | Alerts: setups, price, zones, open trades, health |
| [60](AiBot/TradeGenomeSentinel/60_TRADE_DECISIONS.md) | Took / Left decisions on Telegram |
| [61](AiBot/TradeGenomeSentinel/61_PLACE_SL.md), [63](AiBot/TradeGenomeSentinel/63_CLOSE_FROM_TELEGRAM.md), [64](AiBot/TradeGenomeSentinel/64_TRAILING_SL.md) | Place SL, close from Telegram, trailing SL (PIN) |
| [33](AiBot/TradeGenomeSentinel/33_JOURNAL_TRADE_REVIEW.md), [66](AiBot/TradeGenomeSentinel/66_TRADE_SETUP_TAG.md) | Journal trades in Sentinel; setup + wallet tag |
| [36](AiBot/TradeGenomeSentinel/36_COINDCX_ACCOUNT_SYNC.md), [38](AiBot/TradeGenomeSentinel/38_COINDCX_LOTS.md), [65](AiBot/TradeGenomeSentinel/65_TWO_WALLETS.md) | CoinDCX account sync, lots, two wallets |
| [79](AiBot/TradeGenomeSentinel/79_TRADING_VIEW_DECISION_COACH_PLAN.md), [82](AiBot/TradeGenomeSentinel/82_DECISION_COACH_C1_PLAN.md) | Decision coach (sizing, brakes) |
| [97](AiBot/TradeGenomeSentinel/97_ASK_BOT.md) | Lens bot |
| [98](AiBot/TradeGenomeSentinel/98_AUTO_TRADE_CONTROL_PANEL.md), [99](AiBot/TradeGenomeSentinel/99_AUTO_TRADE_EXECUTION.md) | Auto trade: control panel; execution (titles say "design", both are built) |

**Sentinel history (Oct 2026: data gate, Phase 1 observer, P4/P6 engine since removed)**
[00 master plan](AiBot/TradeGenomeSentinel/00_MASTER_PLAN.md) ·
[00 stage-0 audit](AiBot/TradeGenomeSentinel/00_STAGE0_ARCHITECTURE_AUDIT.md) ·
[01 definitions](AiBot/TradeGenomeSentinel/01_DEFINITIONS.md) (+ `01_DEFINITIONS_LQ_0_2` … `0_5`) ·
02 data-quality gate (`02_*`, `02_1`–`02_3`) · [03 storage](AiBot/TradeGenomeSentinel/03_STORAGE_PROPOSAL.md) ·
[04 order book](AiBot/TradeGenomeSentinel/04_D7_ORDERBOOK_FINDINGS.md) · 05, 07–10 observer and replay reviews ·
12–27 opportunity engine, modules, P6 simulator, gates and decisions (code removed 21 Nov, TODO G6) ·
[29](AiBot/TradeGenomeSentinel/29_PHASE1_CLOSURE_RECONCILIATION.md), [30](AiBot/TradeGenomeSentinel/30_PHASE2B_IMPLEMENTATION_READINESS.md) ·
[overnight report](AiBot/TradeGenomeSentinel/OVERNIGHT_COMPLETION_REPORT.md).

## D · Laravel (shipped features)
| Doc | What · read before touching |
|---|---|
| [`ACC-1_ACCOUNT_LEDGER.md`](ACC-1_ACCOUNT_LEDGER.md) | Account ledger · `app/Domain/Account/`, `/admin/account` |
| [`ANALYTICS_FOUNDATION.md`](ANALYTICS_FOUNDATION.md) | AN-1 analytics · any metric, query or report |
| [`INSIGHT_LAYER.md`](INSIGHT_LAYER.md) | AN-2 insight cards · any card or builder |
| [`WORKFLOW_INSTRUMENTATION.md`](WORKFLOW_INSTRUMENTATION.md) | `workflow_events` · what is tracked |
| [`SEED_LAYER.md`](SEED_LAYER.md), [`CANONICAL_SCENARIOS.md`](CANONICAL_SCENARIOS.md) | SD-1 seeds and scenarios · fixtures, verifier |
| [`IMP-1_BROKER_IMPORT.md`](IMP-1_BROKER_IMPORT.md) | Broker import + dedup · `app/Domain/BrokerImport/` (env-vs-provenance rule §15) |
| [`CAL-1A_PORTFOLIO_CALENDAR.md`](CAL-1A_PORTFOLIO_CALENDAR.md) | Calendar · `app/Livewire/Calendar/` |
| [`REF-1A_REPLAY_REFLECTION_WORKSPACE.md`](REF-1A_REPLAY_REFLECTION_WORKSPACE.md) | Replay & reflection workspace |
| [`DL-1_TODAY_COCKPIT.md`](DL-1_TODAY_COCKPIT.md) | Today cockpit · `app/Domain/Preparation/`, `/admin/today` |
| [`REPLAY_FOUNDATION.md`](REPLAY_FOUNDATION.md) | Market time as a first-class concept (slice 1) |
| [`LEGACY_CUTOVER.md`](LEGACY_CUTOVER.md) | Phase 5 (5a done, rest paused) · `app/Domain/Migration/`, legacy `trades` |
| [`architecture/`](architecture/) | Chart architecture / library / spec, market context, PD-1 trader decision workspace |
| [`market/MARKET_PAGE_SPEC.md`](market/MARKET_PAGE_SPEC.md) | Frozen section contract for `/admin/markets/{symbol}` (+ `market/LATER_IMPROVEMENTS.md`) |
| [`MARKETS_INSTRUMENT_COCKPIT.md`](MARKETS_INSTRUMENT_COCKPIT.md), [`MK-1_WIREFRAMES.md`](MK-1_WIREFRAMES.md) | Instrument cockpit (MVP slice 1 shipped 16 Jun) |

## E · Market data and brokers
| Doc | What |
|---|---|
| [`api-work/`](api-work/README.md) | **Operational source of truth** for candles and sync: start with `README`, `02_CURRENT_STATE`, `18_THREE_SOURCES_ONE_TRUTH`; onboarding UI `MARKET_ONBOARD_PAGE` |
| [`marketdataarchitecture.md`](marketdataarchitecture.md) | North-star for market data / backtests (Reconciliation Note binding) |
| [`MD-2_OPTION_CHAIN_WAREHOUSE.md`](MD-2_OPTION_CHAIN_WAREHOUSE.md) | Option chains + bhavcopy |
| [`MD-3_OI_MIGRATION.md`](MD-3_OI_MIGRATION.md) | OI migration analysis |
| [`option-chain-int-analyst/`](option-chain-int-analyst/) | Multi-expiry capture, capture config, OIA backlog, WebSocket spike |
| [`KN-1_KOTAK_NEO_FEED.md`](KN-1_KOTAK_NEO_FEED.md) | Kotak Neo sidecar (primary NSE broker) · `sidecar/` |
| [`SA-1_SMARTAPI_CONNECTION.md`](SA-1_SMARTAPI_CONNECTION.md), [`SA-2`](SA-2_EXECUTION_SYNC.md), [`SA-3`](SA-3_MARKET_DATA.md) | SmartAPI connection, execution sync, market data |
| [`fyers/login.md`](fyers/login.md) | Fyers login |
| [`kotackneowork.md`](kotackneowork.md) | Broker-integration working doc (P1–P3 shipped) |
| [`MSC-0_CAPTURE_SUPERVISION_RUNBOOK.md`](MSC-0_CAPTURE_SUPERVISION_RUNBOOK.md), [`MSC-0_WORK_PACKAGE.md`](MSC-0_WORK_PACKAGE.md) | Capture supervision |
| `DATASET_*.md` | Dataset Explorer design + Phase 5 candle storage (shipped 13 Jun) |
| [`audit/`](audit/) | Product audit (21 Jul), warehouse audit (27 Jul), domain-model review (28 Jul) |

## F · Paused (designed, not built or not used)
| Doc / folder | What |
|---|---|
| [`strategy-lab/`](strategy-lab/README.md), [`strategy-compiler/`](strategy-compiler/), [`strategy-builder/`](strategy-builder/) | Laravel Strategy Lab, Compiler (sprint stories SC-ENG-001…020), Builder, FT-1. Tables exist, unused: Sentinel replaced them |
| [`strategy-builder/SB-3_FIRST_SLICE_TEST_QUEUE.md`](strategy-builder/SB-3_FIRST_SLICE_TEST_QUEUE.md) | **Approved + Laravel side built 13 Dec:** first live slice of SB-1/SB-2: rule blocks in Laravel, Gemini drafts → owner approval (mockup 114) → Sentinel evaluates. Read before any block / rule-draft work |
| [`strategy-builder/SB-4_STRATEGY_FACTORY_PLAN.md`](strategy-builder/SB-4_STRATEGY_FACTORY_PLAN.md) | **PLAN 18 Dec 2026 (waits for the owner):** any video → reading set (SB-1 graphs) → one engine (feature store + incremental evaluator) → verdict, paper, live; Signal / Level registry; strategy genome. Read before planning builder / factory work |
| [`AiBot/TradeGenomeSentinel/mockups/119_multi_leg_builder_mockup.html`](AiBot/TradeGenomeSentinel/mockups/119_multi_leg_builder_mockup.html) | **MOCKUP 20 Dec 2026 (waits for the owner):** multi-leg builder: "What you trade" legs in the one builder, Opstra-style cockpit (chain pop-up B / S, templates, payoff + sliders, Greeks est., replay a day, test, paper), every picker from a library (SC-1 R19). Plan: Claude Doc "Multi-leg strategy builder plan" https://claude.ai/artifact/5eATVibDt6GNAVDdPV7EDw |
| [`AiBot/TradeGenomeSentinel/mockups/121_mcx_trade_story_mockup.html`](AiBot/TradeGenomeSentinel/mockups/121_mcx_trade_story_mockup.html) | **MOCKUP 23 Dec 2026 (waits for the owner):** Story of one MCX trade without a chart viewer: Laravel page drawn from a story the builder job prepares; front-month future candles with only steps ①②③, money minute by minute, plain-words steps + why; a roll is said in words, never marked |
| [`AiBot/TradeGenomeSentinel/mockups/122_v2/index.html`](AiBot/TradeGenomeSentinel/mockups/122_v2/index.html) | **MOCKUP v2 23 Dec 2026 (waits for the owner):** v1 (122_guided_builder_mockup.html) REJECTED by the owner ("very bad and unprofessional … check what we have"); v2 = the real builder page with one step at a time (six-step row, one card per screen, crypto How much step), screenshots side by side with today. Mistake to avoid: a mockup in its own invented style; start from the live page and its components. v1 was: the builder asks one question per screen for every market (progress bar, recommended answer, story grows on top, Back keeps answers, "Show me everything" opens the full page); crypto path clickable (wallet, risk, leverage with liquidation), NSE + MCX question lists. Crypto plan: https://claude.ai/artifact/79zVddmHsZKVeTvUdybKMr |
| [`AiBot/TradeGenomeSentinel/mockups/123_rule_drafts_list_mockup.html`](AiBot/TradeGenomeSentinel/mockups/123_rule_drafts_list_mockup.html) | **MOCKUP 26 Dec 2026 (owner "Build it as shown"; built the same day):** Ideas and rule drafts as a list first: status tabs with counts, search, market, sort, one row per draft (stage, backtest, next step); a tap opens the draft on its own screen |
| [`AiBot/TradeGenomeSentinel/mockups/124_archive_delete_strategy_mockup.html`](AiBot/TradeGenomeSentinel/mockups/124_archive_delete_strategy_mockup.html) | **MOCKUP 26 Dec 2026 (owner "Build it as shown"; built the same day):** archive, restore and delete any strategy from the Ideas and rule drafts list |
| [`AiBot/TradeGenomeSentinel/mockups/125_strategy_details/index.html`](AiBot/TradeGenomeSentinel/mockups/125_strategy_details/index.html) | **BUILT, live 26 Dec 2026:** the strategy details page tidied, today beside new (phone, laptop, dark) |
| [`AiBot/TradeGenomeSentinel/mockups/126_leg_exits/index.html`](AiBot/TradeGenomeSentinel/mockups/126_leg_exits/index.html) | **BUILT 26 Dec 2026:** builder step 4 with a stop, target, trail, closing time and re-entry for each leg (NSE + MCX) |
| `AiBot/TradeGenomeSentinel/mockups/127_waiting_and_list/` | **BUILT 26 Dec 2026 (owner "Great implement it"):** backtest waiting screen (our logo's eye on a DNA strand, one step per real trade, opens into the profit line) and a shorter Ideas and rule drafts list (latest work first, no buttons in rows, profit line, Select) |
| `AiBot/TradeGenomeSentinel/mockups/128_strategy_versions/` | **BUILT 26 Dec 2026 (owner "Build it as shown"):** one strategy with all its versions: what changed, profit lines and months on the same days, which loses least, one row in the list |
| `AiBot/TradeGenomeSentinel/mockups/129_find_better_version/` | **BUILT 26 Dec 2026 (owner "Build it", 22:10 IST):** "Find a better version": what a search may change, running, report with the safe zone, or "nothing works". Added on his word: the date range of the data on every screen |
| `AiBot/TradeGenomeSentinel/mockups/130_why_it_loses/` | **MOCKUP, waits for the owner (27 Dec 2026):** "Why it loses": every trade a line of money, losses sorted by reason, one trade told with both legs, which change would really have helped. Its `data.json` (real prices) is only in the private artifact, never in git |
| `AiBot/TradeGenomeSentinel/mockups/131_multi_leg_story/` | **MOCKUP, waits for the owner (27 Dec 2026):** the Story of a multi-leg trade: NIFTY candles, each leg and the money on one clock, played candle by candle on 1 / 3 / 5 / 15 minutes (https://claude.ai/artifact/TYXmHPJHcg4FkDAtXmDnfo). Its `data.json` (option prices) is never in git |
| [`option-strategy-lab/OPTION_STRATEGY_LAB.md`](option-strategy-lab/OPTION_STRATEGY_LAB.md) | Multi-leg option strategies. **Reuse it for any option strategy** |
| `MK-1_*.md` (except cockpit/wireframes) | Market Structure Coach: archetypes, primitives v2, salience, phase-1 package |
| `MSE-1*.md`, [`OE-1`](OE-1_OPPORTUNITY_ENGINE.md), `LE-1*.md`, [`MB-1`](MB-1_MARKET_BREADTH_ENGINE.md), [`MC-1`](MC-1_MARKET_COCKPIT.md) | Market state, opportunity, liquidity, breadth engines; market cockpit |
| [`smc-engine-clasic/`](smc-engine-clasic/README.md), [`option-structure-engine/`](option-structure-engine/README.md), [`engine-platform/`](engine-platform/README.md) | Engine designs (Sentinel's engines are the live ones) |
| [`strategy-library/architecture/`](strategy-library/architecture/) | Draft library architecture (Sentinel's library, doc 48, is the live one) |
| [`IMP-2_CONTRACT_NOTE_IMPORT.md`](IMP-2_CONTRACT_NOTE_IMPORT.md) | Contract-note PDF import |
| `PILLAR_1_*.md`, [`PRODUCT_UX_DESIGN.md`](PRODUCT_UX_DESIGN.md), [`RESEARCH_WORKSPACE_DESIGN.md`](RESEARCH_WORKSPACE_DESIGN.md) | Trader workspace / learning ledger; UX and research-workspace designs |
| [`trader-os/`](trader-os/), [`candel-battel-quant-based/`](candel-battel-quant-based/vision.md) | Trader OS preview; quant vision notes |

## G · History
| Doc | What |
|---|---|
| [`archive/`](archive/README.md) | Old to-do / hand-over / scratch files, the May roadmap, old `CLAUDE.md` sections |
| [`MASTER_PRODUCT_MAP.md`](MASTER_PRODUCT_MAP.md), [`MILESTONES.md`](MILESTONES.md) | June product map and milestones (timeline continues in `PROGRESS.md`) |
| [`AiBot/`](AiBot/) (files directly in it) | Senior EMA Coach for gold (Oct), retired 21 Nov; `TRADING_RULEBOOK.md` |
| [`LOCAL_DEVELOPMENT_SETUP.md`](LOCAL_DEVELOPMENT_SETUP.md) | Laragon / Windows setup: **out of date**, the system is Ubuntu since 2 Dec |
| [`mockups/`](mockups/) | Old HTML mockup |
- `docs/AiBot/TradeGenomeSentinel/qa/` — end-to-end test recordings (7 Dec 2026: story Play, doc 102 §5).
