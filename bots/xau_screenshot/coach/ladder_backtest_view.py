"""Ladder Backtest window — runs the Ladder Backtest (the Trade Simulator's engine over every historical signal) on
the backtest cache, off the Tk thread, under the rulebook version active when ▶ Run is pressed (pinned for that
run), and shows it as an analysis dashboard: Summary (metrics, BUY vs SELL, filled position, exit reasons, data
quality, the full report under Technical details), Equity (cumulative realized point-lots and drawdown) and Trades
(a filterable, sortable explorer with each trade's lifecycle chart). Every figure is read from the run's own results
(`backtest/ladder_analysis.py`); a trade's lifecycle is the engine's own replay of it. A trade opens in the cockpit's
Trade Simulator with the same inputs, rules and configuration. Historical simulation only — no orders. Read-only:
reads the backtest cache, writes only the CSV (and its rule snapshot) the trader chooses to save."""
from __future__ import annotations

import queue
import threading
from collections.abc import Callable
from datetime import date
from decimal import Decimal
from pathlib import Path

from bots.xau_screenshot.backtest import ladder_analysis as A
from bots.xau_screenshot.backtest import ladder_story as S
from bots.xau_screenshot.backtest.history import BACKTEST_DIR
from bots.xau_screenshot.backtest.ladder import CLOSE_ALL, TRAIL, policy_title
from bots.xau_screenshot.backtest.ladder_backtest import (
    BATCH_POLICIES,
    ENDS,
    EXIT_REASONS,
    TP2_TITLES,
    LadderConfig,
    LadderResult,
    LadderTrade,
    prepare_cache,
    run_points,
)
from bots.xau_screenshot.backtest.ladder_journey import journey_report
from bots.xau_screenshot.backtest.ladder_journey import report_text as journey_text
from bots.xau_screenshot.backtest.ladder_report import (
    NOT_COMPARABLE,
    SnapshotConflict,
    report_text,
    snapshot_path,
    write_trades_csv,
    write_version_snapshot,
)
from bots.xau_screenshot.rulebook import Active, current

INK, MUTED, NEGATIVE, POSITIVE, BG, ACCENT, CARD = ("#1f2a36", "#5f6b76", "#c0392b", "#1b8a3a", "#f7f9fb", "#0b5394",
                                                     "#ffffff")
SIM_NOTE = ("HISTORICAL SIMULATION — not live execution and not brokerage P&L. Results are gross point-lots (price "
            "points × lots); no USDT/INR conversion is claimed.")
COLUMNS = (("signal", "Signal closed", 118), ("side", "Side", 42), ("entry", "Entry 1", 66), ("stop", "Stop", 66),
           ("outcome", "Outcome", 210), ("exit", "Exit", 92), ("filled", "Filled", 46),
           ("realized", "Realized", 74), ("unrealized", "Unrealized", 74), ("rules", "Rules", 120))
SORTABLE = {"signal": "date", "side": "side", "outcome": "reason", "filled": "filled", "realized": "realized"}
CHART_W, CHART_H = 1000, 300
EQUITY_W, EQUITY_H = 1000, 430
LEVEL_COLOURS = {"entry": "#5d6d7e", "stop": NEGATIVE, "reference": ACCENT, "milestone": POSITIVE}
MARKER_COLOURS = {"fill": ACCENT, "book": POSITIVE, "cancel": "#8a949c", "proposed": "#e67e22", "stop_move": NEGATIVE,
                  "stop_keep": "#7d3c98", "stop": NEGATIVE, "gap": "#7b241c", "close_all": POSITIVE,
                  "ema_exit": "#7d3c98", "trail_on": POSITIVE}


def trade_values(t: LadderTrade) -> tuple:
    f = t.final
    return (f"{t.input.signal.closes_at:%Y-%m-%d %H:%M}", t.side, f"{t.input.entry_price:.2f}",
            f"{f.stop_plan.selected:.2f}", A.outcome_label(t),
            f"{t.exit_at:%m-%d %H:%M}" if t.exit_at else "—", str(f.filled_qty), A.pl(f.realized),
            A.pl(f.unrealized) if t.end != "closed" else "", f"{t.rules.hash[:12]}")


# --- charts (pure drawing on a Tk canvas; every value comes from ladder_analysis) -----------------------------------------


def _scale(lo: Decimal, hi: Decimal, top: float, bottom: float):
    span = float(hi - lo) or 1.0
    return lambda p: bottom - (float(p - lo) / span) * (bottom - top)


def draw_lifecycle(canvas, lc: A.Lifecycle, width: int = CHART_W, height: int = CHART_H, view: str = "15m") -> None:
    """15-minute candles + EMA5 (view "15m") or the verified 1-minute bars the engine replayed (view "1m"),
    calculated levels (dashed), the active stop over time (solid step line) and every executed engine event (markers).
    The signal candle is outlined; bars after the trade's end are shaded."""
    canvas.delete("all")
    minute = view == "1m"
    bars = lc.minutes if minute else lc.candles
    step = A.MINUTE if minute else A.BAR
    if not bars:
        canvas.create_text(width / 2, height / 2, text="No bars to show.", fill=MUTED, tags=("empty",))
        return
    prices = [c.high for c in bars] + [c.low for c in bars] + [lv.price for lv in lc.levels] + \
             [m.price for m in lc.markers if m.price is not None] + [s.level for s in lc.stops]
    lo, hi = min(prices), max(prices)
    pad = (hi - lo) * Decimal("0.05") or Decimal("1")
    left, right, top, bottom = 8, width - 230, 22, height - 22
    y = _scale(lo - pad, hi + pad, top, bottom)
    slot = (right - left) / len(bars)
    first = bars[0].opened_at

    def x(at):
        if at < first:
            return left
        return left + A.time_index(bars, at, step) * slot

    xi = lambda i: left + (i + 0.5) * slot  # noqa: E731
    end_x = x(lc.end_at)
    canvas.create_rectangle(end_x, top, right, bottom, fill="#eef1f4", outline="", tags=("after_end",))
    for i, c in enumerate(bars):
        colour = POSITIVE if c.close >= c.open else NEGATIVE
        cx = xi(i)
        canvas.create_line(cx, y(c.high), cx, y(c.low), fill=colour, tags=("wick",))
        canvas.create_rectangle(cx - slot * 0.32, y(max(c.open, c.close)), cx + slot * 0.32,
                                y(min(c.open, c.close)) + 1, fill=colour, outline=colour, tags=("candle",))
        if not minute and c.opened_at == lc.signal_open:
            canvas.create_rectangle(cx - slot * 0.5, top, cx + slot * 0.5, bottom, outline="#e67e22", dash=(3, 2),
                                    tags=("signal",))
    if not minute:
        ema = [(xi(i), y(lc.ema[c.opened_at])) for i, c in enumerate(bars) if lc.ema.get(c.opened_at) is not None]
        if len(ema) > 1:
            canvas.create_line(*[v for p in ema for v in p], fill="#d4ac0d", width=1.5, tags=("ema",))
    label_y = A.spread_labels([y(lv.price) for lv in lc.levels], 10, top, bottom)
    for lv, ly in zip(lc.levels, label_y):  # calculated levels: dashed, labelled at the right (spread apart)
        yy = y(lv.price)
        colour = LEVEL_COLOURS[lv.kind]
        canvas.create_line(x(lv.start), yy, right, yy, fill=colour, dash=(4, 3), tags=("level", f"level:{lv.kind}"))
        canvas.create_line(right, yy, right + 6, ly, fill=colour, tags=("leader",))
        canvas.create_text(right + 8, ly, text=lv.name, anchor="w", fill=colour, font=("Segoe UI", 7),
                           tags=("level_label",))
    for st in lc.stops:  # the active stop: engine state, solid
        canvas.create_line(x(st.start), y(st.level), max(x(st.end), x(st.start) + 2), y(st.level), fill=NEGATIVE,
                           width=2, tags=("active_stop",))
    for m in lc.markers:  # executed events: solid markers
        mx, my, colour = x(m.at) + (slot * 0.5 if minute else 0), y(m.price), MARKER_COLOURS.get(m.kind, INK)
        if m.kind in ("cancel", "proposed"):
            canvas.create_oval(mx - 4, my - 4, mx + 4, my + 4, outline=colour, width=2, tags=("marker", m.kind))
        elif m.kind in ("stop", "gap", "close_all", "ema_exit"):
            canvas.create_line(mx - 5, my - 5, mx + 5, my + 5, fill=colour, width=2, tags=("marker", m.kind))
            canvas.create_line(mx - 5, my + 5, mx + 5, my - 5, fill=colour, width=2, tags=("marker", m.kind))
        else:
            canvas.create_polygon(mx, my - 6, mx - 5, my + 4, mx + 5, my + 4, fill=colour, outline="white",
                                  tags=("marker", m.kind))
    canvas.create_text(left, 4, anchor="nw", fill=MUTED, font=("Segoe UI", 8), tags=("legend",),
                       text="▲ fills & bookings · ✕ exit · ○ proposed stop / cancelled entry · solid red = active stop "
                            "(engine state) · dashed = levels calculated by the rules · shaded = after the trade ended")
    unit = "1-minute bars the engine replayed" if minute else "15-minute candles"
    canvas.create_text(left, height - 4, anchor="sw", fill=MUTED, font=("Segoe UI", 7), tags=("axis",),
                       text=f"{unit}: {bars[0].opened_at:%Y-%m-%d %H:%M} … {bars[-1].opened_at:%Y-%m-%d %H:%M} · "
                            f"{lo:.2f}–{hi:.2f}")


def draw_equity(canvas, eq: A.Equity, width: int = EQUITY_W, height: int = EQUITY_H) -> None:
    """Cumulative realized point-lots of closed trades in exit order (top) and drawdown from the running peak
    (bottom). Trades that are not closed are not on the curve."""
    canvas.delete("all")
    if not eq.points:
        canvas.create_text(width / 2, height / 2, text="No closed trades.", fill=MUTED, tags=("empty",))
        return
    left, right = 60, width - 12
    split = int(height * 0.62)
    cums = [p.cumulative for p in eq.points]
    lo, hi = min(min(cums), Decimal(0)), max(max(cums), Decimal(0))
    y = _scale(lo, hi, 16, split - 10)
    n = len(eq.points)
    x = lambda i: left + (right - left) * (i / max(1, n - 1))  # noqa: E731
    canvas.create_line(left, y(Decimal(0)), right, y(Decimal(0)), fill="#b0b8c0", dash=(2, 2), tags=("zero",))
    canvas.create_line(*[v for i, p in enumerate(eq.points) for v in (x(i), y(p.cumulative))], fill=ACCENT,
                       width=1.5, tags=("cumulative",))
    dd_lo = min(p.drawdown for p in eq.points) or Decimal(-1)
    yd = _scale(dd_lo, Decimal(0), split + 12, height - 18)
    canvas.create_polygon(left, yd(Decimal(0)),
                          *[v for i, p in enumerate(eq.points) for v in (x(i), yd(p.drawdown))],
                          right, yd(Decimal(0)), fill="#f5b7b1", outline=NEGATIVE, tags=("drawdown",))
    canvas.create_text(4, 16, anchor="nw", fill=MUTED, font=("Segoe UI", 7), text=f"{hi:+.2f}")
    canvas.create_text(4, split - 10, anchor="sw", fill=MUTED, font=("Segoe UI", 7), text=f"{lo:+.2f}")
    canvas.create_text(4, height - 18, anchor="sw", fill=MUTED, font=("Segoe UI", 7), text=f"{dd_lo:+.2f}")
    canvas.create_text(left, 2, anchor="nw", fill=INK, font=("Segoe UI", 8, "bold"),
                       text=f"Cumulative realized point-lots ({eq.side}, closed trades in exit order)", tags=("title",))
    canvas.create_text(left, split, anchor="nw", fill=INK, font=("Segoe UI", 8, "bold"),
                       text="Drawdown from the running peak", tags=("dd_title",))
    canvas.create_text(left, height - 2, anchor="sw", fill=MUTED, font=("Segoe UI", 7), tags=("axis",),
                       text=f"{eq.points[0].at:%Y-%m-%d} … {eq.points[-1].at:%Y-%m-%d} · {n} closed trades")


# --- the window -------------------------------------------------------------------------------------------------------------


class LadderBacktestWindow:
    def __init__(self, root, cache_dir: Path = BACKTEST_DIR, ask_save: Callable[..., str] | None = None,
                 on_inspect: Callable[[LadderTrade, object], None] | None = None,
                 preparer: Callable | None = None, rules_source: Callable[[], Active] | None = None) -> None:
        import tkinter as tk
        from tkinter import filedialog, ttk

        self.tk, self.ttk, self.on_inspect = tk, ttk, on_inspect
        self.ask_save = ask_save or filedialog.asksaveasfilename
        self.preparer = preparer or (lambda progress, version: prepare_cache(cache_dir, progress, version=version))
        self.rules_source = rules_source or current
        self.data = None  # prepared once per rulebook version (validation + signal replay), reused per configuration
        self.results: dict[tuple[str, LadderConfig], LadderResult] = {}  # (rule-set hash, configuration)
        self.result: LadderResult | None = None
        self.shown: list[LadderTrade] = []  # the explorer's filtered, sorted trades (what an export writes)
        self.sort_key, self.sort_desc = "date", False
        self.lifecycle: A.Lifecycle | None = None
        self.running = False
        self._token = 0
        self._queue: queue.Queue = queue.Queue()

        top = self.top = tk.Toplevel(root)
        top.title("Ladder Backtest · canonical rulebook (price points × lots) · historical simulation, no orders")
        top.geometry("1080x860")
        top.minsize(860, 600)
        top.configure(bg=BG)
        bar = tk.Frame(top, bg=INK)
        bar.pack(fill="x")
        tk.Label(bar, text="Ladder Backtest", font=("Segoe UI", 15, "bold"), fg="white", bg=INK).pack(
            side="left", padx=14, pady=8)
        self.rules_label = tk.Label(bar, font=("Segoe UI", 10, "bold"), fg="#ffe08a", bg=INK)
        self.rules_label.pack(side="right", padx=14)
        self.rules_warning = tk.Label(top, font=("Segoe UI", 9, "bold"), fg=NEGATIVE, bg=BG, anchor="w",
                                      justify="left", wraplength=1040)
        tk.Label(top, text=SIM_NOTE + " " + NOT_COMPARABLE, font=("Segoe UI", 8, "bold"), fg="#7a4a00", bg="#fdf2e0",
                 anchor="w", justify="left", wraplength=1040, padx=8, pady=3).pack(fill="x", padx=14, pady=(6, 0))

        tools = tk.Frame(top, bg=BG)
        tools.pack(fill="x", padx=14, pady=(6, 0))
        small = {"font": ("Segoe UI", 9), "padx": 8, "pady": 2}
        tk.Label(tools, text="Stop policy:", font=("Segoe UI", 9, "bold"), fg=INK, bg=BG).pack(side="left")
        active = self.rules_source()
        rules = active.version.rules
        self.policy = tk.StringVar(value=rules.stop_policy)
        self.policy_buttons = {}
        for value in BATCH_POLICIES:
            b = tk.Radiobutton(tools, text=policy_title(value, rules) + (" (default)" if value == rules.stop_policy
                                                                           else ""), value=value,
                               variable=self.policy, indicatoron=False, selectcolor="#d6e4f0", command=self.show_cached,
                               **small)
            b.pack(side="left", padx=(4, 0))
            self.policy_buttons[value] = b
        tk.Label(tools, text="At TP2:", font=("Segoe UI", 9, "bold"), fg=INK, bg=BG).pack(side="left", padx=(12, 0))
        self.tp2 = tk.StringVar(value=rules.tp2_mode)
        self.tp2_buttons = {}
        for value in (CLOSE_ALL, TRAIL):
            b = tk.Radiobutton(tools, text=TP2_TITLES[value], value=value, variable=self.tp2, indicatoron=False,
                               selectcolor="#d6e4f0", command=self.show_cached, **small)
            b.pack(side="left", padx=(4, 0))
            self.tp2_buttons[value] = b
        tk.Button(tools, text="Close", command=self.close, **small).pack(side="right")
        self.run_button = tk.Button(tools, text="▶ Run Ladder Backtest", command=self.run, bg=ACCENT, fg="white",
                                    activebackground="#0d6efd", activeforeground="white",
                                    font=("Segoe UI", 9, "bold"), padx=10)
        self.run_button.pack(side="right", padx=4)
        prog = tk.Frame(top, bg=BG)
        prog.pack(fill="x", padx=14, pady=(4, 0))
        self.progress = ttk.Progressbar(prog, length=260, mode="determinate", maximum=100)
        self.progress.pack(side="left")
        self.status = tk.Label(prog, anchor="w", font=("Segoe UI", 9), fg=MUTED, bg=BG, text="Not run yet.")
        self.status.pack(side="left", padx=8, fill="x", expand=True)

        self.views = ttk.Notebook(top)
        self.views.pack(fill="both", expand=True, padx=14, pady=(6, 10))
        self.summary_tab = tk.Frame(self.views, bg=BG)
        self.equity_tab = tk.Frame(self.views, bg=BG)
        self.trades_tab = tk.Frame(self.views, bg=BG)
        self.views.add(self.summary_tab, text="Summary")
        self.views.add(self.equity_tab, text="Equity & drawdown")
        self.views.add(self.trades_tab, text="Trades & lifecycle")
        self.journey_tab = tk.Frame(self.views, bg=BG)
        self.views.add(self.journey_tab, text="Trade journeys")
        self.journey_text = tk.Text(self.journey_tab, font=("Consolas", 8), wrap="none", bg="white", relief="flat",
                                    padx=8, pady=6)
        jscroll = tk.Scrollbar(self.journey_tab, command=self.journey_text.yview)
        self.journey_text.configure(yscrollcommand=jscroll.set, state="disabled")
        jscroll.pack(side="right", fill="y")
        self.journey_text.pack(side="left", fill="both", expand=True)
        self._build_summary(self.summary_tab)
        self._build_equity(self.equity_tab)
        self._build_trades(self.trades_tab, rules)
        self._show_rules(active)

    # --- layout ---------------------------------------------------------------------------------------------------------

    def _table(self, parent, columns, height):
        t = self.ttk.Treeview(parent, columns=[c for c, _, _ in columns], show="headings", height=height)
        for c, title, width in columns:
            t.heading(c, text=title)
            t.column(c, width=width, anchor="w")
        return t

    def _build_summary(self, f) -> None:
        tk = self.tk
        canvas = tk.Canvas(f, bg=BG, highlightthickness=0)
        scroll = tk.Scrollbar(f, command=canvas.yview)
        body = self.summary_body = tk.Frame(canvas, bg=BG)
        body.bind("<Configure>", lambda e: canvas.configure(scrollregion=canvas.bbox("all")))
        canvas.create_window((0, 0), window=body, anchor="nw")
        canvas.configure(yscrollcommand=scroll.set)
        scroll.pack(side="right", fill="y")
        canvas.pack(side="left", fill="both", expand=True)
        canvas.bind("<Enter>", lambda e: canvas.bind_all("<MouseWheel>", lambda w: canvas.yview_scroll(
            -1 if w.delta > 0 else 1, "units")))
        canvas.bind("<Leave>", lambda e: canvas.unbind_all("<MouseWheel>"))

        self.identity = tk.Label(body, anchor="w", justify="left", font=("Segoe UI", 9), fg=MUTED, bg=BG,
                                 text="Run the Ladder Backtest to see its results.", wraplength=1000)
        self.identity.pack(fill="x", pady=(4, 2))
        cards = tk.Frame(body, bg=BG)
        cards.pack(fill="x", pady=(2, 6))
        self.cards = {}
        for key, title in (("closed", "Closed trades"), ("incomplete", "Did not close"), ("realized", "Realized"),
                           ("win_rate", "Profitable trades"), ("average", "Average closed trade"),
                           ("drawdown", "Maximum drawdown")):
            card = tk.Frame(cards, bg=CARD, highlightthickness=1, highlightbackground="#d5dbe1", padx=10, pady=6)
            card.pack(side="left", fill="x", expand=True, padx=(0, 6))
            tk.Label(card, text=title, font=("Segoe UI", 8), fg=MUTED, bg=CARD, anchor="w").pack(fill="x")
            value = tk.Label(card, text="—", font=("Segoe UI", 15, "bold"), fg=INK, bg=CARD, anchor="w")
            value.pack(fill="x")
            note = tk.Label(card, text="", font=("Segoe UI", 7), fg=MUTED, bg=CARD, anchor="w")
            note.pack(fill="x")
            self.cards[key] = (value, note)

        def heading(text):
            tk.Label(body, text=text, font=("Segoe UI", 10, "bold"), fg=INK, bg=BG).pack(anchor="w", pady=(6, 1))

        heading("What happened")
        self.story_text = tk.Label(body, anchor="w", justify="left", font=("Segoe UI", 9), fg=INK, bg=CARD, padx=10,
                                   pady=6, wraplength=1000)
        self.story_text.pack(fill="x")
        heading("BUY vs SELL")
        self.sides_table = self._table(body, (("side", "Side", 70), ("closed", "Closed", 70),
                                              ("wins", "Profitable", 80), ("rate", "Win rate", 70),
                                              ("avg", "Average", 90), ("total", "Realized", 110),
                                              ("dd", "Max drawdown", 110), ("open", "Did not close", 90)), 2)
        self.sides_table.pack(fill="x")
        heading("Trade journey (closed trades)")
        self.funnel_table = self._table(body, (("step", "What the trade did", 470), ("count", "Trades", 70),
                                               ("share", "Share", 190), ("realized", "Their final realized", 130)), 8)
        self.funnel_table.pack(fill="x")
        self.touch_table = self._table(body, (("level", "Milestone", 100), ("touched", "Touched by price", 130),
                                              ("booked", "Booked (executed)", 130),
                                              ("only", "Touched only — stop came first", 220)), 3)
        self.touch_table.pack(fill="x", pady=(4, 0))
        self.definitions = tk.Label(body, anchor="w", justify="left", font=("Segoe UI", 8), fg=MUTED, bg=BG,
                                    wraplength=1000)
        self.definitions.pack(fill="x", pady=(2, 0))
        heading("Entry ladder — how many entries filled")
        self.ladder_table = self._table(body, (("lots", "Filled lots", 80), ("entries", "Entries", 110),
                                               ("closed", "Closed", 70), ("wins", "Profitable", 80),
                                               ("rate", "Win rate", 70), ("avg", "Average", 90),
                                               ("total", "Realized", 110)), 3)
        self.ladder_table.pack(fill="x")
        heading("How trades closed")
        self.exit_table = self._table(body, (("reason", "Exit reason / end", 260), ("kind", "Kind", 80),
                                             ("count", "Trades", 60), ("share", "Share", 70),
                                             ("realized", "Realized", 110), ("unrealized", "Unrealized mark", 110)), 9)
        self.exit_table.pack(fill="x", pady=(2, 8))

        self.details_button = tk.Button(body, text="▸ Technical details (data quality, all groups, full report)",
                                        relief="flat", command=self.toggle_details, font=("Segoe UI", 9, "bold"),
                                        anchor="w")
        self.details_button.pack(fill="x")
        self.details = tk.Frame(body, bg=BG)  # collapsed by default
        self.metrics = tk.Label(self.details, anchor="w", justify="left", font=("Segoe UI", 9), fg=INK, bg=CARD,
                                padx=10, pady=6)
        self.metrics.pack(fill="x", pady=(4, 6))
        heads = (("group", "Group", 120), ("trades", "Trades", 60), ("closed", "Closed", 60), ("win", "Win rate", 70),
                 ("mean", "Avg closed", 90), ("total", "Realized (closed)", 120), ("open", "Not closed", 80),
                 ("open_pl", "Realized / unrealized (not closed)", 230))
        self.groups_table = self._table(self.details, heads, 6)
        self.groups_table.pack(fill="x", pady=(2, 8))
        tk.Label(self.details, text="Data quality", font=("Segoe UI", 9, "bold"), fg=INK, bg=BG).pack(anchor="w")
        self.quality = tk.Label(self.details, anchor="w", justify="left", font=("Consolas", 8), fg=INK, bg=CARD,
                                padx=8, pady=4, wraplength=1000)
        self.quality.pack(fill="x", pady=(2, 8))
        tk.Label(self.details, text="Full text report", font=("Segoe UI", 9, "bold"), fg=INK, bg=BG).pack(anchor="w")
        self.report = tk.Text(self.details, font=("Consolas", 9), wrap="word", bg="white", relief="flat", padx=8,
                              pady=6, height=28, width=130)
        self.report.configure(state="disabled")
        self.report.pack(fill="both", expand=True)

    def _build_equity(self, f) -> None:
        tk = self.tk
        row = tk.Frame(f, bg=BG)
        row.pack(fill="x", pady=(4, 2))
        tk.Label(row, text="Show:", font=("Segoe UI", 9, "bold"), fg=INK, bg=BG).pack(side="left")
        self.equity_side = tk.StringVar(value=A.ALL)
        for value in (A.ALL, "BUY", "SELL"):
            tk.Radiobutton(row, text=value, value=value, variable=self.equity_side, indicatoron=False,
                           selectcolor="#d6e4f0", command=self.render_equity, padx=8).pack(side="left", padx=(4, 0))
        self.equity_canvas = tk.Canvas(f, width=EQUITY_W, height=EQUITY_H, bg=CARD, highlightthickness=1,
                                       highlightbackground="#d5dbe1")
        self.equity_canvas.pack(fill="x", padx=2, pady=4)
        self.equity_stats = tk.Label(f, anchor="w", justify="left", font=("Segoe UI", 9), fg=INK, bg=BG,
                                     wraplength=1000)
        self.equity_stats.pack(fill="x")

    def _build_trades(self, f, rules) -> None:
        tk, ttk = self.tk, self.ttk
        small = {"font": ("Segoe UI", 8), "padx": 6, "pady": 1}
        row = tk.Frame(f, bg=BG)
        row.pack(fill="x", pady=(4, 2))
        self.filters = {}

        def combo(label, key, values, width):
            tk.Label(row, text=label, font=("Segoe UI", 8), fg=MUTED, bg=BG).pack(side="left", padx=(6, 2))
            c = ttk.Combobox(row, values=values, state="readonly", width=width, font=("Segoe UI", 8))
            c.set(values[0])
            c.bind("<<ComboboxSelected>>", lambda _e: self.apply_filters())
            c.pack(side="left")
            self.filters[key] = c

        combo("Side", "side", [A.ALL, "BUY", "SELL"], 5)
        combo("Outcome", "reason", [A.ALL, *EXIT_REASONS, *ENDS[1:]], 30)
        combo("Filled", "filled", [A.ALL, *(str(q) for q in A.fill_levels(rules))], 5)
        combo("P&L", "pnl", [A.ALL, "winners", "losers", "not closed"], 9)
        for label, key in (("From", "start"), ("To", "end")):
            tk.Label(row, text=label, font=("Segoe UI", 8), fg=MUTED, bg=BG).pack(side="left", padx=(6, 2))
            e = tk.Entry(row, width=10, font=("Consolas", 8))
            e.bind("<Return>", lambda _e: self.apply_filters())
            e.pack(side="left")
            self.filters[key] = e
        tk.Button(row, text="Apply", command=self.apply_filters, **small).pack(side="left", padx=4)
        self.shown_label = tk.Label(row, font=("Segoe UI", 8), fg=MUTED, bg=BG)
        self.shown_label.pack(side="left", padx=6)
        actions = tk.Frame(f, bg=BG)
        actions.pack(fill="x")
        self.inspect_button = tk.Button(actions, text="Open in Trade Simulator ▸", command=self.open_selected,
                                        state="disabled", **small)
        self.inspect_button.pack(side="left")
        self.download_button = tk.Button(actions, text="Download shown trades CSV + rule snapshot",
                                         command=self.download, state="disabled", **small)
        self.download_button.pack(side="left", padx=6)
        tk.Label(actions, text="click a heading to sort · select a trade for its lifecycle", font=("Segoe UI", 8),
                 fg=MUTED, bg=BG).pack(side="left", padx=6)
        body = tk.Frame(f, bg=BG)
        body.pack(fill="x")
        self.table = ttk.Treeview(body, columns=[c[0] for c in COLUMNS], show="headings", selectmode="browse",
                                  height=8)
        for key, title, width in COLUMNS:
            self.table.heading(key, text=title, command=(lambda k=key: self.sort_by(k)) if key in SORTABLE else "")
            self.table.column(key, width=width, anchor="w", stretch=key == "outcome")
        tscroll = tk.Scrollbar(body, command=self.table.yview)
        self.table.configure(yscrollcommand=tscroll.set)
        tscroll.pack(side="right", fill="y")
        self.table.pack(side="left", fill="x", expand=True)
        self.table.bind("<Double-1>", lambda _e: self.open_selected())
        self.table.bind("<<TreeviewSelect>>", lambda _e: self.selected_changed())
        tk.Label(actions, text="Chart:", font=("Segoe UI", 8), fg=MUTED, bg=BG).pack(side="left", padx=(12, 2))
        self.chart_view = tk.StringVar(value="15m")
        for value, label in (("15m", "15-minute"), ("1m", "1-minute (entry → exit)")):
            tk.Radiobutton(actions, text=label, value=value, variable=self.chart_view, indicatoron=False,
                           selectcolor="#d6e4f0", command=self.redraw_chart, font=("Segoe UI", 8),
                           padx=6).pack(side="left", padx=(2, 0))
        self.chart = tk.Canvas(f, width=CHART_W, height=CHART_H, bg=CARD, highlightthickness=1,
                               highlightbackground="#d5dbe1")
        self.chart.pack(fill="x", pady=(4, 2))
        self.trade_info = tk.Label(f, anchor="w", justify="left", font=("Segoe UI", 8, "bold"), fg=INK, bg=BG,
                                   wraplength=1040)
        self.trade_info.pack(fill="x")
        logf = tk.Frame(f, bg=BG)
        logf.pack(fill="both", expand=True)
        self.event_log = tk.Text(logf, height=6, font=("Consolas", 8), wrap="none", bg=CARD, relief="flat")
        lscroll = tk.Scrollbar(logf, command=self.event_log.yview)
        self.event_log.configure(yscrollcommand=lscroll.set, state="disabled")
        lscroll.pack(side="right", fill="y")
        self.event_log.pack(side="left", fill="both", expand=True)

    def _show_rules(self, active: Active, result: LadderResult | None = None) -> None:
        """The header names the rule set shown; a warning appears when it is not the active one (or the pointer is
        unusable)."""
        shown = result.version if result is not None else active.version
        self.rules_label.configure(text=f"Rules {shown.id} · {shown.hash}")
        notes = [active.warning] if active.warning else []
        if result is not None and result.version.hash != active.version.hash:
            notes.append(f"This result used rule set {result.version.id}; the active rule set is now "
                         f"{active.version.id}. Press ▶ Run to run under {active.version.id}.")
        if notes:
            self.rules_warning.configure(text="\n".join(notes))
            self.rules_warning.pack(fill="x", padx=14, pady=(4, 0), after=self.rules_label.master)
        else:
            self.rules_warning.pack_forget()

    # --- running ------------------------------------------------------------------------------------------------------

    def config(self) -> LadderConfig:
        return LadderConfig(self.policy.get(), self.tp2.get())

    def run(self, wait: bool = False) -> None:
        config = self.config()
        active = self.rules_source()
        version = active.version
        if (version.hash, config) in self.results:
            self.show(self.results[(version.hash, config)])
            return
        if self.running:
            return
        self._token += 1
        token = self._token
        self.running = True
        self.run_button.configure(state="disabled")
        self.status.configure(text=f"Running — rules {version.id} · {config.label_for(version.rules)}…", fg=MUTED)
        # the worker never holds the window (Tk objects): it gets the queue, the preparer and the prepared data
        q, preparer = self._queue, self.preparer
        data = self.data if self.data is not None and self.data.version.hash == version.hash else None

        def report(stage: str, done: int, total: int) -> None:  # called on the worker thread
            q.put(("progress", token, stage, done, total))

        def work() -> None:
            prepared = data
            try:
                if prepared is None:
                    prepared = preparer(report, version)
                result = run_points(prepared, config, report)
            except Exception as e:  # noqa: BLE001 — shown in the window, never raised into the coach
                result = e
            q.put(("done", token, result, prepared))

        if wait:
            work()
            self._drain()
            return
        threading.Thread(target=work, name="xau-ladder-backtest", daemon=True).start()
        self.top.after(100, self._poll)

    def _poll(self) -> None:
        if not self._drain():
            self.top.after(100, self._poll)

    def _drain(self) -> bool:
        while True:
            try:
                msg = self._queue.get_nowait()
            except queue.Empty:
                return False
            if msg[1] != self._token:
                continue
            if msg[0] == "progress":
                _, _, stage, done, total = msg
                self.progress.configure(value=100 * done / total if total else 0)
                self.status.configure(text=f"{stage}… {done:,} / {total:,}" if total > 1 else f"{stage}…", fg=MUTED)
                continue
            self.running = False
            self.run_button.configure(state="normal")
            result = msg[2]
            if msg[3] is not None:
                self.data = msg[3]  # prepared once per rule set, kept on the Tk thread
            if isinstance(result, Exception):
                self.progress.configure(value=0)
                self.status.configure(text=f"Ladder Backtest failed: {result}", fg=NEGATIVE)
                return True
            self.results[(result.version.hash, result.config)] = result
            self.show(result)
            return True

    def show_cached(self) -> None:
        """Switching the configuration shows that run if it exists; otherwise it waits for ▶ Run."""
        config = self.config()
        active = self.rules_source()
        key = (active.version.hash, config)
        if key in self.results:
            self.show(self.results[key])
        else:
            self.status.configure(text=f"Rules {active.version.id} · {config.label_for(active.version.rules)}: not run "
                                       "yet — press ▶ Run Ladder Backtest.", fg=MUTED)

    # --- showing a result -------------------------------------------------------------------------------------------------

    def show(self, result: LadderResult) -> None:
        self.result = result
        self.progress.configure(value=100)
        self.status.configure(text=f"Rules {result.version.id} · {result.label}: {len(result.trades):,} trades from "
                                   f"{sum(result.signals.values()):,} signals", fg=INK)
        self._show_rules(self.rules_source(), result)
        self.render_summary()
        self.render_equity()
        self.journey_text.configure(state="normal")
        self.journey_text.delete("1.0", "end")
        self.journey_text.insert("1.0", journey_text(journey_report(result)))
        self.journey_text.configure(state="disabled")
        self.apply_filters()
        self.download_button.configure(state="normal")

    def render_summary(self) -> None:
        r = self.result
        s = A.summarize(r)
        a = s.all
        st = S.story(r)
        h = st.headline
        self.identity.configure(text=(f"Historical simulation · rule set {h.rule_set} · {h.configuration} · signals "
                                      f"{h.period} · data: {h.source}"))
        values = {
            "closed": (f"{h.closed:,}", f"of {h.trades:,} simulated trades"),
            "incomplete": (f"{h.incomplete:,}", "replay ended early — not a result" if h.incomplete else "none"),
            "realized": (S.pl(h.realized), "point-lots, closed trades"),
            "win_rate": (h.win_rate, f"{h.wins:,} of {h.closed:,} ended with a profit"),
            "average": (S.pl(h.average) if h.average is not None else "n/a", "point-lots per closed trade"),
            "drawdown": (S.pl(h.max_drawdown), "point-lots, from a previous high"),
        }
        for key, (value, note) in values.items():
            label, small = self.cards[key]
            colour = INK
            if key in ("realized", "average") and h.average is not None:
                colour = POSITIVE if (h.realized if key == "realized" else h.average) > 0 else NEGATIVE
            label.configure(text=value, fg=colour)
            small.configure(text=note)
        self.story_text.configure(text="\n".join("• " + x for x in st.sentences))
        self.sides_table.delete(*self.sides_table.get_children())
        for row in st.sides:
            self.sides_table.insert("", "end", iid=f"side:{row.side}", values=(
                row.side, f"{row.closed:,}", f"{row.wins:,}", row.win_rate,
                S.pl(row.average) if row.average is not None else "n/a", S.pl(row.realized), S.pl(row.max_drawdown),
                row.incomplete))
        self.funnel_table.delete(*self.funnel_table.get_children())
        for i, step in enumerate(st.funnel):
            self.funnel_table.insert("", "end", iid=f"step:{i}", values=(
                ("      ↳ " if step.level else "") + step.label, f"{step.count:,}", step.of_base, S.pl(step.realized)))
        self.touch_table.delete(*self.touch_table.get_children())
        for level, touched, booked, only in st.touches:
            self.touch_table.insert("", "end", values=(level, f"{touched:,}", f"{booked:,}", f"{only:,}"))
        self.definitions.configure(text="\n".join(st.definitions))
        self.ladder_table.delete(*self.ladder_table.get_children())
        for row in st.ladder:
            self.ladder_table.insert("", "end", iid=f"lots:{row.lots}", values=(
                row.lots, row.entries, f"{row.closed:,}", f"{row.wins:,}", row.win_rate,
                S.pl(row.average) if row.average is not None else "n/a", S.pl(row.realized)))
        self.metrics.configure(text=(
            f"Rule set {s.rule_set} · {s.label} · historical simulation\n"
            f"Trades {a.trades:,} · closed {a.closed:,} · not closed {a.not_closed} "
            f"({', '.join(f'{e} {n}' for e, n in s.ends.items() if e != 'closed' and n) or 'none'})\n"
            f"Realized (closed trades) {A.pl(a.realized_closed)} point-lots · win rate {a.win_rate} "
            f"({a.wins}/{a.closed}) · average closed {A.pl(a.mean_closed) if a.mean_closed is not None else 'n/a'}\n"
            f"Not closed: realized before the replay ended {A.pl(a.realized_open)} · unrealized mark "
            f"{A.pl(a.unrealized_open)} (a mark, not a result) · report total realized {A.pl(a.realized_total)}"))
        self.groups_table.delete(*self.groups_table.get_children())
        for g in (s.all, *s.sides, *s.fills):
            self.groups_table.insert("", "end", iid=g.name, values=(
                g.name, g.trades, g.closed, g.win_rate,
                A.pl(g.mean_closed) if g.mean_closed is not None else "n/a", A.pl(g.realized_closed), g.not_closed,
                f"{A.pl(g.realized_open)} / {A.pl(g.unrealized_open)}" if g.not_closed else ""))
        self.exit_table.delete(*self.exit_table.get_children())
        for row in s.exits:
            if not row.closed and not row.count:
                continue  # an empty incomplete category adds nothing to the plain summary
            self.exit_table.insert("", "end", values=(
                row.label, "closed" if row.closed else "did not close", row.count,
                row.share + (" of closed" if row.closed else " of all"), A.pl(row.realized),
                "" if row.closed else A.pl(row.unrealized)))
        self.quality.configure(text="\n".join(A.data_quality(r)))
        self.report.configure(state="normal")
        self.report.delete("1.0", "end")
        self.report.insert("1.0", report_text(r))
        self.report.configure(state="disabled")  # read-only; selection and copy still work
        self.views.select(self.summary_tab)  # the Summary is the default view after a run

    def toggle_details(self) -> None:
        if self.details.winfo_manager():
            self.details.pack_forget()
            self.details_button.configure(text="▸ Technical details (data quality, all groups, full report)")
        else:
            self.details.pack(fill="both", expand=True)
            self.details_button.configure(text="▾ Technical details (data quality, all groups, full report)")

    def render_equity(self) -> None:
        if self.result is None:
            return
        eq = A.equity(self.result.trades, self.equity_side.get())
        draw_equity(self.equity_canvas, eq)
        excluded = eq.excluded
        self.equity_stats.configure(text=(
            f"{eq.side}: {len(eq.points)} closed trades · final cumulative realized {A.pl(eq.total)} point-lots · "
            f"maximum drawdown {A.pl(eq.max_drawdown)}. Not on the curve: {len(excluded)} trade(s) not closed "
            f"(realized before the replay ended {A.pl(sum((t.final.realized for t in excluded), Decimal(0)))}, "
            f"unrealized mark {A.pl(sum((t.final.unrealized for t in excluded), Decimal(0)))} — never counted as "
            "realized)."))

    # --- the explorer -------------------------------------------------------------------------------------------------------

    def current_filter(self) -> A.TradeFilter:
        def day(key):
            text = self.filters[key].get().strip()
            if not text:
                return None
            try:
                return date.fromisoformat(text)
            except ValueError:
                raise ValueError(f"{key} date must be YYYY-MM-DD") from None

        return A.TradeFilter(self.filters["side"].get(), self.filters["reason"].get(), self.filters["filled"].get(),
                             day("start"), day("end"), self.filters["pnl"].get())

    def apply_filters(self) -> None:
        if self.result is None:
            return
        try:
            f = self.current_filter()
        except ValueError as e:
            self.shown_label.configure(text=str(e), fg=NEGATIVE)
            return
        self.shown = A.sort_trades(A.filter_trades(self.result.trades, f), self.sort_key, self.sort_desc)
        self.table.delete(*self.table.get_children())
        index = {id(t): i for i, t in enumerate(self.result.trades)}
        for t in self.shown:  # iid = the trade's position in the result (stable across filters and sorting)
            self.table.insert("", "end", iid=str(index[id(t)]), values=trade_values(t))
        self.shown_label.configure(text=f"showing {len(self.shown):,} of {len(self.result.trades):,} trades · sorted by "
                                        f"{self.sort_key}{' ↓' if self.sort_desc else ' ↑'}", fg=MUTED)
        self.inspect_button.configure(state="disabled")
        self.chart.delete("all")
        self.trade_info.configure(text="")
        self._set_log([])

    def sort_by(self, column: str) -> None:
        key = SORTABLE[column]
        self.sort_desc = not self.sort_desc if key == self.sort_key else False
        self.sort_key = key
        self.apply_filters()

    def selected_trade(self) -> LadderTrade | None:
        sel = self.table.selection()
        return self.result.trades[int(sel[0])] if sel and self.result else None

    def selected_changed(self) -> None:
        trade = self.selected_trade()
        self.inspect_button.configure(state="normal" if trade is not None and self.on_inspect else "disabled")
        if trade is not None:
            self.show_lifecycle(trade)

    def show_lifecycle(self, trade: LadderTrade) -> A.Lifecycle | None:
        try:
            lc = A.lifecycle(trade, self.result.data)
        except A.LifecycleError as e:
            self.lifecycle = None
            self.chart.delete("all")
            self.trade_info.configure(text=str(e), fg=NEGATIVE)
            return None
        self.lifecycle = lc
        draw_lifecycle(self.chart, lc, view=self.chart_view.get())
        f = lc.final
        exit_text = (f"{A.outcome_label(trade)} at {trade.exit_at:%Y-%m-%d %H:%M}" if trade.exit_at
                     else f"{A.outcome_label(trade)} (no exit)")
        self.trade_info.configure(fg=INK, text=(
            f"{trade.side} · signal closed {trade.input.signal.closes_at:%Y-%m-%d %H:%M} · E1 {trade.input.entry_price} "
            f"at {trade.entry_at:%H:%M} · initial stop {f.stop_plan.selected} ({f.stop_plan.title}) · filled "
            f"{f.filled_qty} lots · {exit_text} · realized {A.pl(f.realized)}"
            + (f" · unrealized mark {A.pl(f.unrealized)}" if trade.end != "closed" else "")
            + f" point-lots · rules {trade.rules.hash} ({self.result.version.id}) · ambiguous minutes {f.ambiguous}"))
        self._set_log(A.event_lines(lc))
        return lc

    def redraw_chart(self) -> None:
        if self.lifecycle is not None:
            draw_lifecycle(self.chart, self.lifecycle, view=self.chart_view.get())

    def _set_log(self, lines: list[str]) -> None:
        self.event_log.configure(state="normal")
        self.event_log.delete("1.0", "end")
        self.event_log.insert("1.0", "\n".join(lines))
        self.event_log.configure(state="disabled")

    def open_selected(self) -> None:
        trade = self.selected_trade()
        if trade is not None and self.on_inspect is not None:
            self.on_inspect(trade, self.result.data)

    def download(self) -> str | None:
        """The trades shown in the explorer (its filter and order), with the matching rule snapshot beside them."""
        if self.result is None:
            return None
        c = self.result.config
        chosen = self.ask_save(parent=self.top, title="Save Ladder Backtest trades CSV",
                               initialfile=f"ladder_trades_{c.slug}.csv", defaultextension=".csv",
                               filetypes=[("CSV files", "*.csv")], confirmoverwrite=True)
        if not chosen:
            self.status.configure(text="Export cancelled.", fg=MUTED)
            return None
        version = self.result.version
        try:
            snapshot_path(version, Path(chosen).parent)  # refuse before writing anything if the name is taken
            path = write_trades_csv(self.shown, Path(chosen), version.id)
            snapshot = write_version_snapshot(version, path.parent)  # the exact rules of these trades
        except (OSError, SnapshotConflict) as e:
            self.status.configure(text=f"Export failed: {e}", fg=NEGATIVE)
            return None
        self.status.configure(text=f"Saved {len(self.shown):,} of {len(self.result.trades):,} Ladder Backtest trades "
                                   f"(as shown) to {path} with the rule snapshot {snapshot.name} "
                                   f"({version.id} · {version.hash})", fg=POSITIVE)
        return str(path)

    def close(self) -> None:
        self._token += 1  # a run still going is no longer shown
        self.top.destroy()
