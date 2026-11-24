<?php

/*
| Exchange trading holidays (owner 24 Nov 2026: Guru Nanak Jayanti found capture storing frozen boards and the Feed
| Guard calling a closed market a fault). One place for every reader: MarketSession (capture, Candle monitor, the Feed
| Guard through market:feed-plan, the pre-open readiness check).
|
| Per date and venue: 'closed' (no session), 'evening' (MCX: the morning session 09:00–17:00 is shut, the evening
| session from 17:00 trades), 'morning' (MCX: only the morning session to 17:00). A date not listed trades normally.
| Venues: nse (NSE + BSE equity/index F&O), mcx. Sources: NSE circular FAOP71777 (2026 holidays), MCX circular
| MCX/TRD/636/2025 (15 Dec 2025). Add the next year's list from the exchanges' December circulars (TODO).
*/
return [
    'evening_open' => '17:00',
    'morning_close' => '17:00',
    'days' => [
        '2026-11-24' => ['name' => 'Guru Nanak Jayanti (Prakash Gurpurb)', 'nse' => 'closed', 'mcx' => 'evening'],
        '2026-12-25' => ['name' => 'Christmas', 'nse' => 'closed', 'mcx' => 'closed'],
    ],
];
