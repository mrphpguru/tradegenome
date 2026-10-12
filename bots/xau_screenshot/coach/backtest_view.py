"""LEGACY Backtest Report viewer — the stored results of the retired Phase 1 pip strategy (v0), clearly labelled as
not the current rules. The current rules run in the Ladder Backtest. Historical simulation results only.

Every figure comes from the latest finished report as the backtest wrote it (parsed, never recomputed). One mode is
shown at a time — Baseline or Pessimistic sensitivity — and never mixed. The complete technical report stays one
click away (Details), and the trade CSV is exported unchanged. Reads report files only; no access to the live coach.
"""
from __future__ import annotations

from collections.abc import Callable
from decimal import Decimal, InvalidOperation
from pathlib import Path

from bots.xau_screenshot.backtest.legacy import LEGACY_LABEL
from bots.xau_screenshot.backtest.report_files import (
    MODES,
    REPORTS_DIR,
    ExportError,
    Latest,
    default_export_name,
    export_trades_csv,
    find_latest,
)
from bots.xau_screenshot.backtest.report_summary import OUTCOME_ROWS, ModeSummary, parse_report
from bots.xau_screenshot.backtest.simulate import BASELINE, PESSIMISTIC

MODE_TITLES = {BASELINE: "Baseline", PESSIMISTIC: "Pessimistic sensitivity"}
PHASE1_NOTE = LEGACY_LABEL
MODE_NOTES = {BASELINE: "Baseline: a moved stop takes effect from the next 1-minute candle.",
              PESSIMISTIC: "Pessimistic sensitivity: a moved stop is applied inside the 1-minute candle that booked "
                           "the target."}
WARNINGS = (
    "Gross results: no fees are included unless a fee was supplied when the backtest was run (net pips are then "
    "shown separately). Legacy pips: 1 pip = 0.01 price points in this retired strategy (not the world XAUUSD 0.10, "
    "not rupees or INR).",
    "One-minute history cannot show the order of events inside a minute: when a stop and a target fall in the same "
    "1-minute candle, the simulation assumes the stop came first.",
    "Historical simulation only. These results describe past data and do not predict future performance.",
)
NOT_RUN = "This mode was not run in this report."
MISSING = "not in report"
NO_TRADES = "no completed trades"
GEOMETRY = "1000x820"
MIN_SIZE = (820, 560)

INK, MUTED, NEGATIVE, BG, CARD = "#1f2a36", "#5f6b76", "#c0392b", "#f7f9fb", "#ffffff"
ACCENT, WARN_BG, BAR, BAR_BG = "#0b5394", "#fdf2e0", "#5b7fa6", "#e3e8ee"
BAR_WIDTH, BAR_HEIGHT = 110, 10


def pips_text(value: str | None) -> str:
    if value is None:
        return MISSING
    try:
        return f"{format(Decimal(value), '+,')} pips"
    except InvalidOperation:
        return f"{value} pips"


def is_negative(value: str | None) -> bool:
    return bool(value) and value.startswith("-")


class BacktestReportWindow:
    def __init__(self, root, reports_dir: Path = REPORTS_DIR, ask_save: Callable[..., str] | None = None,
                 on_inspect: Callable | None = None) -> None:
        import tkinter as tk
        from tkinter import filedialog, ttk

        self.tk = tk
        self.reports_dir = reports_dir
        self.ask_save = ask_save or filedialog.asksaveasfilename
        self.latest: Latest | None = None
        self.summaries: dict[str, ModeSummary] = {}
        top = self.top = tk.Toplevel(root)
        top.title("LEGACY Backtest · retired Phase 1 pip strategy (v0) · not the current rules · no live orders")
        top.geometry(GEOMETRY)
        top.minsize(*MIN_SIZE)
        top.resizable(True, True)
        top.configure(bg=BG)

        bar = tk.Frame(top, bg=INK)
        bar.pack(fill="x")
        tk.Label(bar, text="XAU-USDT Backtest", font=("Segoe UI", 15, "bold"), fg="white", bg=INK).pack(
            side="left", padx=14, pady=8)
        tk.Label(bar, text="Timeframe: 15 minutes", font=("Segoe UI", 11), fg="#cfd8e3", bg=INK).pack(side="right", padx=14)
        sub = tk.Frame(top, bg=BG)
        sub.pack(fill="x", padx=14, pady=(6, 0))
        tk.Label(sub, text="Historical simulation — no live orders", font=("Segoe UI", 10, "bold"), fg=MUTED,
                 bg=BG).pack(anchor="w")
        tk.Label(sub, text=PHASE1_NOTE, font=("Segoe UI", 9, "bold"), fg="#7a4a00", bg=WARN_BG, anchor="w",
                 justify="left", wraplength=940).pack(anchor="w", fill="x")
        self.dates = tk.Label(sub, anchor="w", font=("Segoe UI", 10), fg=INK, bg=BG)
        self.dates.pack(anchor="w")

        tools = tk.Frame(top, bg=BG)
        tools.pack(fill="x", padx=14, pady=(8, 0))
        tk.Label(tools, text="Mode:", font=("Segoe UI", 10, "bold"), fg=INK, bg=BG).pack(side="left")
        self.mode = tk.StringVar(value=BASELINE)
        self.mode_buttons = {}
        for mode in MODES:
            b = tk.Radiobutton(tools, text=MODE_TITLES[mode], value=mode, variable=self.mode, indicatoron=False,
                               command=self.render, padx=10, pady=3, font=("Segoe UI", 9), selectcolor="#d6e4f0")
            b.pack(side="left", padx=(6, 0))
            self.mode_buttons[mode] = b
        tk.Button(tools, text="Close", command=top.destroy).pack(side="right")
        tk.Button(tools, text="Refresh", command=self.load).pack(side="right", padx=4)
        self.details_button = tk.Button(tools, text="Details", command=self.show_details)
        self.details_button.pack(side="right", padx=4)
        self.download_button = tk.Button(tools, text="Download Trades CSV", command=self.download, bg=ACCENT,
                                         fg="white", activebackground="#0d6efd", activeforeground="white",
                                         font=("Segoe UI", 9, "bold"), padx=10)
        self.download_button.pack(side="right", padx=4)
        self.mode_note = tk.Label(top, anchor="w", font=("Segoe UI", 9), fg=MUTED, bg=BG)
        self.mode_note.pack(fill="x", padx=14)
        self.status = tk.Label(top, anchor="w", justify="left", font=("Segoe UI", 9), fg=MUTED, bg=BG, wraplength=960)
        self.status.pack(fill="x", padx=14)
        self.notes = tk.Label(top, anchor="w", justify="left", font=("Segoe UI", 9), fg=NEGATIVE, bg=BG, wraplength=960)

        self.empty = tk.Label(top, anchor="nw", justify="left", font=("Segoe UI", 11), fg=INK, bg=BG)
        self.views = ttk.Notebook(top)
        dash = tk.Frame(self.views, bg=BG)
        details = tk.Frame(self.views, bg=BG)
        self.views.add(dash, text="Dashboard")
        self.views.add(details, text="Details (full report)")
        self.dashboard_tab, self.details_tab = dash, details
        self._build_dashboard(dash)
        self._build_details(details)
        from bots.xau_screenshot.coach.trade_explorer_view import TradeExplorerPanel

        trades = tk.Frame(self.views, bg=BG)
        self.views.add(trades, text="Trades (explorer)")
        self.trades_tab = trades
        self.explorer = TradeExplorerPanel(trades, top, cache_dir=Path(reports_dir).parent, on_inspect=on_inspect)
        self.load()

    # --- layout --------------------------------------------------------------------------------------------------

    def _build_dashboard(self, parent) -> None:
        tk = self.tk
        canvas = tk.Canvas(parent, bg=BG, highlightthickness=0)
        scroll = tk.Scrollbar(parent, orient="vertical", command=canvas.yview)
        canvas.configure(yscrollcommand=scroll.set)
        scroll.pack(side="right", fill="y")
        canvas.pack(side="left", fill="both", expand=True)
        body = self.body = tk.Frame(canvas, bg=BG)
        window = canvas.create_window(0, 0, window=body, anchor="nw")
        body.bind("<Configure>", self._reflow)
        canvas.bind("<Configure>", lambda e: canvas.itemconfigure(window, width=e.width))
        canvas.bind("<Enter>", lambda e: canvas.bind_all("<MouseWheel>", lambda w: canvas.yview_scroll(
            -1 if w.delta > 0 else 1, "units")))
        canvas.bind("<Leave>", lambda e: canvas.unbind_all("<MouseWheel>"))
        self.canvas = canvas

        warn = tk.Frame(body, bg=WARN_BG, highlightthickness=1, highlightbackground="#f0d9b5")
        warn.pack(fill="x", padx=4, pady=(6, 8))
        self.warnings = [tk.Label(warn, text=f"•  {w}", anchor="w", justify="left", font=("Segoe UI", 9), fg="#7a4a00",
                                  bg=WARN_BG, wraplength=880) for w in WARNINGS]
        for label in self.warnings:
            label.pack(fill="x", padx=10, pady=1)

        cards = tk.Frame(body, bg=BG)
        cards.pack(fill="x", padx=4)
        self.cards = {}
        for col, side in enumerate(("BUY", "SELL")):
            cards.grid_columnconfigure(col, weight=1, uniform="cards")
            card = tk.Frame(cards, bg=CARD, highlightthickness=1, highlightbackground="#d5dbe1")
            card.grid(row=0, column=col, sticky="nsew", padx=(0, 8) if col == 0 else (8, 0))
            tk.Label(card, text=side, font=("Segoe UI", 12, "bold"), fg=INK, bg=CARD).pack(anchor="w", padx=12, pady=(8, 0))
            tk.Label(card, text="Total gross pips", font=("Segoe UI", 9), fg=MUTED, bg=CARD).pack(anchor="w", padx=12)
            parts = {"total": tk.Label(card, font=("Segoe UI", 20, "bold"), fg=INK, bg=CARD)}
            parts["total"].pack(anchor="w", padx=12)
            grid = tk.Frame(card, bg=CARD)
            grid.pack(fill="x", padx=12, pady=(4, 0))
            for row, (key, label) in enumerate((("mean", "Average gross pips per completed trade"),
                                                ("median", "Median gross pips per completed trade"),
                                                ("completed", "Completed trades"))):
                tk.Label(grid, text=label, font=("Segoe UI", 9), fg=MUTED, bg=CARD).grid(row=row, column=0, sticky="w")
                parts[key] = tk.Label(grid, font=("Segoe UI", 10, "bold"), fg=INK, bg=CARD)
                parts[key].grid(row=row, column=1, sticky="e", padx=(12, 0))
            grid.grid_columnconfigure(1, weight=1)
            parts["activity"] = tk.Label(card, anchor="w", justify="left", font=("Segoe UI", 8), fg=MUTED, bg=CARD,
                                         wraplength=400)
            parts["activity"].pack(fill="x", padx=12, pady=(4, 0))
            parts["net"] = tk.Label(card, anchor="w", justify="left", font=("Segoe UI", 9, "bold"), fg=INK, bg=CARD,
                                    wraplength=400)
            parts["net"].pack(fill="x", padx=12, pady=(2, 8))
            self.cards[side] = parts

        tk.Label(body, text="Trade outcomes", font=("Segoe UI", 11, "bold"), fg=INK, bg=BG).pack(anchor="w", padx=4,
                                                                                              pady=(12, 0))
        self.outcome_note = tk.Label(body, anchor="w", font=("Segoe UI", 9), fg=MUTED, bg=BG)
        self.outcome_note.pack(anchor="w", padx=4)
        table = tk.Frame(body, bg=CARD, highlightthickness=1, highlightbackground="#d5dbe1")
        table.pack(fill="x", padx=4, pady=(4, 0))
        for col, text in enumerate(("Outcome", "BUY", "SELL")):
            tk.Label(table, text=text, font=("Segoe UI", 9, "bold"), fg=MUTED, bg=CARD).grid(
                row=0, column=col, sticky="w", padx=10, pady=(6, 2))
        table.grid_columnconfigure(0, weight=1)
        self.outcome_cells = {}
        for row, (key, label) in enumerate(OUTCOME_ROWS, start=1):
            tk.Label(table, text=label, font=("Segoe UI", 10), fg=INK, bg=CARD).grid(row=row, column=0, sticky="w",
                                                                                   padx=10, pady=3)
            for col, side in enumerate(("BUY", "SELL"), start=1):
                cell = tk.Frame(table, bg=CARD)
                cell.grid(row=row, column=col, sticky="w", padx=10)
                bar = tk.Canvas(cell, width=BAR_WIDTH, height=BAR_HEIGHT, bg=BAR_BG, highlightthickness=0)
                bar.pack(side="left")
                text = tk.Label(cell, font=("Segoe UI", 9), fg=INK, bg=CARD, width=19, anchor="w")
                text.pack(side="left", padx=(6, 0))
                self.outcome_cells[(key, side)] = (bar, text)
        self.denominators = {}
        tk.Label(table, text="Completed trades (the denominator)", font=("Segoe UI", 9, "italic"), fg=MUTED,
                 bg=CARD).grid(row=len(OUTCOME_ROWS) + 1, column=0, sticky="w", padx=10, pady=(3, 8))
        for col, side in enumerate(("BUY", "SELL"), start=1):
            self.denominators[side] = tk.Label(table, font=("Segoe UI", 9, "italic"), fg=MUTED, bg=CARD)
            self.denominators[side].grid(row=len(OUTCOME_ROWS) + 1, column=col, sticky="w", padx=10, pady=(3, 8))

        tk.Label(body, text="Data quality", font=("Segoe UI", 11, "bold"), fg=INK, bg=BG).pack(anchor="w", padx=4,
                                                                                            pady=(12, 0))
        quality = tk.Frame(body, bg=CARD, highlightthickness=1, highlightbackground="#d5dbe1")
        quality.pack(fill="x", padx=4, pady=(4, 10))
        self.data_status = tk.Label(quality, anchor="w", font=("Segoe UI", 10, "bold"), fg=INK, bg=CARD)
        self.data_status.pack(fill="x", padx=10, pady=(6, 2))
        self.data_lines = tk.Label(quality, anchor="w", justify="left", font=("Segoe UI", 9), fg=INK, bg=CARD)
        self.data_lines.pack(fill="x", padx=10)
        self.validation_button = tk.Button(quality, text="Show validation details ▸", relief="flat", fg=ACCENT,
                                           bg=CARD, activebackground=CARD, cursor="hand2", command=self.toggle_validation)
        self.validation_button.pack(anchor="w", padx=6, pady=(2, 6))
        self.validation_text = tk.Label(quality, anchor="w", justify="left", font=("Consolas", 8), fg=INK, bg=CARD,
                                        wraplength=880)

    def _reflow(self, event) -> None:
        """Wrap text to the window's actual width, so a narrower (resized) window stays readable."""
        self.canvas.configure(scrollregion=self.canvas.bbox("all"))
        width = max(300, event.width - 40)
        for label in (*self.warnings, self.validation_text, self.data_lines):
            if label.cget("wraplength") != width:
                label.configure(wraplength=width)
        for parts in self.cards.values():
            for key in ("activity", "net"):
                if parts[key].cget("wraplength") != width // 2 - 30:
                    parts[key].configure(wraplength=width // 2 - 30)

    def _build_details(self, parent) -> None:
        tk = self.tk
        self.details_title = tk.Label(parent, anchor="w", font=("Segoe UI", 10, "bold"), fg=INK, bg=BG)
        self.details_title.pack(fill="x", padx=6, pady=(6, 2))
        frame = tk.Frame(parent, bg=BG)
        frame.pack(fill="both", expand=True)
        self.details = tk.Text(frame, font=("Consolas", 9), wrap="word", bg="white", relief="flat", padx=8, pady=6)
        scroll = tk.Scrollbar(frame, command=self.details.yview)
        self.details.configure(yscrollcommand=scroll.set)
        scroll.pack(side="right", fill="y")
        self.details.pack(side="left", fill="both", expand=True)

    # --- data ----------------------------------------------------------------------------------------------------

    def load(self) -> None:
        self.latest = latest = find_latest(self.reports_dir)
        self.notes.configure(text="\n".join(f"Skipped newer report {s}" for s in latest.skipped))
        if latest.skipped:
            self.notes.pack(fill="x", padx=14, after=self.status)
        else:
            self.notes.pack_forget()
        self.status.configure(text="", fg=MUTED)
        report = latest.report
        if report is None:
            self.summaries = {}
            self.views.pack_forget()
            self.empty.configure(text=latest.message)
            self.empty.pack(fill="both", expand=True, padx=14, pady=10)
            self.dates.configure(text="")
            self.mode_note.configure(text="")
            for b in (self.download_button, self.details_button, *self.mode_buttons.values()):
                b.configure(state="disabled")
            return
        self.empty.pack_forget()
        self.views.pack(fill="both", expand=True, padx=14, pady=(6, 10))
        self.summaries = {m: parse_report(r.text) for m, r in report.modes.items()}
        for mode, button in self.mode_buttons.items():
            button.configure(state="normal" if mode in report.modes else "disabled")
        self.details_button.configure(state="normal")
        if self.mode.get() not in report.modes:
            self.mode.set(next(m for m in MODES if m in report.modes))
        self.render()

    def render(self) -> None:
        report = self.latest.report if self.latest else None
        if report is None:
            return
        mode = self.mode.get()
        s = self.summaries[mode]
        period = (f"{s.period_start} → {s.period_end}" if s.period_start else MISSING)
        self.dates.configure(text=f"Report date: {report.generated_at:%Y-%m-%d %H:%M}   ·   Tested period: {period}")
        self.mode_note.configure(text=MODE_NOTES[mode])
        self.download_button.configure(state="normal")

        for side, parts in self.cards.items():
            x = s.sides.get(side)
            gross = x.gross if x else None
            for key in ("total", "mean", "median"):
                value = getattr(gross, key) if gross else None
                text = NO_TRADES if gross is not None and gross.n == 0 else pips_text(value)
                parts[key].configure(text=text, fg=NEGATIVE if is_negative(value) else INK)
            parts["completed"].configure(text=f"{x.denominator:,}" if x and x.denominator is not None else MISSING)
            if x and x.signals is not None and x.skipped is not None:
                parts["activity"].configure(text=f"{x.signals:,} engine {side} signals · {x.skipped.k:,} skipped "
                                                 "while a position was open")
            else:
                parts["activity"].configure(text="")
            if x and x.net is not None:
                parts["net"].configure(text=f"Net after fee {x.net_fee} per fill: total {pips_text(x.net.total)}, "
                                            f"average {pips_text(x.net.mean)}",
                                       fg=NEGATIVE if is_negative(x.net.total) else INK)
            else:
                parts["net"].configure(text="Gross only — no fee was supplied for this report.", fg=MUTED)

        self.outcome_note.configure(text="Percentages of completed trades for each side (count / completed trades).")
        for (key, side), (bar, label) in self.outcome_cells.items():
            x = s.sides.get(side)
            ratio = x.outcomes.get(key) if x else None
            bar.delete("all")
            if ratio is None:
                label.configure(text=MISSING)
                continue
            share = ratio.k / ratio.n if ratio.n else 0
            if share:
                bar.create_rectangle(0, 0, max(1, round(BAR_WIDTH * share)), BAR_HEIGHT, fill=BAR, width=0)
            label.configure(text=f"{ratio.pct}  ({ratio.k:,} / {ratio.n:,})")
        for side, label in self.denominators.items():
            x = s.sides.get(side)
            label.configure(text=f"{x.denominator:,}" if x and x.denominator is not None else MISSING)

        self.data_status.configure(text=s.data_status)
        count = lambda v: MISSING if v is None else f"{v:,}"  # noqa: E731
        lines = [f"Usable 15-minute candles (validated): {count(s.valid_bars)}",
                 f"Candles not evaluable (excluded data windows): {count(s.not_evaluable)}",
                 f"Candles evaluated by the engine: {count(s.evaluated)}"]
        if s.validation is not None:
            lines.append(f"1-minute / 15-minute mismatches: {count(s.mismatched)} "
                         f"(plus {count(s.incomplete)} 15-minute candles without all fifteen 1-minute candles)")
        self.data_lines.configure(text="\n".join(lines))
        self.validation_text.configure(text="\n".join(s.validation) if s.validation else
                                       "Validation details were not saved in this report. Run the backtest again "
                                       "to include them.")

        self.details_title.configure(text=f"Full technical report — {MODE_TITLES[mode]}")
        self.details.configure(state="normal")
        self.details.delete("1.0", "end")
        self.details.insert("1.0", report.modes[mode].text)
        self.details.configure(state="disabled")  # read-only; selection and copy still work
        self.explorer.set_source(mode, report.modes[mode].csv_path, MODE_TITLES[mode])

    def toggle_validation(self) -> None:
        if self.validation_text.winfo_manager():
            self.validation_text.pack_forget()
            self.validation_button.configure(text="Show validation details ▸")
        else:
            self.validation_text.pack(fill="x", padx=10, pady=(0, 8), before=self.validation_button)
            self.validation_button.configure(text="Hide validation details ▾")

    def show_details(self) -> None:
        self.views.select(self.details_tab)

    def selected_mode(self) -> str:
        return self.mode.get()

    def set_mode(self, mode: str) -> None:
        self.mode.set(mode)
        self.render()

    # --- export -------------------------------------------------------------------------------------------------

    def download(self) -> str | None:
        report = self.latest.report if self.latest else None
        if report is None:
            self.status.configure(text="No report to export.", fg=MUTED)
            return None
        mode = self.selected_mode()
        if mode not in report.modes:
            self.status.configure(text=f"No {MODE_TITLES[mode]} trades in this report: {NOT_RUN}", fg=MUTED)
            return None
        source = report.modes[mode]
        chosen = self.ask_save(parent=self.top, title=f"Save {MODE_TITLES[mode]} trades CSV",
                               initialfile=default_export_name(report, mode), defaultextension=".csv",
                               filetypes=[("CSV files", "*.csv")], confirmoverwrite=True)
        if not chosen:
            self.status.configure(text="Export cancelled.", fg=MUTED)
            return None
        try:
            # the Save As dialog already asked before replacing an existing file (confirmoverwrite)
            dest = export_trades_csv(source.csv_path, Path(chosen), overwrite=True)
        except ExportError as e:
            self.status.configure(text=f"Export failed: {e}", fg=NEGATIVE)
            return None
        self.status.configure(text=f"Saved {source.trades:,} {MODE_TITLES[mode]} trades to {dest}", fg="#1b8a3a")
        return str(dest)
