"""Today's Timeline window (Stage 3): one row per completed candle of today, newest first; double-click (or Inspect)
opens the Stage 1 Candle Inspector for that candle. Historical replay, read-only; loads off the Tk thread."""
from __future__ import annotations

import queue
import threading
from collections.abc import Callable

from bots.xau_screenshot.coach.timeline import Timeline, build_timeline

INK, MUTED, BG, WARN_BG = "#1f2a36", "#5f6b76", "#f7f9fb", "#fdf2e0"
BANNER = "TODAY'S TIMELINE — historical replay of today's candles, not live signals. Read-only; no orders."
NOTE = ("Outcomes are historical simulations under the active rulebook through the canonical ladder engine "
        "(gross point-lots, no fees). Each BUY/SELL is simulated on its own; a signal marked 'overlaps' came while an "
        "earlier simulated position was still open (the Ladder Backtest would skip it).")
COLUMNS = (("candle", "Candle (closed)", 150), ("decision", "Decision", 70), ("why", "Why", 300),
           ("outcome", "What happened next", 260), ("answer", "Your answer", 150))


class TimelineWindow:
    def __init__(self, root, on_inspect: Callable | None = None,
                 builder: Callable[[], Timeline] | None = None) -> None:
        import tkinter as tk
        from tkinter import ttk

        self.tk = tk
        self.on_inspect = on_inspect
        self.builder = builder or build_timeline
        self.timeline: Timeline | None = None
        self._results: queue.Queue = queue.Queue()
        self._token = 0
        top = self.top = tk.Toplevel(root)
        top.title("Today's Timeline · historical replay, read-only")
        top.geometry("1000x620")
        top.minsize(700, 400)
        top.configure(bg=BG)
        tk.Label(top, text=BANNER, font=("Segoe UI", 9, "bold"), fg="#7a4a00", bg=WARN_BG, anchor="w", padx=10,
                 pady=6).pack(fill="x")
        head = tk.Frame(top, bg=BG)
        head.pack(fill="x", padx=12, pady=(6, 0))
        self.summary = tk.Label(head, anchor="w", font=("Segoe UI", 10, "bold"), fg=INK, bg=BG)
        self.summary.pack(side="left")
        tk.Button(head, text="Close", command=top.destroy).pack(side="right")
        tk.Button(head, text="Refresh", command=self.load).pack(side="right", padx=4)
        self.inspect_button = tk.Button(head, text="Inspect selected candle", command=self.inspect_selected,
                                        state="disabled")
        self.inspect_button.pack(side="right", padx=4)
        self.status = tk.Label(top, anchor="w", justify="left", font=("Segoe UI", 9), fg=MUTED, bg=BG, wraplength=960)
        self.status.pack(fill="x", padx=12)
        frame = tk.Frame(top, bg=BG)
        frame.pack(fill="both", expand=True, padx=12, pady=6)
        self.tree = ttk.Treeview(frame, columns=[c for c, _, _ in COLUMNS], show="headings", selectmode="browse")
        for key, title, width in COLUMNS:
            self.tree.heading(key, text=title)
            self.tree.column(key, width=width, anchor="w", stretch=key in ("why", "outcome"))
        self.tree.tag_configure("BUY", foreground="#1b8a3a")
        self.tree.tag_configure("SELL", foreground="#c0392b")
        self.tree.tag_configure("n/a", foreground=MUTED)
        scroll = ttk.Scrollbar(frame, orient="vertical", command=self.tree.yview)
        self.tree.configure(yscrollcommand=scroll.set)
        scroll.pack(side="right", fill="y")
        self.tree.pack(fill="both", expand=True)
        self.tree.bind("<<TreeviewSelect>>", lambda e: self.inspect_button.configure(
            state="normal" if self.tree.selection() else "disabled"))
        self.tree.bind("<Double-1>", lambda e: self.inspect_selected())
        tk.Label(top, text=NOTE, anchor="w", justify="left", font=("Segoe UI", 8), fg=MUTED, bg=BG,
                 wraplength=960).pack(fill="x", padx=12, pady=(0, 8))
        self.load()

    def load(self, wait: bool = False) -> None:
        self._token += 1
        token = self._token
        self.status.configure(text="Loading today's candles (read-only)…")

        builder, results = self.builder, self._results  # the worker never holds the window (Tk objects)

        def work() -> None:
            try:
                result = builder()
            except Exception as e:  # noqa: BLE001 — shown in the window, never raised into the coach
                result = e
            results.put((token, result))

        if wait:
            work()
            self._deliver()
            return
        threading.Thread(target=work, name="xau-timeline", daemon=True).start()
        self.top.after(100, self._poll)

    def _poll(self) -> None:
        if not self.top.winfo_exists():
            return
        if not self._deliver():
            self.top.after(100, self._poll)

    def _deliver(self) -> bool:
        while True:  # results of an older load (replaced by a newer one) are dropped
            try:
                token, result = self._results.get_nowait()
            except queue.Empty:
                return False
            if token == self._token:
                break
        if not self.top.winfo_exists():
            return True
        if isinstance(result, Exception):
            self.status.configure(text=f"Could not build today's timeline: {result}. Nothing was inferred.")
            return True
        self.render(result)
        return True

    def render(self, tl: Timeline) -> None:
        self.timeline = tl
        self.tree.delete(*self.tree.get_children())
        for i, row in reversed(list(enumerate(tl.rows))):
            c = row.candle
            outcome = row.outcome_text + (f" · overlaps the position entered {row.overlaps:%H:%M}" if row.overlaps else "")
            self.tree.insert("", "end", iid=str(i), tags=(row.signal,),
                             values=(f"{c.closes_at:%H:%M} ({c.opened_at:%H:%M}–{c.closes_at:%H:%M})", row.signal,
                                     row.why, outcome, row.answer_text))
        unavailable = tl.count("n/a")
        self.summary.configure(text=f"{tl.day:%Y-%m-%d}: {len(tl.rows)} completed candles · {tl.count('BUY')} BUY · "
                                    f"{tl.count('SELL')} SELL · {tl.count('WAIT')} WAIT · {tl.answered} answered")
        self.status.configure(text=f"Replayed from a read-only history request at {tl.fetched_at:%H:%M:%S}"
                                   + (f"; {unavailable} candle(s) could not be reconstructed (shown as n/a)."
                                      if unavailable else ".") + " Newest first.")

    def selected_row(self):
        sel = self.tree.selection()
        return self.timeline.rows[int(sel[0])] if sel and self.timeline else None

    def inspect_selected(self) -> None:
        row = self.selected_row()
        if row is not None and self.on_inspect is not None:
            self.on_inspect(row.candle)
