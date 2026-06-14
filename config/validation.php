<?php

return [
    /*
     | FT-1 forward tests. When enabled, the scheduler captures a daily snapshot for every
     | active forward test after the market close. Dormant by default — forward testing is
     | only as live as the candle feed (see docs/FT-1_FORWARD_TEST_ENGINE.md, risk 1).
     */
    'forward_auto_advance' => (bool) env('FORWARD_AUTO_ADVANCE', false),
];
