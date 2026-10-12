"""Trades tab of the LEGACY Backtest viewer (retired Phase 1 pip strategy, v0): filter the selected mode's trade
CSV, see one trade on a mini 15-minute chart (its legacy rule levels and fills, from the CSV), and open the Candle
Inspector on its signal candle (which shows the current rules)."""
from __future__ import annotations

from collections.abc import Callable
from datetime import datetime, timedelta
from decimal import Decimal
from pathlib import Path

from bots.xau_screenshot.backtest.trade_explorer import (
    ALL,
    ExplorerError,
    TradeRow,
    chart_candles,
    choices,
    filter_trades,
    load_candles15,
    load_trades,
    rule_levels,
)
from bots.xau_screenshot.config import CHART_TZ

INK, MUTED, BG = "#1f2a36", "#5f6b76", "#f7f9fb"
COLUMNS = (("signal", "Signal candle", 120, "signal_candle_open"), ("side", "Side", 50, "side"),
           ("outcome", "Outcome", 230, "outcome"), ("gross", "Gross pips", 80, "gross_pips"),
           ("p5", "+5", 50, "reached_plus5"), ("p15", "+15", 50, "reached_plus15"),
           ("mfe", "MFE pips", 75, "mfe_pips"), ("mae", "MAE pips", 75, "mae_pips"), ("exit", "Exit", 120, "exit_at"))
LEVEL_COLOURS = {"entry": "#0b5394", "stop": "#c0392b", "+5": "#1b8a3a", "+15": "#1b8a3a"}
FILL_COLOURS = {"entry": "#0b5394", "t1": "#1b8a3a", "t2": "#1b8a3a", "stop": "#c0392b", "ema": "#7d3c98",
                "mark": "#8a949c"}
CHART_HEIGHT = 250
INSPECT_SPAN = timedelta(hours=8)


class TradeExplorerPanel:
    def __init__(self, parent, top, cache_dir: Path, inspector_factory: Callable | None = None,
                 on_inspect: Callable | None = None) -> None:
        import tkinter as tk
        from tkinter import ttk

        self.tk, self.top, self.cache_dir = tk, top, Path(cache_dir)
        self.inspector_factory = inspector_factory
        self.on_inspect = on_inspect  # the cockpit's history mode, when opened from the cockpit
        self.inspector = None
        self.source: tuple[str, Path] | None = None
        self.rows: list[TradeRow] = []
        self.shown: list[TradeRow] = []
        self._candles = None
        self._candles_error = None

        bar = tk.Frame(parent, bg=BG)
        bar.pack(fill="x", padx=6, pady=(6, 2))
        self.filters = {}
        for key, label in (("side", "Side"), ("outcome", "Outcome"), ("month", "Month")):
            tk.Label(bar, text=f"{label}:", font=("Segoe UI", 9), fg=INK, bg=BG).pack(side="left", padx=(0, 2))
            box = ttk.Combobox(bar, state="readonly", width=34 if key == "outcome" else 9, values=[ALL])
            box.set(ALL)
            box.bind("<<ComboboxSelected>>", lambda e: self.apply_filters())
            box.pack(side="left", padx=(0, 10))
            self.filters[key] = box
        self.count = tk.Label(bar, anchor="e", font=("Segoe UI", 9), fg=MUTED, bg=BG)
        self.count.pack(side="right")

        table = tk.Frame(parent, bg=BG)
        table.pack(fill="both", expand=True, padx=6)
        self.tree = ttk.Treeview(table, columns=[c for c, *_ in COLUMNS], show="headings", height=9,
                                 selectmode="browse")
        for key, title, width, _ in COLUMNS:
            self.tree.heading(key, text=title)
            self.tree.column(key, width=width, anchor="w", stretch=key == "outcome")
        scroll = ttk.Scrollbar(table, orient="vertical", command=self.tree.yview)
        self.tree.configure(yscrollcommand=scroll.set)
        scroll.pack(side="right", fill="y")
        self.tree.pack(fill="both", expand=True)
        self.tree.bind("<<TreeviewSelect>>", lambda e: self.show_selected())

        self.info = tk.Label(parent, anchor="w", justify="left", font=("Segoe UI", 9), fg=INK, bg=BG, wraplength=900)
        self.info.pack(fill="x", padx=6, pady=(4, 0))
        self.canvas = tk.Canvas(parent, height=CHART_HEIGHT, bg="white", highlightthickness=1,
                                highlightbackground="#d5dbe1")
        self.canvas.pack(fill="x", padx=6, pady=4)
        actions = tk.Frame(parent, bg=BG)
        actions.pack(fill="x", padx=6, pady=(0, 6))
        self.inspect_button = tk.Button(actions, text="Inspect signal candle", state="disabled",
                                        command=self.inspect_selected)
        self.inspect_button.pack(side="left")
        tk.Label(actions, text="LEGACY pip-strategy trades from the report's CSV (gross legacy pips, no fees). The "
                               "chart shows the legacy rule levels and the CSV's fills; the Inspector shows the "
                               "current rules.", font=("Segoe UI", 8), fg=MUTED, bg=BG).pack(side="left", padx=8)

    # --- data ---------------------------------------------------------------------------------------------------

    def set_source(self, mode: str, csv_path: Path, title: str) -> None:
        if self.source == (mode, Path(csv_path)):
            return
        self.source = (mode, Path(csv_path))
        self.title = title
        try:
            self.rows = load_trades(csv_path)
            error = None
        except (ExplorerError, OSError) as e:
            self.rows, error = [], str(e)
        for key, values in choices(self.rows).items():
            self.filters[key].configure(values=values)
            self.filters[key].set(ALL)
        self.apply_filters()
        if error:
            self.info.configure(text=f"Trades unavailable: {error}")

    def apply_filters(self) -> None:
        f = {k: box.get() for k, box in self.filters.items()}
        self.shown = filter_trades(self.rows, f["side"], f["outcome"], f["month"])
        self.tree.delete(*self.tree.get_children())
        for i, row in enumerate(self.shown):
            self.tree.insert("", "end", iid=str(i), values=[row.values[col] for *_, col in COLUMNS])
        self.count.configure(text=f"Showing {len(self.shown):,} of {len(self.rows):,} {self.title} trades")
        self.canvas.delete("all")
        self.info.configure(text="Select a trade to see it on the chart.")
        self.inspect_button.configure(state="disabled")

    def selected(self) -> TradeRow | None:
        sel = self.tree.selection()
        return self.shown[int(sel[0])] if sel else None

    def _candles15(self):
        if self._candles is None and self._candles_error is None:
            try:
                self._candles = load_candles15(self.cache_dir)
            except ExplorerError as e:
                self._candles_error = str(e)
        return self._candles

    # --- chart --------------------------------------------------------------------------------------------------

    def show_selected(self) -> None:
        row = self.selected()
        self.canvas.delete("all")
        if row is None:
            self.inspect_button.configure(state="disabled")
            return
        self.inspect_button.configure(state="normal")
        v = row.values
        self.info.configure(text=f"{row.side} signal candle {row.signal:%Y-%m-%d %H:%M} · entry {row.entry} at "
                                 f"{row.entry_at:%H:%M} · {v['outcome']} · gross {v['gross_pips']} pips · exit "
                                 f"{row.exit_at:%Y-%m-%d %H:%M} · fills: " +
                                 "; ".join(f"{f.kind} {f.share} @ {f.price} ({f.pips}p)" for f in row.fills))
        candles = self._candles15()
        if candles is None:
            self.canvas.create_text(10, 10, anchor="nw", text=f"Chart unavailable: {self._candles_error}",
                                    fill=MUTED, tags=("chart_note",))
            return
        self.draw(row, chart_candles(candles, row))

    def draw(self, row: TradeRow, candles) -> None:
        c = self.canvas
        c.update_idletasks()
        width = max(c.winfo_width(), 600)
        height = CHART_HEIGHT
        if not candles:
            c.create_text(10, 10, anchor="nw", text="Chart unavailable: no cached candles around this trade.",
                          fill=MUTED, tags=("chart_note",))
            return
        levels = rule_levels(row)
        prices = [x.high for x in candles] + [x.low for x in candles] + list(levels.values()) + [f.price for f in row.fills]
        lo, hi = min(prices), max(prices)
        pad = max((hi - lo) * Decimal("0.05"), Decimal("0.05"))
        lo, hi = lo - pad, hi + pad
        left, right, top, bottom = 8, width - 90, 18, height - 18
        y = lambda p: top + float(hi - p) / float(hi - lo) * (bottom - top)  # noqa: E731
        slot = (right - left) / len(candles)
        index = {k.opened_at: i for i, k in enumerate(candles)}
        x = lambda i: left + slot * (i + 0.5)  # noqa: E731
        body = max(1.5, slot * 0.6)
        if row.signal in index:
            i = index[row.signal]
            c.create_rectangle(left + slot * i, top, left + slot * (i + 1), bottom, outline="#f39c12", dash=(4, 2),
                               tags=("signal_candle",))
        for i, k in enumerate(candles):
            colour = "#2e9e5b" if k.close >= k.open else "#d0443e"
            c.create_line(x(i), y(k.high), x(i), y(k.low), fill=colour, tags=("candle",))
            t, b = y(max(k.open, k.close)), y(min(k.open, k.close))
            c.create_rectangle(x(i) - body / 2, t, x(i) + body / 2, max(b, t + 1), fill=colour, outline=colour,
                               tags=("candle",))
        from bots.xau_screenshot.coach.market_map import _spread  # same label de-overlap as the Market Map

        names = sorted(levels, key=lambda n: y(levels[n]))
        label_ys = dict(zip(names, _spread([y(levels[n]) for n in names], gap=11.0)))
        for name, price in levels.items():
            c.create_line(left, y(price), right, y(price), fill=LEVEL_COLOURS[name],
                          dash=() if name == "entry" else (4, 3), tags=("level", f"level:{name}"))
            c.create_text(right + 4, label_ys[name], anchor="w", text=f"{name} {price}", fill=LEVEL_COLOURS[name],
                          font=("Segoe UI", 8), tags=("level_label", f"label:{name}"))
        for f in row.fills:
            bar = f.at.replace(minute=f.at.minute - f.at.minute % 15, second=0, microsecond=0)
            if bar not in index:
                continue
            fx, fy = x(index[bar]), y(f.price)
            c.create_oval(fx - 4, fy - 4, fx + 4, fy + 4, fill=FILL_COLOURS.get(f.kind, INK), outline="white",
                          tags=("fill", f"fill:{f.kind}"))
        c.create_text(left, 3, anchor="nw", text=f"{candles[0].opened_at:%m-%d %H:%M} → {candles[-1].opened_at:%m-%d %H:%M}"
                                                f" · 15-minute candles · ● fills (entry blue, bookings green, stop red, "
                                                f"EMA5 exit purple)", fill=MUTED, font=("Segoe UI", 8), tags=("legend",))

    # --- inspector -------------------------------------------------------------------------------------------------

    def inspect_selected(self) -> None:
        row = self.selected()
        if row is None:
            return
        if self.on_inspect is not None:  # shown in the cockpit itself (history mode), no extra window
            self.on_inspect(row.signal)
            return
        from bots.xau_screenshot.coach.inspector import fetch_history

        now = min(datetime.now(CHART_TZ), row.entry_at + INSPECT_SPAN)
        source = lambda: fetch_history(now=now)  # noqa: E731 — read-only history as of a few hours after the signal
        if self.inspector is None or not self.inspector.top.winfo_exists():
            if self.inspector_factory is not None:
                self.inspector = self.inspector_factory(self.top, source)
            else:
                from bots.xau_screenshot.coach.inspector_view import CandleInspector

                self.inspector = CandleInspector(self.top, history_source=source)
        self.inspector.history_source = source
        self.inspector._history = None
        from bots.xau_screenshot.market_data.candles import Candle

        candle = Candle(row.signal, Decimal(0), Decimal(0), Decimal(0), Decimal(0))
        self.inspector.show_candle(candle)
