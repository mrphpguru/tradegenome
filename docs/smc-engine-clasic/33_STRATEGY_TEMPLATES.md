# 33 · Strategy Templates

A **Template** is a Playbook with its parameters bound — the one-click bridge from an abstract named
pattern to a deployable strategy. It turns "Strategy Factory → blank canvas" into "Template →
parameters → Deploy."

> Playbook (`32`) = the pattern. **Template = the pattern pinned to an instrument, timeframe, style
> and risk sizing.** Strategy = the deployed, user-owned instance.

## 1 · What a Template binds

A Playbook is deliberately abstract ("Bullish Breaker Retest"). A Template resolves it into something
runnable by binding the parameters the Playbook exposes:

```
Template: "Liquidity Grab · Scalping · NIFTY · 5m"
  playbook:     "Bullish Liquidity Grab"     @ playbook_version
  instrument:   NIFTY
  timeframe:    m5
  style:        scalping
  risk_model:   fixed 0.5% risk; 1.5R target; stop below swept low
  session:      NSE 09:20–15:00
  params:       { sweep_lookback: 20, min_displacement_atr: 1.2 }   # playbook-declared knobs
```

Every knob is one the Playbook declared; a Template cannot invent behavior the Playbook didn't
define. This keeps Templates safe and comparable.

## 2 · The deploy flow (reuses shipped infrastructure)

```
Browse Playbook → pick/adjust Template → Deploy
                                            │
                                            ▼
                    clone into Strategy Factory / Library  (existing spine)
                                            │
                                            ▼
                    user-owned Strategy → Lab → Backtest → Forward → Deploy
```

A Template maps **directly onto the Strategy Library's existing clone→lab flow.** In fact a Template
*is* a generated Library entry: the Library already does "browse → study → clone → deploy," and its
`cloned_from_id` provenance, reference backtests and capability tiers apply unchanged. Templates are
the Playbook-generated population of that catalog — no new deploy machinery.

## 3 · Templates vs the hand-built path

Both remain — same "one model, two ceremonies" stance the Strategy Lab already took:

- **Template path (guided):** start from a proven pattern, bind parameters, deploy. The default for
  most users.
- **Blank / builder path (expert):** compose conditions directly in the Lab. Unchanged.

A Template is the fast lane; the builder is the workshop. A Template can always be "ejected" into the
builder for full customization (it clones into an editable Strategy, exactly like a Library clone).

## 4 · Parameter model

- Parameters are **declared by the Playbook**, with types, ranges and defaults — so a Template is
  validated against its Playbook and two Templates of the same Playbook are directly comparable.
- Binding a parameter never changes the pattern's *logic*, only its *instantiation* — which is what
  lets marketplace stats aggregate across Templates of a Playbook meaningfully (`34`).

## 5 · Determinism, versioning, provenance

- A Template pins `playbook_version` + provider versions; its backtest is reproducible.
- A Template records the Playbook it derived from (provenance), so the marketplace can roll up
  "strategies deployed from this Playbook" across all its Templates.
- Editing a Template is a new Template version; deployed strategies keep the version they were built
  from.

## 6 · Why Templates matter

- **Time-to-first-strategy collapses** from "assemble primitives correctly" to "pick and deploy."
- **Comparability:** Templates of one Playbook differ only by parameters, so their computed results
  are apples-to-apples — the basis for honest marketplace ranking.
- **Distribution unit:** a Template is the concrete, shareable, deployable artifact users exchange in
  the Community (`34`), while the Playbook is the pattern it instantiates.
