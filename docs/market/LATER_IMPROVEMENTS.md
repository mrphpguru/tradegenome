# LATER_IMPROVEMENTS.md

## Liquidity

- [ ] Add visual icons/colors for liquidity types
      Example:
      🔴 Call Wall
      🟢 Put Wall
      🔵 Swing High
      🟡 FVG

- [ ] Convert distance into trader-friendly categories
      Near / Medium / Far
      while retaining raw values in Developer Facts.

- [ ] Display Liquidity Strength as:
      High
      (score 1.00)
      instead of "High · 1.00"

## Option Structure

- [ ] Improve Defender display.
      Instead of:
      "Call defending · Put defending"

      Display:
      Balanced
      Call Strong
      Put Strong

- [ ] Implement IV Rank after sufficient historical IV is available.

- [ ] Implement Dealer Bias using Greeks.

## Price Structure

- [ ] Convert Trend Strength into trader-friendly labels
      Weak
      Moderate
      Strong

      Keep raw consecutive-count in Developer Facts.

## General UI

- [ ] Add icons where they improve scan speed.

- [ ] Add drill-down support for every metric.

- [ ] Keep raw engine outputs available under Developer Facts.

- [ ] Never replace factual values with opinions.

## Needs improvement later (not now)

Call defending · Put defending should become a more readable status, e.g. "Balanced", "Call Strong", "Put Strong", while keeping raw data in Developer Facts.
IV Rank can stay -- until historical IV is available.
Dealer Bias can stay -- until the Greeks integration is complete.

Do not spend time polishing these yet.


## One small observation from the screenshot:

Trend Strength = 1 consecutive bearish is technically correct but not trader-friendly. Later we'll convert it to something like Weak / Moderate / Strong while keeping the raw value in Developer Facts. Don't change it now.


## Small Product Notes (Added to Backlog)
Evidence
 Add evidence strength levels (Weak / Moderate / Strong).

 Make Buyers/Sellers explainable.
Example:

Buyers
Demand at 24,154.30 (Swing Low)

Click
↓


Reason
- Swing Low
- Liquidity Pool
- Buyers absorbed selling
 Confidence should become color coded
🟢 High
🟡 Medium
🔴 Low

 Show disagreement source.
Instead of:

Low - 2 reads disagree

Eventually:

Low

Structure : Bullish
Options   : Bearish

Conflict detected

This is much more actionable.

## Small backlog items (don't implement now)
Market Summary
 Replace "--" with proper status once Market State Engine is active.
 Volatility should later derive from ATR/IV regime.
 Add confidence badge beside Overall Market Health.
 Allow clicking Overall Market Health to open the Evidence card.