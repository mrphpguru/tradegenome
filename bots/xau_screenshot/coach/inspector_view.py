"""Candle Inspector window — a historical inspection of one completed candle, never a live signal.

The read-only history requests run on a short-lived worker thread; the window shows "Loading…" until they finish.
It never touches the live coach's decision, question flow or learning log.
"""
from __future__ import annotations

import queue
import threading
from collections.abc import Callable
from datetime import datetime

from bots.xau_screenshot.backtest.history import _http_get
from bots.xau_screenshot.backtest.simulate import BASELINE, OUTCOMES
from bots.xau_screenshot.coach.coach import _p
from bots.xau_screenshot.coach.inspector import EXACT, LIVE_LOG, History, Inspection, fetch_history, inspect
from bots.xau_screenshot.config import CHART_TZ
from bots.xau_screenshot.market_data.candles import Candle

INK, MUTED, BG, CARD, WARN_BG = "#1f2a36", "#5f6b76", "#f7f9fb", "#ffffff", "#fdf2e0"
DECISION_COLOURS = {"BUY": "#1b8a3a", "SELL": "#c0392b", "WAIT": "#5d6d7e"}
MARK = {True: ("✓", "#1b8a3a"), False: ("✗", "#c0392b"), None: ("–", "#8a949c")}
GEOMETRY = "620x820"
BANNER = "HISTORICAL INSPECTION — not a live signal. Read-only; no orders."
AMBIGUITY = ("One-minute history cannot show the order of events inside a minute: when a stop and a target fall in "
             "the same 1-minute candle, the simulation assumes the stop came first.")
KIND_TEXT = {"entry": "Entry (100%)", "t1": "+5 reached: 30% booked, stop moved to +5",
             "t2": "+15 reached: 20% booked, stop moved to entry", "stop": "Stop hit: remaining position closed",
             "ema": "EMA5 exit: remaining 50% closed", "mark": "Last verified price (open position)"}


class CandleInspector:
    def __init__(self, root, history_source: Callable[[], History] | None = None, get: Callable = _http_get,
                 log_path=LIVE_LOG) -> None:
        import tkinter as tk

        self.tk = tk
        self.root = root
        self.get = get
        self.log_path = log_path
        self.history_source = history_source or (lambda: fetch_history(get=get))
        self._history: History | None = None
        self._results: queue.Queue = queue.Queue()
        self._token = 0
        self.inspection: Inspection | None = None
        top = self.top = tk.Toplevel(root)
        top.title("Candle Inspector · historical, read-only")
        top.geometry(GEOMETRY)
        top.minsize(480, 420)
        top.configure(bg=BG)
        tk.Label(top, text=BANNER, font=("Segoe UI", 9, "bold"), fg="#7a4a00", bg=WARN_BG, anchor="w",
                 padx=10, pady=6).pack(fill="x")
        self.title = tk.Label(top, anchor="w", font=("Segoe UI", 12, "bold"), fg=INK, bg=BG)
        self.title.pack(fill="x", padx=12, pady=(8, 0))
        self.status = tk.Label(top, anchor="w", justify="left", font=("Segoe UI", 9), fg=MUTED, bg=BG, wraplength=580)
        self.status.pack(fill="x", padx=12)

        canvas = tk.Canvas(top, bg=BG, highlightthickness=0)
        scroll = tk.Scrollbar(top, orient="vertical", command=canvas.yview)
        canvas.configure(yscrollcommand=scroll.set)
        scroll.pack(side="right", fill="y")
        canvas.pack(fill="both", expand=True, padx=(12, 0), pady=6)
        self.body = tk.Frame(canvas, bg=BG)
        window = canvas.create_window(0, 0, window=self.body, anchor="nw")
        self.body.bind("<Configure>", lambda e: canvas.configure(scrollregion=canvas.bbox("all")))
        canvas.bind("<Configure>", lambda e: canvas.itemconfigure(window, width=e.width - 4))
        canvas.bind("<Enter>", lambda e: canvas.bind_all("<MouseWheel>", lambda w: canvas.yview_scroll(
            -1 if w.delta > 0 else 1, "units")))
        canvas.bind("<Leave>", lambda e: canvas.unbind_all("<MouseWheel>"))
        self.canvas = canvas
        top.bind("<Escape>", lambda e: top.destroy())

    # --- loading -------------------------------------------------------------------------------------------------

    def show_candle(self, candle: Candle, wait: bool = False, history: History | None = None) -> None:
        """Inspect `candle`. The history request and replay run off the Tk thread (or inline with wait=True).
        `history`: an already-fetched history that covers the candle (e.g. the timeline's whole-day request)."""
        self._token += 1
        token = self._token
        self.inspection = None
        self.title.configure(text=f"Candle closed {candle.closes_at:%Y-%m-%d %H:%M} "
                                  f"({candle.opened_at:%H:%M}–{candle.closes_at:%H:%M})")
        self.status.configure(text="Loading history (read-only)…")
        self._clear()
        self.top.deiconify()
        self.top.lift()

        def work() -> None:
            try:
                if history is not None:
                    source = history
                else:
                    if self._history is None or self._history_is_stale():
                        self._history = self.history_source()
                    source = self._history
                result = inspect(candle, source, self.get, self.log_path)
            except Exception as e:  # noqa: BLE001 — shown in the window, never raised into the coach
                result = e
            self._results.put((token, result))

        if wait:
            work()
            self._deliver()
            return
        threading.Thread(target=work, name="xau-candle-inspector", daemon=True).start()
        self.top.after(100, self._poll)

    def _history_is_stale(self) -> bool:
        """Re-request once a newer 15-minute candle has closed."""
        now = datetime.now(CHART_TZ)
        h = self._history
        return h is None or now.replace(second=0, microsecond=0, minute=now.minute - now.minute % 15) > \
            h.fetched_at.replace(second=0, microsecond=0, minute=h.fetched_at.minute - h.fetched_at.minute % 15)

    def _poll(self) -> None:
        if not self.top.winfo_exists():
            return
        if not self._deliver():
            self.top.after(100, self._poll)

    def _deliver(self) -> bool:
        while True:  # results of an older click (replaced by a newer one) are dropped
            try:
                token, result = self._results.get_nowait()
            except queue.Empty:
                return False
            if token == self._token:
                break
        if not self.top.winfo_exists():
            return True
        if isinstance(result, Exception):
            self.status.configure(text=f"Could not inspect this candle: {result}. Nothing was inferred.")
            return True
        self.inspection = result
        self._render(result)
        return True

    # --- rendering -----------------------------------------------------------------------------------------------

    def _clear(self) -> None:
        for child in self.body.winfo_children():
            child.destroy()

    def _section(self, title: str):
        tk = self.tk
        tk.Label(self.body, text=title, anchor="w", font=("Segoe UI", 10, "bold"), fg=INK, bg=BG).pack(
            fill="x", pady=(10, 2))
        frame = tk.Frame(self.body, bg=CARD, highlightthickness=1, highlightbackground="#d5dbe1")
        frame.pack(fill="x", padx=(0, 8))
        return frame

    def _line(self, parent, text: str, fg: str = INK, bold: bool = False, mono: bool = False, wrap: int = 540):
        font = ("Consolas", 9) if mono else ("Segoe UI", 9, "bold" if bold else "normal")
        label = self.tk.Label(parent, text=text, anchor="w", justify="left", font=font, fg=fg, bg=CARD,
                              wraplength=wrap)
        label.pack(fill="x", padx=10, pady=1)
        return label

    def _render(self, ins: Inspection) -> None:
        tk = self.tk
        self._clear()
        d = ins.decision
        self.title.configure(text=f"Candle {ins.label}")
        self.status.configure(text=ins.history_note)

        box = self._section("REPLAYED ENGINE DECISION")
        if d.status != EXACT:
            self._line(box, f"Unavailable: {d.reason}. The decision is not reconstructed (no approximation).",
                       fg="#c0392b", bold=True)
        else:
            e = d.ctx.evaluation
            tk.Label(box, text=e.signal.value, font=("Segoe UI", 20, "bold"), fg="white",
                     bg=DECISION_COLOURS[e.signal.value]).pack(fill="x", padx=10, pady=(8, 4))
            self.decision_label = box.winfo_children()[-1]
            self._line(box, f"Source: {d.reason}", fg=MUTED)
            self._line(box, self._live_comparison(ins), bold=True)

        if d.ctx is not None:
            c, snap, e = d.candle, d.ctx.diagnostics.snapshot, d.ctx.evaluation
            facts = self._section("CANDLE FACTS (at that close)")
            for text in (f"Open {c.open} · High {c.high} · Low {c.low} · Close {c.close}",
                         f"EMA5 (completed) {_p(snap.completed_ema)} · "
                         f"close {e.close_vs_ema.value} EMA5 · next candle open {d.next_open} "
                         f"({e.price_vs_ema.value} the live EMA5)",
                         f"Market control: {e.control.value}",
                         f"Structure: {e.structure.value}" + (f" ({e.transition_direction.value})"
                                                             if e.structure.value == "TRANSITION" else ""),
                         f"Room: {e.room.value}" + (f" — {e.room_pips} pips to {d.ctx.diagnostics.room_level}"
                                                    if e.room_pips is not None else f" ({e.room_reason.value})"),
                         f"Structural stop-loss: {e.structural_sl if e.structural_sl is not None else 'none'}",
                         d.ctx.market_state_line,
                         f"EMA phase / context: {d.ctx.phase.value} / {d.ctx.structure_context.value}"):
                self._line(facts, text)

            rules = self._section("THE SIX RULES")
            for r in ins.rules:
                symbol, colour = MARK[r.ok]
                row = tk.Frame(rules, bg=CARD)
                row.pack(fill="x", padx=10, pady=1)
                tk.Label(row, text=symbol, font=("Segoe UI", 10, "bold"), fg=colour, bg=CARD, width=2).pack(side="left")
                tk.Label(row, text=f"{r.number} {r.name}", font=("Segoe UI", 9, "bold"), fg=INK, bg=CARD, width=25,
                         anchor="w").pack(side="left")
                tk.Label(row, text=r.value + (f" — {r.reason}" if r.reason else ""), font=("Segoe UI", 9), fg=INK,
                         bg=CARD, anchor="w", justify="left", wraplength=330).pack(side="left", fill="x")
            from bots.xau_screenshot.coach.desktop import senior_lines

            why = self._section("WHY")
            for text in senior_lines(d.ctx):
                self._line(why, text)

            self._render_outcome(ins)
        self._render_record(ins)

    def _live_comparison(self, ins: Inspection) -> str:
        if not ins.records:
            return "No live coach record for this candle (the coach was not running, or the question was skipped)."
        live = ins.records[-1].get("decision")
        replay = ins.decision.signal.value
        if live == replay:
            return f"Live coach logged: {live} — matches the replay."
        return f"⚠ Live coach logged: {live} — the replay says {replay}. Discrepancy flagged (see the Rule 2 note)."

    def _render_outcome(self, ins: Inspection) -> None:
        box = self._section("WHAT HAPPENED NEXT — historical simulation, not an executed trade")
        out = ins.outcome
        if out is None:
            self._line(box, "WAIT: the engine did not signal a trade here, so there is no outcome to simulate.")
            blocking = [f"Rule {r.number} — {r.name}: {r.reason}" for r in ins.rules if r.reason]
            for text in blocking:
                self._line(box, text, fg="#c0392b")
            return
        self._line(box, out.note, bold=True)
        t = out.baseline
        if t is not None:
            self._line(box, f"Baseline rules (moved stop from the next 1-minute candle). Entry {t.entry} at "
                            f"{t.entry_at:%Y-%m-%d %H:%M} — the next candle's open.", fg=MUTED)
            for f in t.fills:
                self._line(box, f"{f.at:%m-%d %H:%M}  {KIND_TEXT.get(f.kind, f.kind)} · {f.pips:+.1f} pips "
                                f"at {f.price}")
            if t.resolved:
                self._line(box, f"Exit reason: {t.outcome} · gross {t.gross_pips:+.1f} pips (no fees) · best "
                                f"{t.mfe_pips:+.1f} / worst {t.mae_pips:+.1f} pips", bold=True)
            if out.pessimistic is not None and out.pessimistic.resolved:
                p = out.pessimistic
                self._line(box, f"Pessimistic sensitivity (moved stop inside the booking minute): {p.outcome}, "
                                f"gross {p.gross_pips:+.1f} pips", fg=MUTED)
            if t.ambiguities:
                self._line(box, f"⚠ {len(t.ambiguities)} ambiguous 1-minute candle(s) in this trade.", fg="#9a5b00")
        self._line(box, AMBIGUITY, fg="#9a5b00")
        for text in out.checks:
            self._line(box, f"Data check: {text}", fg=MUTED)

    def _render_record(self, ins: Inspection) -> None:
        box = self._section("YOUR RECORDED ANSWER (from the learning log, read-only)")
        if not ins.records:
            self._line(box, "No recorded answer was found for this candle.")
            return
        for r in ins.records:
            answers = r.get("answers") or {}
            lines = [f"Logged {str(r.get('timestamp', ''))[:19]} · live decision {r.get('decision', 'n/a')}",
                     f"Question: {r.get('question', 'n/a')}",
                     f"Your answer: Rule {answers.get('rule')}" + (f" — \"{answers['text']}\"" if answers.get("text") else "")
                     + (f" · score {r['score']}/100" if r.get("score") is not None else " · not graded")]
            if r.get("user_decision") not in (None, "none"):
                lines.append(f"Your decision: {r['user_decision']}" +
                             (f" — \"{r['decision_reasoning']}\"" if r.get("decision_reasoning") else ""))
            for text in lines:
                self._line(box, text)


__all__ = ["CandleInspector", "BANNER", "AMBIGUITY", "OUTCOMES", "BASELINE"]
