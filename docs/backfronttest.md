Approved with one adjustment.

Keep Position Management and Risk Management separate.

Do not bake fixed_lots into the permanent model.

PositionPlan should own:

* Entry allocation
* Exit allocation
* Overlays

Leave a future extension point for risk sizing.

For M1 implement only:

* Single partial target
* Remainder runner
* Signal-based runner exit
* Backtest leg accounting
* Wizard Position Management section
* Backtest leg breakdown

Do not implement:

* Multiple targets
* ATR targets
* Breakeven
* Trailing stops
* Scale-in
* Pyramiding
* Averaging down
* Dynamic risk sizing
* Options structures

Keep this as a one-sprint feature.

After M1, return immediately to completing the operational loop:

Deploy → Watch → Pause → Kill.

Do not expand Position Management beyond the approved scope.
