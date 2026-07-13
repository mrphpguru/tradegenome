# PD-001 — Strategy OS: Product Blueprint

> A product discovery artifact. It answers one question: **if TradeGenome were the world's best
> strategy development platform, what would the trader actually experience?** No engineering, no
> schemas, no internals. This is the experience engineering will later build. Existing modules
> (Strategy Lab, Backtest, Forward Test, Library, Versioning, Execution, Journal, Analytics) are
> assumed to exist and are **reused, not redesigned** — surfaced at the right moment, never as
> separate apps the trader must discover.

---

## 1. Product Vision

**"Describe a trading idea in plain words. Leave with a strategy you can trust."**

Every other platform makes a trader choose: learn to code (Pine, Python) or click through a builder
that assumes they already think like a quant. TradeGenome removes the choice. A trader arrives with
a hunch — *"I want to buy Nifty pullbacks in an uptrend"* — and an expert trading mentor walks beside
them until that hunch is a validated, forward-tested strategy they understand and believe. The
product's job is to turn **intuition into evidence**, without turning the trader into an engineer.

---

## 2. Product Principles (the Apple filter)

1. **One idea, one door.** The trader starts with a sentence, not a menu. The first screen asks one
   thing: *what's your idea?*
2. **The mentor carries the complexity.** The trader never learns our vocabulary — no "ruleset," no
   "parameters," no "version numbers." If a word is ours, not theirs, it stays backstage.
3. **Understand before building.** The AI restates the idea in the trader's own terms before it does
   anything. Being understood is the first moment of trust.
4. **Honest, never hype.** Every verdict is a fact. The mentor will say *"this doesn't have an edge"*
   as readily as *"this looks strong."* We are the trader's honest friend, not a salesman.
5. **Never start from zero.** If someone has already tested something similar, we show it. The trader
   can learn from — or build on — what's already proven.
6. **Trust compounds step by step.** Idea → history (backtest) → live proof (forward test) → real
   results (journal). Each step earns a little more belief. We never skip to "trust me."
7. **The trader always knows where they are.** One visible ladder from *idea* to *ready to trade*.
   No trader is ever lost in a workflow.
8. **If a screen makes them think, cut it.** Screens exist to help a trader *decide*, not to expose
   our machinery. A screen that only exists because of how we built it does not ship.

---

## 3. Target User Personas

**Primary — "The Feel Trader."** Trades discretionarily on MCX/NSE, has strong instincts and years of
screen time, but no way to know if a specific instinct actually has an edge. Not technical; will
never write code. Wants: *"Tell me honestly if my idea works, and help me make it repeatable."*

**Secondary — "The Aspiring Systematic Trader."** Wants rules and consistency but is blocked by the
coding wall. Has tried TradingView/Pine and bounced off. Wants: *"Give me structure without making me
a programmer."*

**Tertiary — "The Learner."** Newer, full of hunches, eager to improve. Needs education woven into the
flow, not a separate course. Wants: *"Help me turn my hunches into good habits and understand why."*

All three share one job-to-be-done: **turn a trading idea into something I can trust and act on —
without becoming a quant.**

---

## 4. The Complete User Journey (idea → ready → improving)

One continuous, guided conversation. The trader never "switches tools"; the tools appear when needed.

1. **Arrive.** A calm front door, not a dashboard. One prompt: *"What's your trading idea?"*
2. **Describe.** The trader types freely, in their own words. No syntax, no dropdowns.
3. **Be understood.** The mentor restates the idea back, in trading language, and names the 1–2 gaps
   it needs filled. (Not a form — a conversation.)
4. **Compare.** *"Traders here have tested a few similar ideas — one worked well on Nifty. Want to see
   them before we build yours?"* (Reuses the **Library**.) Start fresh, or fork a proven one.
5. **Co-build.** As they talk, the strategy takes shape on screen in plain language — entry, exit,
   risk. The trader watches it assemble and can nudge any part. (Reuses the **Strategy Lab** builder,
   presented conversationally.)
6. **Review.** The whole strategy shown as one sentence the trader can read aloud. *"Is this your
   idea?"* They confirm or adjust. Their intent is preserved exactly.
7. **See the history (Backtest).** *"Here's how this would have done."* Results in plain language,
   honestly — including *when it works and when it doesn't*. (Reuses **Backtesting**.)
8. **Decide together.** A clear verdict — *promising / needs work / no edge* — with the mentor
   interpreting the numbers so the trader never faces raw stats alone.
9. **Prove it forward (Forward Test).** *"History isn't a promise. Let's watch it on live markets,
   with no money at risk."* The trader watches it run in real time. (Reuses **Forward Testing**.)
10. **Graduate to "Ready."** When forward results hold up, the strategy earns a **Ready** badge and
    joins the trader's playbook.
11. **Take it live.** The Ready strategy quietly informs the trader's daily trading and gets logged
    as they use it. (Reuses **Execution + Journal**.)
12. **Learn from reality.** TradeGenome compares live results to the backtest and tells the truth:
    *"Your live win rate is running below the test — here's the likely reason."* (Reuses **Analytics**.)
13. **Improve.** The mentor proposes a refinement; the trader accepts; a new, better version is born —
    and the loop begins again. (Reuses **Versioning**.)

The arc: **hunch → understood → compared → built → reviewed → tested → proven → trusted → traded →
learned → improved.**

---

## 5. Screen-by-Screen Experience

Each screen earns its place by helping the trader *decide*. Nine moments carry the entire product.

**5.1 The Idea Door.** *Why it exists:* to make starting effortless and singular. *Decision:* none yet
— just "begin." *Value:* zero intimidation; one text box, one thumb-tap. The whole platform hides
behind a single invitation.

**5.2 The Mentor Conversation.** *Why:* to understand the idea and fill only the essential gaps.
*Decision:* "does the mentor get me?" and answering its 1–2 questions. *Value:* the trader feels heard
before any work happens; complexity is absorbed by dialogue, not dumped as a form.

**5.3 The Compare Moment.** *Why:* so no one reinvents a wheel that's already been validated.
*Decision:* start fresh, or fork a proven strategy. *Value:* instant leverage on community-tested
edges; the trader learns the landscape without a research project.

**5.4 The Strategy Canvas.** *Why:* to let the trader *see* their idea become concrete and adjust it.
*Decision:* "is each piece right?" *Value:* the abstract becomes tangible, in their language — the
"oh, that's exactly what I meant" moment. (This is the existing Lab builder, worn as a conversation.)

**5.5 The Review Card.** *Why:* to confirm intent in one readable sentence before any testing.
*Decision:* "yes, this is my idea" or "change this." *Value:* certainty that the machine understood
them — the contract between trader and mentor.

**5.6 The Backtest Verdict.** *Why:* to turn a belief into evidence, honestly. *Decision:* "is this
worth pursuing?" *Value:* the first hit of truth — win rate, expectancy, sample size, and *the
conditions it likes and dislikes* — narrated by the mentor, never raw.

**5.7 The Forward-Test Watch.** *Why:* to earn real trust with live (paper) proof. *Decision:* "do I
believe this enough to trade it?" *Value:* watching the idea work on today's market, live, converts
statistical trust into felt trust.

**5.8 The Strategy Home.** *Why:* so a strategy has a single, living place with an obvious status.
*Decision:* "where is this on the road to Ready, and what's next?" *Value:* the trader is never lost;
the status ladder (Draft → Reviewed → Backtested → Forward-tested → Ready → Live → Improving) is always
visible and always honest.

**5.9 The Improvement Nudge.** *Why:* to close the loop between testing and reality. *Decision:*
"accept a proposed refinement?" *Value:* the strategy gets better with use; the trader grows with it.

Everything else in the current product (Lab tabs, backtest configuration, library internals, version
lists) lives *behind* these nine moments and appears only when a moment calls for it.

---

## 6. AI Conversation Flow — the mentor, not a generator

The AI is an experienced trader sitting beside the user. It **guides**; it never replaces the trader's
judgment. Its behaviors:

- **Reflects first.** Always restates the idea before acting: *"So — buy Nifty on a pullback to the 20
  EMA, but only while the trend is up. Have I got that right?"*
- **Asks the minimum.** Only the gaps that block building: *"Two things before I can build this: how do
  you decide the trend is up, and where do you get out?"* Never an interrogation.
- **Offers, doesn't order.** *"I've seen three similar pullback strategies here. One did well on Nifty.
  Want to compare before we build yours?"*
- **Educates just-in-time.** A one-line micro-lesson only when relevant: *"A pullback to a moving
  average tends to work better in trending markets than choppy ones — worth keeping in mind."*
- **Interprets honestly.** *"This has a small but real edge — about +0.4R per trade over 140 trades.
  It shines in trending months and struggles in chop. It's promising, not a sure thing."* And when
  warranted: *"I don't see an edge here. Want to try tightening the entry, or explore a different
  idea?"*
- **Never oversells, never predicts, never instructs the trade.** It reports what is true and hands the
  decision back to the trader. (This matches TradeGenome's standing voice: descriptive, honest, no
  hype, no "you should.")

**Conversation shape:** Understand → Clarify (min) → Offer to compare → Co-build → Confirm intent →
Test → Interpret → Guide next step. Short turns. The trader always speaks last before anything is
built or tested.

---

## 7. Strategy Creation Flow

1. **Idea in words.** Free text. ("Buy Nifty pullbacks to the 20 EMA in an uptrend, exit at 1.5R.")
2. **Mentor reflects + asks the 1–2 essentials.** Trend definition; exit; risk if missing.
3. **Optional compare** with proven strategies (fork or fresh).
4. **Live assembly.** The strategy appears in plain language as they answer; every piece is editable.
5. **One-sentence review + confirm.** Intent locked.
6. **Named + saved** into the trader's playbook at status *Reviewed*.

The trader experiences authorship — *"I made this"* — while the mentor did the heavy lifting of turning
words into a testable strategy. No jargon crosses the screen.

---

## 8. Research Experience (surfacing the Library)

Research is not a destination the trader visits; it's a **moment the mentor opens** at exactly the
right time — right after the idea is understood, before building. *"Others have tested this shape of
idea. Here's what happened."* The trader can:

- **Peek** at how similar strategies performed (honest results, plain language).
- **Fork** a proven one as a head start, then make it theirs.
- **Ignore** and build fresh.

Value: a trader who has never heard of a "strategy library" gets its full benefit — standing on tested
work instead of starting cold — without a research chore. The Library exists; here it simply *arrives
when it's useful.*

---

## 9. Validation Experience (the verdict)

Validation is the emotional heart of the product: the moment a belief meets evidence. The experience
is a **verdict, narrated** — never a spreadsheet.

- A single, honest status: **promising · needs work · no edge.**
- The mentor's plain-language read: the edge (or lack of it), the sample size, *the conditions it
  likes and dislikes*, and the biggest risk.
- A clear next step, always as options: *"tighten the entry," "test on a second instrument," "explore a
  different exit,"* or *"forward test it."*

The trader never interprets raw statistics alone, and never feels judged — the mentor is on their side,
telling the truth so they can decide well.

---

## 10. Backtest Experience

*Why the trader is here:* "would this have worked?" The experience: press nothing complicated — the
mentor runs it and returns with a story. What the trader sees:

- **The headline:** does it have an edge, in one line.
- **The shape of it:** how often it wins, how much it makes when right vs. loses when wrong, over how
  many trades (so the trader feels the reliability of the number).
- **The honest caveat:** the market conditions where it works and where it breaks — the thing most
  platforms hide.

No parameter panels, no optimization rabbit holes up front. Depth is available if the trader asks, but
the default is a clear, trustworthy answer. (Reuses the existing backtest engine.)

---

## 11. Forward Test Experience

*Why the trader is here:* "history convinced me a little — now show me it's real." The experience is a
**live watch**: the strategy runs on today's market with no money at risk, and the trader can glance in
and see it working — signals firing, hypothetical trades opening and closing, running result vs. the
backtest's promise. The mentor checks in: *"Two weeks in, it's tracking the backtest closely — trust is
building."* This is where belief becomes felt, not just argued. (Reuses forward testing.)

---

## 12. Deployment Experience (from proven to part of my trading)

When a strategy is **Ready**, deployment is not a scary "go live" button — it's a graduation into the
trader's playbook. The Ready strategy quietly informs day-to-day trading: it tells the trader when its
conditions are lining up, and every time they act on it, it's logged automatically. The trader stays in
control — TradeGenome assists and records; it never trades behind their back. (Reuses Execution +
Journal and the existing daily loop.) The felt value: *"my tested idea now shows up exactly when it
matters, and remembers everything I do with it."*

---

## 13. Continuous Improvement Experience (the loop closes)

A strategy is alive, not archived. As the trader uses it, TradeGenome watches reality and tells the
truth: *"Live, this is running about 8% below its backtest — mostly on entries you skipped in choppy
sessions."* Then the mentor offers a concrete improvement: *"Want to try only taking it in trending
sessions? I'll test that and show you."* Accept, and a new, better version is born — cleanly, without
the trader managing "versions." The loop — **idea → validated → traded → learned → improved** — is the
compounding engine that makes a trader (and their edge) better over time. (Reuses Analytics +
Versioning.)

---

## 14. Reused vs. New (the honest inventory)

**Reused as-is (surfaced at the right beat, never redesigned):** Strategy Lab (the co-build canvas),
Backtesting, Forward Testing, Strategy Library (the compare moment), Strategy Versioning (invisible to
the trader), Execution + Journal (deployment), Analytics (continuous improvement).

**New *user-facing* capabilities actually required — only five:**
1. **The Idea Door** — a single natural-language front door ("what's your idea?").
2. **The AI Mentor** — the conversational guide that understands the idea, clarifies the minimum,
   compares, co-builds, and *interprets results honestly*. This is the product's soul.
3. **Just-in-time education** — one-line micro-lessons surfaced only when relevant.
4. **The Verdict** — plain-language, honest validation status that replaces raw stats.
5. **The Status Ladder** — one always-visible progression from *idea* to *Ready* to *Improving*, so the
   trader is never lost.

Everything else is orchestration of what we already own.

---

## 15. Success Criteria — answered

- **What is the trader trying to accomplish?** Turn a trading idea into a strategy they can trust and
  act on, without becoming a quant.
- **What does the trader see first?** One calm invitation: *"What's your trading idea?"* Nothing else.
- **Why would a trader choose TradeGenome over every other platform?** Because they can *just describe
  their idea* and an honest expert takes them all the way to a forward-tested edge — no code, no
  quant-speak, and a straight answer about whether it actually works.
- **What makes the experience unforgettable?** The moment the mentor says *"I understand your idea, but
  I need two more things"* — and minutes later shows them, honestly and with proof, that their gut
  feeling does (or doesn't) have an edge. A vague hunch becomes a trustworthy strategy in one sitting.
- **Which existing modules are reused?** Lab, Backtest, Forward Test, Library, Versioning, Execution,
  Journal, Analytics — all of them, surfaced through the journey rather than as separate destinations.
- **Which new user-facing capabilities are actually required?** Five: the Idea Door, the AI Mentor,
  just-in-time education, the Verdict, and the Status Ladder.

---

*This is the product. Engineering builds it next. Nothing here dictates how — only what the trader
must feel: understood, guided, and told the truth, from "I have an idea" to "I have an edge."*
