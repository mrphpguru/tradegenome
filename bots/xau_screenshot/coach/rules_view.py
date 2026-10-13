"""Trading Rules window — view, edit, validate, save, compare, activate, import and export rulebook versions.

The active version is the one rule set the live coach, the Candle Inspector, the Timeline, the Trade Simulator and
the Ladder Backtest use. Each run pins the version active when it starts; activating another never changes a past
result. The form is a draft: it never becomes active by itself — it must be saved as a new (immutable) version and
that version activated explicitly.
"""
from __future__ import annotations

from collections.abc import Callable
from datetime import datetime, timedelta
from pathlib import Path

from bots.xau_screenshot.rulebook.formulas import formulas
from bots.xau_screenshot.rulebook.model import (
    FIELD,
    FIELDS,
    FLAG,
    SECTIONS,
    RuleError,
    RuleSet,
    compare,
    parse_value,
    validate,
)
from bots.xau_screenshot.rulebook.store import RulebookStore, Version
from bots.xau_screenshot.sessions import (
    KILL_ZONES,
    SESSION_PRESETS,
    DisplaySettings,
    load_display,
    occurrences,
    save_display,
    trading_day_start,
)

INK, MUTED, NEGATIVE, POSITIVE, BG, CARD, WARN = ("#1f2a36", "#5f6b76", "#c0392b", "#1e7b4a", "#f7f9fb", "#ffffff",
                                                    "#fff4d6")
STAGE_NOTE = ("The ACTIVE rule set is used everywhere: the live coach (Rule 5 room), the Candle Inspector, the "
              "Timeline, the Trade Simulator and the Ladder Backtest. A run pins the version active when it starts; "
              "activating another version applies to the next candle or run and never changes a past result.")


DISPLAY_NOTE = ("Chart display only — not a trading rule. These settings are not part of any rule version or its "
                "hash, never change BUY / SELL / WAIT, and apply to the Market Map at once. The trading day starts "
                "at 05:30 IST (00:00 UTC). Each window is defined in its own city's time, so daylight saving moves "
                "the IST times automatically.")


def window_table(settings: DisplaySettings, now: datetime) -> str:
    """Today's (trading day) windows in IST under `settings`."""
    start = trading_day_start(now)
    end = start + timedelta(days=1)
    lines = [f"Trading day {start:%d %b %Y}: {start:%H:%M} IST → {end:%d %b} {end:%H:%M} IST", "",
             f"Sessions — {SESSION_PRESETS[settings.session_hours][0]}"
             + ("" if settings.show_sessions else " (hidden on the chart)")]
    for o in occurrences(SESSION_PRESETS[settings.session_hours][1], start, end):
        lines.append(f"  {o.window.name:<26} {o.start:%H:%M}–{o.end:%H:%M} IST   "
                     f"({o.window.start:%H:%M}–{o.window.end:%H:%M} {o.window.tz.key})")
    lines += ["", "ICT Kill Zones" + ("" if settings.show_kill_zones else " (hidden on the chart)")]
    for o in occurrences(KILL_ZONES, start, end):
        lines.append(f"  {o.window.name:<26} {o.start:%H:%M}–{o.end:%H:%M} IST   "
                     f"({o.window.start:%H:%M}–{o.window.end:%H:%M} {o.window.tz.key})")
    return "\n".join(lines)


def form_text(key: str, value) -> str:
    f = FIELD[key]
    if f.choices and f.kind != "qty":
        return f.choices[value]
    if f.kind == FLAG:
        return "yes" if value else "no"
    return str(value)


def version_title(v: Version, active_id: str) -> str:
    tags = [t for t, on in (("built-in", v.builtin), ("ACTIVE", v.id == active_id)) if on]
    return f"{v.id}{' · ' + ' · '.join(tags) if tags else ''} · {v.hash}"


class TradingRulesWindow:
    def __init__(self, root, store: RulebookStore | None = None, ask_open: Callable[..., str] | None = None,
                 ask_save: Callable[..., str] | None = None, on_change: Callable[[], None] | None = None,
                 on_display: Callable[[], None] | None = None,
                 clock: Callable[[], datetime] | None = None) -> None:
        import tkinter as tk
        from tkinter import filedialog, ttk

        self.tk, self.ttk = tk, ttk
        self.store = store or RulebookStore()
        self.ask_open = ask_open or filedialog.askopenfilename
        self.ask_save = ask_save or filedialog.asksaveasfilename
        self.on_change = on_change
        self.on_display = on_display
        self.clock = clock or (lambda: datetime.now().astimezone())
        self.vars: dict = {}
        self.widgets: dict = {}
        self.formula_labels: dict = {}

        top = self.top = tk.Toplevel(root)
        top.title("Trading Rules · canonical rulebook · price points, read-only, no orders")
        top.geometry("1040x760")
        top.minsize(820, 560)
        top.configure(bg=BG)

        bar = tk.Frame(top, bg=INK)
        bar.pack(fill="x")
        tk.Label(bar, text="Trading Rules", font=("Segoe UI", 13, "bold"), fg="white", bg=INK).pack(side="left",
                                                                                                     padx=12, pady=8)
        self.active_label = tk.Label(bar, font=("Segoe UI", 10, "bold"), fg="#ffe08a", bg=INK)
        self.active_label.pack(side="right", padx=12)
        tk.Label(top, text=STAGE_NOTE, font=("Segoe UI", 9), fg=INK, bg=WARN, anchor="w", justify="left",
                 wraplength=1000).pack(fill="x", padx=0, ipady=4, ipadx=12)
        self.warning = tk.Label(top, font=("Segoe UI", 9, "bold"), fg=NEGATIVE, bg=BG, anchor="w", justify="left",
                                wraplength=1000)

        pick = tk.Frame(top, bg=BG)
        pick.pack(fill="x", padx=12, pady=(8, 2))
        tk.Label(pick, text="Viewing version:", font=("Segoe UI", 9, "bold"), fg=INK, bg=BG).pack(side="left")
        self.version_choice = ttk.Combobox(pick, state="readonly", width=46)
        self.version_choice.pack(side="left", padx=6)
        self.version_choice.bind("<<ComboboxSelected>>", lambda _e: self.choose(self.version_choice.current()))
        self.dirty_label = tk.Label(pick, font=("Segoe UI", 9, "bold"), fg=NEGATIVE, bg=BG)
        self.dirty_label.pack(side="left", padx=8)
        self.version_note = tk.Label(top, font=("Segoe UI", 9), fg=MUTED, bg=BG, anchor="w", justify="left",
                                     wraplength=1000)
        self.version_note.pack(fill="x", padx=12)

        self.tabs = ttk.Notebook(top)
        self.tabs.pack(fill="both", expand=True, padx=12, pady=6)
        self.section_tabs = {}
        for key, title in SECTIONS:
            self.section_tabs[key] = self._section(key, title)
        self._display_tab()
        self.compare_text = self._text_tab("Compare with Active")
        self.history_tab = tk.Frame(self.tabs, bg=BG)
        self.tabs.add(self.history_tab, text="Version History")
        cols = (("id", "Version", 70), ("created", "Created", 150), ("source", "Source", 140), ("parent", "From", 60),
                ("hash", "Hash", 100), ("active", "Active", 55), ("note", "Note", 380))
        self.table = ttk.Treeview(self.history_tab, columns=[c for c, _, _ in cols], show="headings", height=8)
        for c, title, width in cols:
            self.table.heading(c, text=title)
            self.table.column(c, width=width, anchor="w")
        self.table.pack(fill="x", padx=6, pady=6)
        tk.Label(self.history_tab, text="Change log (saves, imports, activations)", font=("Segoe UI", 9, "bold"),
                 fg=INK, bg=BG).pack(anchor="w", padx=6)
        self.log_text = tk.Text(self.history_tab, height=10, font=("Consolas", 9), wrap="none", relief="flat")
        self.log_text.pack(fill="both", expand=True, padx=6, pady=(2, 6))

        foot = tk.Frame(top, bg=BG)
        foot.pack(side="bottom", fill="x", padx=12, pady=(0, 4), before=self.tabs)
        tk.Label(foot, text="Change note:", font=("Segoe UI", 9), fg=INK, bg=BG).pack(side="left")
        self.note = tk.StringVar()
        tk.Entry(foot, textvariable=self.note, width=50).pack(side="left", padx=6)
        buttons = tk.Frame(top, bg=BG)
        buttons.pack(side="bottom", fill="x", padx=12, pady=(0, 4), before=foot)
        small = {"relief": "flat", "bg": "#33475b", "fg": "white", "activebackground": "#4a6380",
                 "activeforeground": "white", "padx": 8}
        self.validate_button = tk.Button(buttons, text="Validate", command=self.check, **small)
        self.reset_button = tk.Button(buttons, text="Reset unsaved edits", command=self.reset, **small)
        self.save_button = tk.Button(buttons, text="Save as New Version", command=self.save, **small)
        self.activate_button = tk.Button(buttons, text="Activate this version", command=self.activate, **small)
        self.export_button = tk.Button(buttons, text="Export…", command=self.export, **small)
        self.import_button = tk.Button(buttons, text="Import…", command=self.import_, **small)
        for b in (self.validate_button, self.reset_button, self.save_button, self.activate_button,
                  self.export_button, self.import_button):
            b.pack(side="left", padx=(0, 6))
        self.status = tk.Label(top, text="", font=("Segoe UI", 9), fg=MUTED, bg=BG, anchor="w", justify="left",
                               wraplength=1000)
        self.status.pack(side="bottom", fill="x", padx=12, pady=(0, 8), before=buttons)

        self.refresh()

    # --- layout --------------------------------------------------------------------------------------------------
    def _section(self, key: str, title: str):
        tk, ttk = self.tk, self.ttk
        frame = tk.Frame(self.tabs, bg=BG)
        self.tabs.add(frame, text=title)
        grid = tk.Frame(frame, bg=CARD)
        grid.pack(fill="x", padx=6, pady=6)
        for row, f in enumerate(x for x in FIELDS if x.section == key):
            var = tk.StringVar()
            self.vars[f.key] = var
            tk.Label(grid, text=f.label + (" 🔒" if f.locked else ""), font=("Segoe UI", 9, "bold"), fg=INK, bg=CARD,
                     anchor="w").grid(row=row, column=0, sticky="w", padx=(8, 6), pady=3)
            if f.choices and f.kind != FLAG:
                w = ttk.Combobox(grid, textvariable=var, width=28,
                                 values=list(f.choices.values()) if f.kind != "qty" else list(f.choices),
                                 state="disabled" if f.locked else "readonly")
                w.bind("<<ComboboxSelected>>", lambda _e: self.edited())
            else:
                w = tk.Entry(grid, textvariable=var, width=12, state="disabled" if f.locked else "normal")
                w.bind("<KeyRelease>", lambda _e: self.edited())
            w.grid(row=row, column=1, sticky="w", pady=3)
            self.widgets[f.key] = w
            tk.Label(grid, text=f.unit, font=("Segoe UI", 9), fg=MUTED, bg=CARD, anchor="w").grid(
                row=row, column=2, sticky="w", padx=6)
            tk.Label(grid, text=f.help, font=("Segoe UI", 8), fg=MUTED, bg=CARD, anchor="w", justify="left",
                     wraplength=340).grid(row=row, column=3, sticky="w", padx=(6, 8))
        tk.Label(frame, text="Formulas and examples (from the values above)", font=("Segoe UI", 9, "bold"), fg=INK,
                 bg=BG).pack(anchor="w", padx=6, pady=(6, 0))
        label = tk.Label(frame, font=("Segoe UI", 9), fg=INK, bg=BG, anchor="nw", justify="left", wraplength=980)
        label.pack(fill="both", expand=True, padx=6, pady=(2, 6))
        self.formula_labels[key] = label
        return frame

    def _display_tab(self) -> None:
        tk, ttk = self.tk, self.ttk
        frame = tk.Frame(self.tabs, bg=BG)
        self.tabs.add(frame, text="Chart display")
        tk.Label(frame, text=DISPLAY_NOTE, font=("Segoe UI", 9), fg=INK, bg=WARN, anchor="w", justify="left",
                 wraplength=980).pack(fill="x", padx=6, pady=(6, 4), ipady=3, ipadx=6)
        grid = tk.Frame(frame, bg=CARD)
        grid.pack(fill="x", padx=6, pady=4)
        current = load_display(self.store.root)
        names = [title for title, _ in SESSION_PRESETS.values()]
        self.session_hours = tk.StringVar(value=SESSION_PRESETS[current.session_hours][0])
        self.show_sessions = tk.BooleanVar(value=current.show_sessions)
        self.show_kill_zones = tk.BooleanVar(value=current.show_kill_zones)
        tk.Label(grid, text="Session hours", font=("Segoe UI", 9, "bold"), fg=INK, bg=CARD).grid(
            row=0, column=0, sticky="w", padx=(8, 6), pady=4)
        self.session_choice = ttk.Combobox(grid, textvariable=self.session_hours, values=names, width=28,
                                           state="readonly")
        self.session_choice.grid(row=0, column=1, sticky="w")
        self.session_choice.bind("<<ComboboxSelected>>", lambda _e: self.apply_display())
        self.sessions_check = tk.Checkbutton(grid, text="Show sessions (strip above the chart)",
                                             variable=self.show_sessions, command=self.apply_display, bg=CARD)
        self.sessions_check.grid(row=1, column=1, sticky="w")
        self.kill_zones_check = tk.Checkbutton(grid, text="Show ICT Kill Zones (shaded behind the candles)",
                                               variable=self.show_kill_zones, command=self.apply_display, bg=CARD)
        self.kill_zones_check.grid(row=2, column=1, sticky="w")
        self.display_table = tk.Text(frame, font=("Consolas", 9), wrap="none", relief="flat", height=14)
        self.display_table.pack(fill="both", expand=True, padx=6, pady=(4, 6))
        self._set_text(self.display_table, window_table(current, self.clock()))

    def display_settings(self) -> DisplaySettings:
        key = next(k for k, (title, _) in SESSION_PRESETS.items() if title == self.session_hours.get())
        return DisplaySettings(key, bool(self.show_sessions.get()), bool(self.show_kill_zones.get()))

    def apply_display(self) -> DisplaySettings:
        """Saved at once (display only, no version); the coach redraws its map."""
        settings = self.display_settings()
        save_display(settings, self.store.root)
        self._set_text(self.display_table, window_table(settings, self.clock()))
        self._say(f"Chart display saved: {SESSION_PRESETS[settings.session_hours][0]}"
                  f"{'' if settings.show_sessions else ', sessions hidden'}"
                  f"{'' if settings.show_kill_zones else ', Kill Zones hidden'}. No rule version changed.")
        if self.on_display:
            self.on_display()
        return settings

    def _text_tab(self, title: str):
        frame = self.tk.Frame(self.tabs, bg=BG)
        self.tabs.add(frame, text=title)
        text = self.tk.Text(frame, font=("Consolas", 10), wrap="word", relief="flat", height=20)
        text.pack(fill="both", expand=True, padx=6, pady=6)
        return text

    @staticmethod
    def _set_text(widget, text: str) -> None:
        widget.configure(state="normal")
        widget.delete("1.0", "end")
        widget.insert("1.0", text)
        widget.configure(state="disabled")

    # --- state ---------------------------------------------------------------------------------------------------
    def refresh(self, view_id: str | None = None) -> None:
        """Reload versions, the active pointer and the history; show `view_id` (default: the active version)."""
        self.versions, problems = self.store.scan()
        self.active = self.store.active()
        warnings = ([self.active.warning] if self.active.warning else []) + [
            f"Ignored unusable saved file: {p}" for p in problems]
        if warnings:
            self.warning.configure(text="\n".join(warnings))
            self.warning.pack(fill="x", padx=12, pady=(4, 0), after=self.active_label.master)
        else:
            self.warning.pack_forget()
        self.active_label.configure(text=f"Active: {self.active.label}")
        ids = [v.id for v in self.versions]
        self.version_choice.configure(values=[version_title(v, self.active.version.id) for v in self.versions])
        target = view_id if view_id in ids else self.active.version.id
        self.base = self.versions[ids.index(target)]
        self.version_choice.current(ids.index(target))
        self._fill(self.base.rules)
        self._history()

    def _fill(self, rules: RuleSet) -> None:
        for f in FIELDS:
            self.vars[f.key].set(form_text(f.key, getattr(rules, f.key)))
        v = self.base
        when = "built into the code" if v.created_at is None else f"saved {v.created_at:%Y-%m-%d %H:%M}"
        self.version_note.configure(text=f"{v.id} · {when} · {v.source}"
                                         + (f" · from {v.parent}" if v.parent else "")
                                         + (f" · imported id {v.imported_from}" if v.imported_from else "")
                                         + f" · {v.note}")
        self.edited()

    def draft(self) -> tuple[RuleSet | None, list[str]]:
        """The form as a RuleSet (None if a field does not parse) and every problem with it."""
        values, errors = {}, []
        for f in FIELDS:
            try:
                values[f.key] = parse_value(f.key, self.vars[f.key].get())
            except RuleError as e:
                errors += e.errors
        if errors:
            return None, errors
        rules = RuleSet(**values)
        return rules, validate(rules)

    @property
    def dirty(self) -> bool:
        return any(self.vars[f.key].get() != form_text(f.key, getattr(self.base.rules, f.key)) for f in FIELDS)

    def edited(self) -> None:
        rules, errors = self.draft()
        changed = self.dirty
        self.dirty_label.configure(text="● Unsaved edits (not active)" if changed else "")
        shown = rules if rules is not None and not errors else self.base.rules
        suffix = "" if shown is rules else f"\n(The form has errors — showing the formulas of {self.base.id}.)"
        for key, lines in formulas(shown).items():
            self.formula_labels[key].configure(text="\n".join("• " + x for x in lines) + suffix)
        self._compare(rules)
        if errors:
            self.status.configure(text="Not valid:\n" + "\n".join("• " + e for e in errors), fg=NEGATIVE)
        elif changed:
            self.status.configure(text="Edits are valid. Save as a new version to keep them; nothing is active until "
                                       "you activate a saved version.", fg=MUTED)
        else:
            self.status.configure(text="", fg=MUTED)

    def _compare(self, draft: RuleSet | None) -> None:
        active = self.active.version
        lines = [f"Active version: {active.id} · {active.hash}"]
        if self.base.id != active.id:
            lines.append(f"Viewing: {self.base.id} · {self.base.hash}")
        if draft is None:
            lines.append("\nThe form has fields that do not parse — fix them to compare.")
        else:
            diffs = compare(active.rules, draft)
            title = "the form (with unsaved edits)" if self.dirty else self.base.id
            if not diffs:
                lines.append(f"\nNo differences between {active.id} and {title}.")
            else:
                lines.append(f"\n{len(diffs)} difference(s): {active.id} → {title}\n")
                lines += [f"  {d.label}: {d.before} → {d.after}" for d in diffs]
        self._set_text(self.compare_text, "\n".join(lines))

    def _history(self) -> None:
        self.table.delete(*self.table.get_children())
        for v in self.versions:
            self.table.insert("", "end", iid=v.id, values=(
                v.id, "built-in" if v.created_at is None else f"{v.created_at:%Y-%m-%d %H:%M}", v.source,
                v.parent or "", v.hash, "●" if v.id == self.active.version.id else "", v.note))
        rows = self.store.history()
        text = "\n".join(f"{r.get('at', '')[:19]}  {r.get('event', ''):<10} {r.get('id', '')}  {r.get('hash', '')}  "
                         f"by {r.get('by', '?')}" + (f"  — {r['note']}" if r.get("note") else "") for r in rows)
        self._set_text(self.log_text, text or "No saves or activations yet — the built-in v1.0 is active.")

    # --- actions -------------------------------------------------------------------------------------------------
    def _say(self, text: str, ok: bool = True) -> None:
        self.status.configure(text=text, fg=POSITIVE if ok else NEGATIVE)

    def choose(self, index: int) -> None:
        if self.dirty:
            self.version_choice.current([v.id for v in self.versions].index(self.base.id))
            self._say("Unsaved edits — save them as a new version or reset them before viewing another version.",
                      False)
            return
        self.base = self.versions[index]
        self._fill(self.base.rules)

    def check(self) -> bool:
        rules, errors = self.draft()
        self.edited()
        if not errors:
            self._say("Valid." + (" Unsaved edits — save as a new version to keep them." if self.dirty else ""))
        return not errors

    def reset(self) -> None:
        """Discard unsaved edits only: the form returns to the viewed saved version; nothing on disk changes."""
        self._fill(self.base.rules)
        self._say(f"Unsaved edits discarded — showing {self.base.id} as saved.")

    def save(self) -> Version | None:
        rules, errors = self.draft()
        if errors:
            self.edited()
            return None
        try:
            version = self.store.save(rules, self.note.get() or "Edited in the Trading Rules window", self.base.id)
        except RuleError as e:
            self._say("Not saved: " + "; ".join(e.errors), False)
            return None
        self.note.set("")
        self.refresh(version.id)
        self._say(f"Saved {version.id} ({version.hash}). It is NOT active — press Activate to use it.")
        self._changed()
        return version

    def activate(self) -> Version | None:
        if self.dirty:
            self._say("Unsaved edits cannot be activated — save them as a new version first (or reset them).", False)
            return None
        try:
            version = self.store.activate(self.base.id)
        except RuleError as e:
            self._say("Not activated: " + "; ".join(e.errors), False)
            return None
        self.refresh(version.id)
        self._say(f"{version.id} is now the active rule set: the next coached candle and every new replay or "
                  "backtest use it. Results already shown keep the version they ran under.")
        self._changed()
        return version

    def export(self) -> Path | None:
        path = self.ask_save(parent=self.top, title=f"Export rulebook {self.base.id}", defaultextension=".json",
                             initialfile=f"xau-rulebook-{self.base.id}.json", filetypes=[("Rulebook JSON", "*.json")])
        if not path:
            return None
        try:
            out = self.store.export(self.base.id, Path(path))
        except (RuleError, OSError) as e:
            self._say(f"Not exported: {e}", False)
            return None
        extra = " (unsaved edits are not included)" if self.dirty else ""
        self._say(f"Exported {self.base.id} to {out}{extra}.")
        return out

    def import_(self) -> Version | None:
        path = self.ask_open(parent=self.top, title="Import a rulebook", filetypes=[("Rulebook JSON", "*.json")])
        if not path:
            return None
        if self.dirty:
            self._say("Unsaved edits — save or reset them before importing.", False)
            return None
        try:
            version = self.store.import_file(Path(path))
        except RuleError as e:
            self._say("Import rejected — nothing changed:\n" + "\n".join("• " + m for m in e.errors), False)
            return None
        self.refresh(version.id)
        self._say(f"Imported as {version.id} ({version.hash}). It is NOT active — review it, then Activate.")
        self._changed()
        return version

    def _changed(self) -> None:
        if self.on_change is not None:
            self.on_change()

    def close(self) -> None:
        self.top.destroy()
