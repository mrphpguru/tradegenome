"""Simulator mode (Checkpoint B): the historical trade simulator inside the cockpit's left panel + map column.

Every figure shown is one snapshot of the pure ladder engine; Previous / Next / Reset move an index into the same
deterministic snapshot list, and the TP2 choice switches between the two precomputed runs (identical until TP2).
Every rule comes from the replay's pinned rulebook version (the active one when the replay was loaded, or a Ladder
Backtest trade's own): its name and hash are shown. The initial stop is an explicit policy (the rule set's fixed
distance by default, structural, wider of the two, or manual); a policy that cannot be applied is explained and nothing
is replayed — no other policy is substituted. Changing the policy
returns to step 0 so the selected stop, its distance and the loss at the stop are seen before the replay.
The chart shows candles only up to the current snapshot (no future candles): EMA5 and confirmed swings are computed
from those candles only. Historical simulation only.
"""
from __future__ import annotations

import queue
import threading
from collections.abc import Callable
from datetime import timedelta
from decimal import Decimal

from bots.xau_screenshot.backtest.ladder import (
    CLOSE_ALL,
    CLOSED,
    FIXED,
    INCOMPLETE,
    LIMIT,
    MANUAL,
    OPEN,
    STRUCTURAL,
    TRAIL,
    WIDER,
    Snapshot,
    StopPlan,
    StopPolicyError,
    milestone_label,
    policy_title,
)
from bots.xau_screenshot.coach.market_map import COLOURS
from bots.xau_screenshot.market_data.structure import swing_highs, swing_lows

INK, MUTED, BG, CARD, WARN_BG = "#1f2a36", "#5f6b76", "#f7f9fb", "#ffffff", "#fdf2e0"
BUY_C, SELL_C, STOP_C, GOAL_C, REF_C = "#1b8a3a", "#c0392b", "#c0392b", "#1b8a3a", "#0b5394"
SPEEDS = {"1 s": 1000, "2 s": 2000, "5 s": 5000}
BANNER = "TRADE SIMULATOR — historical simulation, not an executed trade. Read-only; no orders."
def usdt_note(rules) -> str:
    return (f"Illustrative only (unverified convention): 1.00 lot = {rules.contract_size} troy oz per the CoinDCX "
            "instrument API, not reconciled with a real fill, so 1 point-lot ≈ 1 USDT. Gross: no fees, spread, "
            "slippage or funding.")
STATUS_TEXT = {OPEN: "OPEN", CLOSED: "CLOSED", INCOMPLETE: "INCOMPLETE — data gap", LIMIT: "STILL OPEN — replay ends"}
CHART_W, CHART_H = 440, 575


def q(value: Decimal | None, places: str = "0.01") -> str:
    return "—" if value is None else str(Decimal(value).quantize(Decimal(places)))


def stop_line(plan: StopPlan) -> str:
    """The selected initial stop, its distance and the loss at it — shown before the replay."""
    source = {"fixed": "fixed", "structural": "structural", "manual": "manual"}[plan.selected_kind]
    line = (f"Initial stop {q(plan.selected)} · {plan.title} policy"
            + (f" (chose {source})" if plan.policy == WIDER else "")
            + f" · {q(plan.distance)} from E1 · at the stop {q(-plan.risk_e1)} (E1 only) / {q(-plan.risk_max)} "
            f"(all active entries) point-lots · fixed {q(plan.fixed)} · structural {q(plan.structural)} "
            f"({plan.structural_note})")
    return line + (f"\n{plan.note}" if plan.note else "")


def entry_unrealized(snap: Snapshot, entry) -> Decimal:
    """The engine's P&L formula for one entry's open lots, marked at the snapshot's close."""
    if not entry.open_qty:
        return Decimal(0)
    move = snap.candle_close_price - entry.fill_price if snap.side == "BUY" else entry.fill_price - snap.candle_close_price
    return move * entry.open_qty


class SimulatorPanel:
    def __init__(self, parent, chart, summary, on_exit: Callable[[], None],
                 runner: Callable | None = None, rules_source: Callable | None = None) -> None:
        import tkinter as tk
        from tkinter import ttk

        self.tk, self.chart, self.summary, self.on_exit = tk, chart, summary, on_exit
        if runner is None:
            from bots.xau_screenshot.coach.simulator import run_simulation

            runner = run_simulation
        self.runner = runner
        if rules_source is None:
            from bots.xau_screenshot.rulebook import current

            rules_source = current
        self.rules_source = rules_source
        self.run = None
        self.index = 0
        self.playing = False
        self._job = None
        self._token = 0
        self._results: queue.Queue = queue.Queue()
        self.frame = f = tk.Frame(parent, bg=BG)

        tk.Label(f, text=BANNER, font=("Segoe UI", 9, "bold"), fg="#7a4a00", bg=WARN_BG, anchor="w", padx=8,
                 pady=4).pack(fill="x", padx=12, pady=(4, 0))
        self.title = tk.Label(f, anchor="w", font=("Segoe UI", 10, "bold"), fg=INK, bg=BG)
        self.title.pack(fill="x", padx=12, pady=(3, 0))

        bar = tk.Frame(f, bg=BG)
        bar.pack(fill="x", padx=12, pady=(3, 0))
        small = {"font": ("Segoe UI", 8), "padx": 6, "pady": 0}
        self.reset_button = tk.Button(bar, text="⏮ Reset", command=self.reset, **small)
        self.prev_button = tk.Button(bar, text="◀ Previous", command=lambda: self.move(-1, manual=True), **small)
        self.next_button = tk.Button(bar, text="Next ▶", command=lambda: self.move(1, manual=True), **small)
        self.play_button = tk.Button(bar, text="▶ Play", command=self.toggle_play, **small)
        for b in (self.reset_button, self.prev_button, self.next_button, self.play_button):
            b.pack(side="left", padx=(0, 3))
        self.speed = ttk.Combobox(bar, state="readonly", width=4, values=list(SPEEDS), font=("Segoe UI", 8))
        self.speed.set("2 s")
        self.speed.pack(side="left", padx=(0, 8))
        tk.Label(bar, text="At TP2:", font=("Segoe UI", 8), fg=MUTED, bg=BG).pack(side="left")
        self.mode = tk.StringVar(value=CLOSE_ALL)
        self.mode_buttons = {}
        for value, label in ((CLOSE_ALL, "Close All"), (TRAIL, "Trail")):
            b = tk.Radiobutton(bar, text=label, value=value, variable=self.mode, command=self.render,
                               indicatoron=False, font=("Segoe UI", 8), padx=6, selectcolor="#d6e4f0")
            b.pack(side="left", padx=(3, 0))
            self.mode_buttons[value] = b
        tk.Button(bar, text="✕ Back", command=self.exit, **small).pack(side="right")

        stops = tk.Frame(f, bg=BG)
        stops.pack(fill="x", padx=12, pady=(3, 0))
        tk.Label(stops, text="Initial stop:", font=("Segoe UI", 8), fg=MUTED, bg=BG).pack(side="left")
        self.policy = tk.StringVar(value=FIXED)
        self.policy_buttons = {}
        for value in (FIXED, STRUCTURAL, WIDER, MANUAL):
            b = tk.Radiobutton(stops, text=policy_title(value),
                               value=value, variable=self.policy, command=self.policy_changed, indicatoron=False,
                               font=("Segoe UI", 8), padx=6, selectcolor="#d6e4f0")
            b.pack(side="left", padx=(3, 0))
            self.policy_buttons[value] = b
        self.manual_entry = tk.Entry(stops, width=10, font=("Consolas", 8))
        self.manual_entry.pack(side="left", padx=(4, 0))
        self.manual_entry.bind("<Return>", lambda _e: self.apply_manual())
        tk.Button(stops, text="Apply", command=self.apply_manual, **small).pack(side="left", padx=(3, 0))
        self.progress = tk.Label(f, anchor="w", font=("Segoe UI", 9, "bold"), fg=REF_C, bg=BG)
        self.progress.pack(fill="x", padx=12, pady=(3, 0))
        self.notice = tk.Label(f, anchor="w", justify="left", font=("Segoe UI", 8, "bold"), fg="#9a5b00", bg=BG,
                               wraplength=600)
        self.notice.pack(fill="x", padx=12)

        table = tk.Frame(f, bg=CARD, highlightthickness=1, highlightbackground="#d5dbe1")
        table.pack(fill="x", padx=12, pady=(3, 0))
        heads = ("Entry", "Planned", "Qty", "Status", "Filled at", "Open", "Realized", "Unrealized")
        for col, text in enumerate(heads):
            tk.Label(table, text=text, font=("Segoe UI", 8, "bold"), fg=MUTED, bg=CARD).grid(row=0, column=col,
                                                                                         sticky="w", padx=4)
        self.entry_cells = [[tk.Label(table, font=("Consolas", 8), fg=INK, bg=CARD) for _ in heads] for _ in range(3)]
        for r, row in enumerate(self.entry_cells, start=1):
            for col, cell in enumerate(row):
                cell.grid(row=r, column=col, sticky="w", padx=4)

        self.block = tk.Label(f, anchor="w", justify="left", font=("Segoe UI", 8), fg=INK, bg=BG, wraplength=610)
        self.block.pack(fill="x", padx=12, pady=(3, 0))
        self.pnl = tk.Label(f, anchor="w", justify="left", font=("Segoe UI", 9, "bold"), fg=INK, bg=BG, wraplength=610)
        self.pnl.pack(fill="x", padx=12, pady=(2, 0))
        self.usdt = tk.Label(f, anchor="w", justify="left", font=("Segoe UI", 7), fg=MUTED, bg=BG, wraplength=610)
        self.usdt.pack(fill="x", padx=12)
        self.quality = tk.Label(f, anchor="w", justify="left", font=("Segoe UI", 7), fg=MUTED, bg=BG, wraplength=610)
        self.quality.pack(fill="x", padx=12, pady=(2, 0))
        tk.Label(f, text="EVENT LOG", anchor="w", font=("Segoe UI", 8, "bold"), fg=MUTED, bg=BG).pack(fill="x", padx=12)
        logf = tk.Frame(f, bg=BG)
        logf.pack(fill="both", expand=True, padx=12, pady=(0, 4))
        self.log = tk.Text(logf, height=4, font=("Segoe UI", 8), wrap="word", bg=CARD, relief="flat")
        scroll = tk.Scrollbar(logf, command=self.log.yview)
        self.log.configure(yscrollcommand=scroll.set)
        scroll.pack(side="right", fill="y")
        self.log.pack(side="left", fill="both", expand=True)
        self.log.tag_configure("ambiguous", foreground="#9a5b00")
        self.log.tag_configure("data", foreground=STOP_C)

    # --- loading -------------------------------------------------------------------------------------------------

    def start(self, signal_open, wait: bool = False, run=None, policy: str | None = None,
              tp2: str | None = None) -> None:
        """`run`: an already prepared replay (a Ladder Backtest trade) shown with its own rules, policy and TP2 choice.
        Otherwise the active rulebook version is pinned for this replay; policy / TP2 default to its own."""
        version = run.version if run is not None else self.rules_source().version
        policy = policy or version.rules.stop_policy
        tp2 = tp2 or version.rules.tp2_mode
        self._token += 1
        token = self._token
        self.run, self.index = None, 0
        self.stop_play()
        self.policy.set(policy)
        self.mode.set(tp2)
        self.title.configure(text="Loading the historical candles (read-only)…")
        self._clear()
        if run is not None:
            self._results.put((token, run))
            self._deliver()
            return

        runner, results = self.runner, self._results  # the worker never holds the panel (Tk objects)

        def work() -> None:
            try:
                result = runner(signal_open, version=version)
            except Exception as e:  # noqa: BLE001 — shown in the panel, never raised into the coach
                result = e
            results.put((token, result))

        if wait:
            work()
            self._deliver()
            return
        threading.Thread(target=work, name="xau-simulator", daemon=True).start()
        self.frame.after(100, self._poll)

    def _poll(self) -> None:
        if not self._deliver():
            self.frame.after(100, self._poll)

    def _deliver(self) -> bool:
        while True:
            try:
                token, result = self._results.get_nowait()
            except queue.Empty:
                return False
            if token == self._token:
                break
        if isinstance(result, Exception):
            self.title.configure(text=f"Simulation unavailable: {result}")
            return True
        self.run = result
        rules = result.rules
        for value, b in self.policy_buttons.items():
            b.configure(text=policy_title(value, rules) + (" (default)" if value == rules.stop_policy else ""))
        self.render()
        return True

    # --- navigation (an index into the engine's snapshots) ---------------------------------------------------------

    def manual_price(self) -> Decimal | None:
        text = self.manual_entry.get().strip()
        if not text:
            return None
        try:
            return Decimal(text)
        except ArithmeticError:
            raise StopPolicyError(f"Manual stop: {text!r} is not a price.") from None

    def stop_choice(self) -> tuple[str, Decimal | None]:
        policy = self.policy.get()
        return policy, self.manual_price() if policy == MANUAL else None

    def plan(self) -> StopPlan:
        """The initial stop under the chosen policy (StopPolicyError when it cannot be applied)."""
        return self.run.plan(*self.stop_choice())

    def snapshots(self) -> list[Snapshot]:
        if not self.run:
            return []
        try:
            return self.run.snapshots(self.mode.get(), *self.stop_choice())
        except StopPolicyError:
            return []

    def current(self) -> Snapshot | None:
        snaps = self.snapshots()
        return snaps[min(self.index, len(snaps) - 1)] if snaps else None

    def policy_changed(self) -> None:
        """A different stop is a different trade: back to step 0, where the stop is shown before the replay."""
        self.stop_play()
        self.index = 0
        self.render()

    def apply_manual(self) -> None:
        self.policy.set(MANUAL)
        self.policy_changed()

    def move(self, delta: int, manual: bool = False) -> None:
        if manual:
            self.stop_play()
        snaps = self.snapshots()
        if snaps:
            self.index = max(0, min(len(snaps) - 1, self.index + delta))
            self.render()

    def reset(self) -> None:
        self.stop_play()
        self.index = 0
        self.render()

    def toggle_play(self) -> None:
        self.stop_play() if self.playing else self.start_play()

    def start_play(self) -> None:
        if not self.snapshots():
            return
        self.playing = True
        self.play_button.configure(text="■ Pause")
        self._schedule()

    def stop_play(self) -> None:
        self.playing = False
        if self._job is not None:
            self.frame.after_cancel(self._job)
            self._job = None
        self.play_button.configure(text="▶ Play")

    def _schedule(self) -> None:
        if self.playing:
            self._job = self.frame.after(SPEEDS.get(self.speed.get(), 2000), self._tick)

    def _tick(self) -> None:
        self._job = None
        snaps = self.snapshots()
        if not self.playing or not snaps or self.index >= len(snaps) - 1:
            self.stop_play()
            return
        self.move(1)
        snap = self.current()
        tp2 = next((m for m in snap.milestones if m.label.startswith("TP2")), None)
        before = snaps[self.index - 1]
        reached = tp2 is not None and tp2.done and not next(m for m in before.milestones if m.label.startswith("TP2")).done
        if reached:  # TP2: pause so the trader can choose Close All or Trail
            self.stop_play()
            self.notice.configure(text=f"{milestone_label('m3', self.run.rules)} reached — choose Close All or "
                                       "Trail, then continue.")
            return
        self._schedule()

    def exit(self) -> None:
        self.stop_play()
        self._token += 1
        self.on_exit()

    # --- rendering -----------------------------------------------------------------------------------------------

    def _clear(self) -> None:
        self.chart.delete("all")
        self.summary.delete("all")
        for row in self.entry_cells:
            for cell in row:
                cell.configure(text="")
        for w in (self.progress, self.notice, self.block, self.pnl, self.usdt, self.quality):
            w.configure(text="")
        self.log.configure(state="normal")
        self.log.delete("1.0", "end")
        self.log.configure(state="disabled")

    def render(self) -> None:
        if self.run is None:
            return
        data = self.run.data
        self.title.configure(text=f"{data.side} signal · candle closed {data.signal.closes_at:%Y-%m-%d %H:%M} "
                                  f"({data.signal.opened_at:%H:%M}–{data.signal.closes_at:%H:%M}) · Entry 1 "
                                  f"{q(data.entry_price)} at the next candle's open")
        try:
            plan = self.plan()
        except StopPolicyError as e:
            self.render_refused(str(e))
            return
        snaps = self.snapshots()
        snap = snaps[min(self.index, len(snaps) - 1)]
        when = "the signal candle" if snap.index == 0 else \
            f"the candle that closed {snap.candle_open + timedelta(minutes=15):%Y-%m-%d %H:%M}"
        self.progress.configure(text=f"Step {snap.index} of {snaps[-1].index} · after {when} · "
                                     f"{STATUS_TEXT[snap.status]}" + (f" · {snap.closed_by}" if snap.closed_by else ""))
        self.notice.configure(text="", fg="#9a5b00")
        if snap.status == OPEN and snap.trailing:
            self.notice.configure(text="Trail active: exits when a completed 15-minute candle closes across EMA5 "
                                       "against the trade (a close condition, not a stop price).")
        for row, e in zip(self.entry_cells, snap.entries):
            values = (f"E{e.number}", q(e.price), q(e.qty), e.status + (f" ({e.reason})" if e.reason else ""),
                      f"{e.filled_at:%m-%d %H:%M}" if e.filled_at else "—", q(e.open_qty), q(e.realized, "0.0001"),
                      q(entry_unrealized(snap, e), "0.0001"))
            for cell, text in zip(row, values):
                cell.configure(text=text)
        moves = [ev.text for ev in snap.events if ev.kind == "stop_move"]
        lines = [stop_line(plan),
                 f"Active stop {q(snap.active_stop)} ({snap.stop_label})" + (f" · moves: {len(moves)}" if moves else ""),
                 "Milestones: " + " · ".join(f"{m.label} {q(m.level)}{' ✓' if m.done else ''}" for m in snap.milestones),
                 f"Filled {q(snap.filled_qty)} · open {q(snap.open_qty)} · pending {q(snap.pending_qty)} · average "
                 f"{q(snap.average, '0.0001')} · reference entry {q(snap.reference, '0.0001') if snap.reference else 'not frozen yet'}"]
        self.block.configure(text="\n".join(lines))
        self.pnl.configure(text=f"Realized {q(snap.realized, '0.0001')} · unrealized {q(snap.unrealized, '0.0001')} · "
                                f"combined gross {q(snap.combined, '0.0001')} point-lots (price points × lots)\n"
                                f"At the active stop: filled lots {q(snap.stop_result_filled, '0.0001')} · if pending "
                                f"entries filled first {q(snap.stop_result_pending, '0.0001')} more",
                           fg=SELL_C if snap.combined < 0 else INK)
        self.usdt.configure(text=f"≈ {q(snap.combined)} USDT combined (illustrative). {usdt_note(self.run.rules)}")
        self.quality.configure(text=" · ".join([self.rules_text(), *data.checks])
                               + f" · ambiguous 1-minute candles so far: {snap.ambiguous}")
        self.log.configure(state="normal")
        self.log.delete("1.0", "end")
        for ev in snap.events:
            tag = "ambiguous" if ev.ambiguous else "data" if ev.kind == "data" else ()
            self.log.insert("end", f"{ev.at:%m-%d %H:%M}  {ev.text}\n", tag)
        self.log.see("end")
        self.log.configure(state="disabled")
        self.prev_button.configure(state="normal" if snap.index > 0 else "disabled")
        self.next_button.configure(state="normal" if snap.index < snaps[-1].index else "disabled")
        self.draw_chart(snap)
        self.draw_summary(snap)

    def render_refused(self, why: str) -> None:
        """The chosen stop policy cannot be applied: say why, replay nothing, keep the signal on the chart."""
        self.stop_play()
        self.index = 0
        for row in self.entry_cells:
            for cell in row:
                cell.configure(text="")
        self.progress.configure(text="No replay — the chosen stop policy cannot be applied to this signal")
        self.notice.configure(text=why, fg=STOP_C)
        data = self.run.data
        fixed = self.run.plan(FIXED)
        self.block.configure(text=f"{fixed.title} stop would be {q(fixed.selected)} · structural "
                                  f"{q(data.structural)} — choose a policy that applies; none is substituted.")
        for w in (self.pnl, self.usdt):
            w.configure(text="")
        self.quality.configure(text=" · ".join([self.rules_text(), *data.checks]))
        self.log.configure(state="normal")
        self.log.delete("1.0", "end")
        self.log.configure(state="disabled")
        for b in (self.prev_button, self.next_button):
            b.configure(state="disabled")
        self.draw_chart(None)
        self.summary.delete("all")

    def rules_text(self) -> str:
        """The pinned rule set; flagged when another version has been activated since this replay was loaded."""
        v = self.run.version
        text = f"Rule set {v.id} · {v.hash}{' (built-in)' if v.builtin else ''}"
        active = self.rules_source()
        if active.version.hash != v.hash:
            text += f" — NOT the active rule set ({active.version.id}); reload the replay to use it"
        if active.warning:
            text += f" — {active.warning}"
        return text

    def chart_candles(self, snap: Snapshot | None):
        """The context before the signal and the candles up to this snapshot — never a later candle."""
        data = self.run.data
        after = [c for c in data.candles if c.opened_at <= snap.candle_open] if snap is not None and snap.index else []
        return data.context + after

    def chart_levels(self, snap: Snapshot | None) -> list[tuple]:
        """(name, price, colour, dash) of every level line; nothing that is only known later."""
        data = self.run.data
        levels = []
        if data.structural is not None:
            levels.append(("structural (signal)", data.structural, COLOURS["sl"], (4, 3)))
        if snap is None:
            return levels
        levels += [(f"E{e.number} {e.status}", e.price, BUY_C if snap.side == "BUY" else SELL_C,
                    () if e.status == "filled" else (2, 3) if e.status == "pending" else (1, 4)) for e in snap.entries]
        levels.append(("initial stop", snap.stop_plan.selected, STOP_C, (6, 3)))
        if snap.active_stop != snap.stop_plan.selected:
            levels.append(("active stop", snap.active_stop, STOP_C, ()))
        if any(m.level for m in snap.milestones):
            levels += [(f"{m.label}{' ✓' if m.done else ''}", m.level, GOAL_C, (2, 2)) for m in snap.milestones
                       if m.level]
        else:  # nothing filled yet: the milestones Entry 1 would have
            sign = -1 if snap.side == "SELL" else 1
            r = self.run.rules
            levels += [(f"{milestone_label(key, r)} (plan)", data.entry_price + sign * pts, GOAL_C, (1, 3))
                       for key, pts in (("m1", r.m1_points), ("m2", r.m2_points), ("m3", r.m3_points))]
        if snap.reference is not None:
            levels.append(("reference entry", snap.reference, REF_C, ()))
        elif snap.average is not None:
            levels.append(("average entry", snap.average, REF_C, (4, 2)))
        return levels

    def draw_chart(self, snap: Snapshot | None) -> None:
        c = self.chart
        c.delete("all")
        known = self.chart_candles(snap)
        candles = known[-60:]
        if not candles:
            return
        data = self.run.data
        levels = self.chart_levels(snap)
        emas = [data.emas.get(k.opened_at) for k in candles]
        prices = [k.high for k in candles] + [k.low for k in candles] + [p for _, p, _, _ in levels]
        prices += [v for v in emas if v is not None]
        lo, hi = min(prices), max(prices)
        pad = max((hi - lo) * Decimal("0.04"), Decimal("0.05"))
        lo, hi = lo - pad, hi + pad
        height = int(c.cget("height"))  # the cockpit's map canvas (its height can change with the layout)
        left, right, top, bottom = 8, CHART_W - 120, 22, height - 26
        y = lambda p: top + float(hi - p) / float(hi - lo) * (bottom - top)  # noqa: E731
        slot = (right - left) / max(len(candles), 1)
        x = lambda i: left + slot * (i + 0.5)  # noqa: E731
        index = {k.opened_at: i for i, k in enumerate(candles)}
        if snap is not None and snap.index:
            cur = index.get(snap.candle_open)
            if cur is not None:
                c.create_rectangle(left + slot * cur, top, left + slot * (cur + 1), bottom, fill="#e3eefa",
                                   outline="", tags=("current_candle",))
        sig = index.get(self.run.data.signal.opened_at)
        if sig is not None:
            c.create_rectangle(left + slot * sig, top, left + slot * (sig + 1), bottom, outline="#f39c12", dash=(4, 2),
                               tags=("signal_candle",))
            c.create_text(x(sig), top + 2, anchor="n", text="signal", fill="#b9770e", font=("Segoe UI", 7),
                          tags=("signal_candle",))
        for i, k in enumerate(candles):
            colour = "#2e9e5b" if k.close >= k.open else "#d0443e"
            c.create_line(x(i), y(k.high), x(i), y(k.low), fill=colour, tags=("candle",))
            t, b = y(max(k.open, k.close)), y(min(k.open, k.close))
            c.create_rectangle(x(i) - max(1.5, slot * 0.3), t, x(i) + max(1.5, slot * 0.3), max(b, t + 1),
                               fill=colour, outline=colour, tags=("candle",))
        points = [(x(i), y(v)) for i, v in enumerate(emas) if v is not None]
        if len(points) >= 2:
            c.create_line(*[v for pt in points for v in pt], fill=COLOURS["ema"], width=2, tags=("ema",))
        first = len(known) - len(candles)
        for swings, kind, above in ((swing_highs(known), "swing_high", True), (swing_lows(known), "swing_low", False)):
            for sw in swings:  # confirmed by candles up to this step only
                i = sw.index - first
                if i < 0:
                    continue
                my = y(sw.price)
                tri = (x(i) - 4, my - 10, x(i) + 4, my - 10, x(i), my - 3) if above else \
                    (x(i) - 4, my + 10, x(i) + 4, my + 10, x(i), my + 3)
                c.create_polygon(*tri, fill=COLOURS[kind], tags=("swing_marker", kind))
        from bots.xau_screenshot.coach.market_map import _spread

        ys = _spread([y(p) for _, p, _, _ in sorted(levels, key=lambda lv: y(lv[1]))], gap=11.0)
        for (name, price, colour, dash), ly in zip(sorted(levels, key=lambda lv: y(lv[1])), ys):
            c.create_line(left, y(price), right, y(price), fill=colour, dash=dash, tags=("level",))
            c.create_text(right + 4, ly, anchor="w", text=f"{name} {q(price)}", fill=colour, font=("Segoe UI", 7),
                          tags=("level_label",))
        for ev_entry in snap.entries if snap is not None else ():
            if ev_entry.filled_at is not None:
                bar = ev_entry.filled_at.replace(minute=ev_entry.filled_at.minute - ev_entry.filled_at.minute % 15)
                if bar in index:
                    px, py = x(index[bar]), y(ev_entry.fill_price)
                    c.create_oval(px - 4, py - 4, px + 4, py + 4, fill=REF_C, outline="white", tags=("fill",))
        step = "the signal" if snap is None or not snap.index else f"step {snap.index}"
        c.create_text(left, 4, anchor="nw", text=f"SIMULATION · {candles[0].opened_at:%m-%d %H:%M} → "
                                                f"{candles[-1].opened_at:%m-%d %H:%M} · {step} · later candles hidden",
                      fill=MUTED, font=("Segoe UI", 8), tags=("legend",))
        c.create_text(left, height - 20, anchor="nw", text="EMA5 blue · ▲▼ confirmed swings · ● fills · shaded = step · "
                                                           "solid filled · dashed pending · dotted cancelled",
                      fill=MUTED, font=("Segoe UI", 7), tags=("legend",))

    def draw_summary(self, snap: Snapshot) -> None:
        s = self.summary
        s.delete("all")
        rows = [("POSITION", f"{snap.side} · open {q(snap.open_qty)} of {q(snap.filled_qty)} filled · "
                             f"{STATUS_TEXT[snap.status]}"),
                ("STOP", f"{q(snap.active_stop)} ({snap.stop_label})"),
                ("REALIZED", f"{q(snap.realized, '0.0001')} point-lots"),
                ("UNREALIZED", f"{q(snap.unrealized, '0.0001')} point-lots"),
                ("COMBINED GROSS", f"{q(snap.combined, '0.0001')} point-lots"),
                ("AMBIGUOUS", f"{snap.ambiguous} one-minute candle(s) — order of events unknown")]
        for i, (label, value) in enumerate(rows):
            s.create_text(10, 12 + i * 28, anchor="nw", text=label, fill=MUTED, font=("Segoe UI", 8, "bold"),
                          tags=("summary_label",))
            s.create_text(120, 12 + i * 28, anchor="nw", text=value, fill=INK, font=("Segoe UI", 9),
                          tags=("summary_value",), width=310)
