We need to pause implementation and perform an architecture review of Strategy Lab.

## Context

While trying to encode my own EMA strategy, I discovered something important.

I am the product owner and a developer, yet I struggled to express my own strategy using the current Rules page.

That is a serious product signal.

This is not a request to redesign everything from scratch.

Instead, I want an objective architecture review.

## Your task

Review the current Strategy Lab architecture and answer one question:

**Is the current Rule Authoring model the correct abstraction for discretionary trading strategies?**

Do not assume it is.

Challenge the design if necessary.

## What I want

Create a document with the following sections.

### 1. Current Architecture Assessment

Evaluate every major part of Strategy Lab.

For each component state:

* Keep
* Modify
* Replace

and explain why.

For example:

| Component       | Keep | Modify | Replace | Reason |
| --------------- | ---- | ------ | ------- | ------ |
| Strategy Intent |      |        |         |        |
| Thesis          |      |        |         |        |
| Rules Authoring |      |        |         |        |
| Rule DSL        |      |        |         |        |
| Rule Engine     |      |        |         |        |
| Backtest Engine |      |        |         |        |
| Verdict Engine  |      |        |         |        |

The goal is to understand what is reusable.

I do NOT want unnecessary rewrites.

---

### 2. Root Cause Analysis

Explain why the following strategy is difficult to express.

Short NIFTY

5-minute timeframe

EMA 5

Wait until one or more candles close without touching EMA.

Continue waiting.

The first rejection candle appears.

The next candle must be red and close below the rejection candle low.

Enter short.

Stop = previous candle high.

Target = 1:6.

Identify whether the problem is:

* UI
* DSL
* Rule engine
* Domain model
* Missing primitives
* Or something else.

---

### 3. Canonical Strategy Model

Do not start from the current Rules page.

Instead ask:

"What is the fundamental model of a trading strategy?"

Should the source of truth be:

* Boolean rules?
* Sequential process?
* State machine?
* Graph?
* Something else?

Justify your recommendation.

Remember that TradeGenome must eventually support:

* discretionary strategies
* systematic strategies
* options strategies
* multi-timeframe strategies
* AI-generated strategies

The model should be flexible enough for all of them.

---

### 4. Migration Strategy

Assume we already have months of work invested.

Design an incremental migration.

I do NOT want a rewrite.

Show:

* what remains unchanged
* what gets extended
* what gets deprecated
* what is introduced

The goal is to preserve as much work as possible.

---

### 5. Final Recommendation

Answer these questions directly.

1. Was the original Strategy Lab direction fundamentally correct?
2. Which assumptions were correct?
3. Which assumptions were wrong?
4. What is the smallest architectural change that unlocks discretionary trading strategies?
5. If you were starting implementation next week, what would you build first?

## Constraints

* No code.
* No implementation.
* Think like a product architect.
* Preserve existing investment wherever possible.
* Prefer evolutionary architecture over revolutionary redesign.
