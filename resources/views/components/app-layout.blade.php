@php
    $user = auth()->user();
    $initials = collect(explode(' ', trim($user->name ?? 'U')))
        ->take(2)
        ->map(fn ($p) => mb_strtoupper(mb_substr($p, 0, 1)))
        ->implode('');

    $navGroups = [
        [
            'label' => 'Strategy OS',
            'items' => [
                [
                    'label'  => 'Strategy OS',
                    'href'   => route('strategy-os'),
                    'active' => request()->routeIs('strategy-os'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M12 3v1.5m6.364 1.136-1.06 1.06M21 12h-1.5M6.697 6.697l-1.06-1.06M4.5 12H3m6.257 6h5.486M9.75 21h4.5M8.5 15.5a5.5 5.5 0 1 1 7 0c-.86.7-1.5 1.35-1.5 2.5h-4c0-1.15-.64-1.8-1.5-2.5Z"/>',
                ],
            ],
        ],
        [
            'label' => 'Trader OS',
            'items' => [
                [
                    'label'  => 'Trader Operating System (Preview)',
                    'href'   => route('trader-os'),
                    'active' => request()->routeIs('trader-os'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M3.75 3.75h6.5v6.5h-6.5zM13.75 3.75h6.5v6.5h-6.5zM3.75 13.75h6.5v6.5h-6.5zM13.75 13.75h6.5v6.5h-6.5z"/>',
                ],
            ],
        ],
        [
            'label' => 'Overview',
            'items' => [
                [
                    'label'  => 'Dashboard',
                    'href'   => route('dashboard'),
                    'active' => request()->routeIs('dashboard'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M3.75 12 12 4.5l8.25 7.5M5.25 10.5V19a1 1 0 0 0 1 1h3.5v-5.25A1.25 1.25 0 0 1 11 13.5h2a1.25 1.25 0 0 1 1.25 1.25V20h3.5a1 1 0 0 0 1-1v-8.5"/>',
                ],
            ],
        ],
        [
            'label' => 'Labs',
            'items' => [
                [
                    'label'  => 'Strategy Compiler (Labs)',
                    'href'   => route('labs.strategy-compiler'),
                    'active' => request()->routeIs('labs.strategy-compiler'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M9.75 3.104v5.714a2.25 2.25 0 0 1-.659 1.591L5 14.5M9.75 3.104c-.251.023-.501.05-.75.082m.75-.082a24.301 24.301 0 0 1 4.5 0m0 0v5.714a2.25 2.25 0 0 0 .659 1.591L19 14.5M14.25 3.104c.251.023.501.05.75.082M19 14.5l1.36 1.36A2.25 2.25 0 0 1 18.77 20H5.23a2.25 2.25 0 0 1-1.59-4.14L5 14.5m14 0-4-1.5H9l-4 1.5"/>',
                ],
            ],
        ],
        [
            'label' => 'Daily Loop',
            'items' => [
                [
                    'label'  => 'Today',
                    'href'   => route('today'),
                    'active' => request()->routeIs('today'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2M9 5a2 2 0 0 0 2 2h2a2 2 0 0 0 2-2M9 5a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2m-6 9 2 2 4-4"/>',
                ],
                [
                    'label'  => 'Calendar',
                    'href'   => route('calendar'),
                    'active' => request()->routeIs('calendar'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M6.75 3v2.25M17.25 3v2.25M3.75 8.25h16.5M4.5 6h15a1.5 1.5 0 0 1 1.5 1.5v12a1.5 1.5 0 0 1-1.5 1.5h-15A1.5 1.5 0 0 1 3 19.5v-12A1.5 1.5 0 0 1 4.5 6Z"/>',
                ],
                [
                    'label'  => 'Account',
                    'href'   => route('account'),
                    'active' => request()->routeIs('account'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M3.75 7.5A2.25 2.25 0 0 1 6 5.25h12A2.25 2.25 0 0 1 20.25 7.5v9A2.25 2.25 0 0 1 18 18.75H6A2.25 2.25 0 0 1 3.75 16.5v-9Z M20.25 10.5h-4.5a1.5 1.5 0 0 0 0 3h4.5"/>',
                ],
                [
                    'label'  => 'Connections',
                    'href'   => route('connections'),
                    'active' => request()->routeIs('connections'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M15.75 5.25a3 3 0 0 1 3 3m3 0a6 6 0 0 1-7.03 5.91c-.57-.1-1.17.03-1.58.44L11.25 17.5H9v2.25H6.75V22H3v-3.37c0-.6.24-1.17.66-1.59l5.1-5.1c.41-.41.54-1.01.44-1.58A6 6 0 1 1 21.75 8.25Z"/>',
                ],
                [
                    'label'  => 'Auto trade',
                    'href'   => route('auto-trade'),
                    'active' => request()->routeIs('auto-trade'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M10.5 6h9.75M10.5 6a1.5 1.5 0 1 1-3 0m3 0a1.5 1.5 0 1 0-3 0M3.75 6H7.5m3 12h9.75m-9.75 0a1.5 1.5 0 0 1-3 0m3 0a1.5 1.5 0 0 0-3 0m-3.75 0H7.5m9-6h3.75m-3.75 0a1.5 1.5 0 0 1-3 0m3 0a1.5 1.5 0 0 0-3 0m-9.75 0h9.75"/>',
                ],
            ],
        ],
        [
            'label' => 'Strategy Lab',
            'items' => [
                [
                    'label'  => 'Strategy Library',
                    'href'   => route('library.home'),
                    'active' => request()->routeIs('library.*'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M4 5.5A1.5 1.5 0 0 1 5.5 4H9a1.5 1.5 0 0 1 1.5 1.5V18a1.5 1.5 0 0 0-1.5-1.5H5.5A1.5 1.5 0 0 1 4 15V5.5zM20 5.5A1.5 1.5 0 0 0 18.5 4H15a1.5 1.5 0 0 0-1.5 1.5V18a1.5 1.5 0 0 1 1.5-1.5h3.5A1.5 1.5 0 0 0 20 15V5.5z"/>',
                ],
                [
                    'label'  => 'Strategy Lab',
                    'href'   => route('lab.home'),
                    'active' => request()->routeIs('lab.*'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M9.75 3v6.75L4.6 18.45A1.5 1.5 0 0 0 5.9 20.7h12.2a1.5 1.5 0 0 0 1.3-2.25L14.25 9.75V3M8.25 3h7.5M7.4 14.25h9.2"/>',
                ],
                [
                    'label'  => 'Truth Lab (public)',
                    'href'   => route('publiclab.home'),
                    'active' => request()->routeIs('publiclab.*'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18zM3.6 9h16.8M3.6 15h16.8M12 3a14 14 0 0 1 0 18M12 3a14 14 0 0 0 0 18"/>',
                ],
                [
                    'label'  => 'Lab comments',
                    'href'   => route('system.lab-comments'),
                    'active' => request()->routeIs('system.lab-comments'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M7.5 8.25h9m-9 3h6M4.5 19.5l3-3h10.5a1.5 1.5 0 0 0 1.5-1.5V6a1.5 1.5 0 0 0-1.5-1.5H6A1.5 1.5 0 0 0 4.5 6v13.5z"/>',
                ],
                [
                    'label'  => 'Lab stats',
                    'href'   => route('system.lab-stats'),
                    'active' => request()->routeIs('system.lab-stats'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M4.5 19.5V10.5m5 9V4.5m5 15v-6m5 6V8.25"/>',
                ],
                [
                    'label'  => 'Lab corrections',
                    'href'   => route('system.lab-corrections'),
                    'active' => request()->routeIs('system.lab-corrections'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M4.5 21V4.5m0 0h11.25l-1.5 3.75 1.5 3.75H4.5"/>',
                ],
                [
                    'label'  => 'Lab test requests',
                    'href'   => route('system.lab-requests'),
                    'active' => request()->routeIs('system.lab-requests'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M9 12h6m-6 4h6M7.5 3.75h9A1.5 1.5 0 0 1 18 5.25v13.5a1.5 1.5 0 0 1-1.5 1.5h-9A1.5 1.5 0 0 1 6 18.75V5.25a1.5 1.5 0 0 1 1.5-1.5zM9 8h6"/>',
                ],
                [
                    'label'  => 'Lab weekly post',
                    'href'   => route('system.lab-weekly'),
                    'active' => request()->routeIs('system.lab-weekly'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M6.75 3v2.25M17.25 3v2.25M3.75 8.25h16.5M5.25 5.25h13.5a1.5 1.5 0 0 1 1.5 1.5v12a1.5 1.5 0 0 1-1.5 1.5H5.25a1.5 1.5 0 0 1-1.5-1.5v-12a1.5 1.5 0 0 1 1.5-1.5z"/>',
                ],
            ],
        ],
        [
            'label' => 'Trading',
            'items' => [
                [
                    'label'  => 'Strategies',
                    'href'   => route('strategies.index'),
                    'active' => request()->routeIs('strategies.*'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M3.75 18.75 9 13.5l3 3 7.5-7.5M14.25 9h5.25v5.25"/>',
                ],
                [
                    'label'  => 'Executions',
                    'href'   => route('executions.index'),
                    'active' => request()->routeIs('executions.*'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M13 4.5 5 13.5h6.5L11 19.5l8-9h-6.5l.5-6Z"/>',
                ],
            ],
        ],
        [
            'label' => 'Markets',
            'items' => [
                [
                    'label'  => 'Markets',
                    'href'   => route('markets'),
                    'active' => request()->routeIs('markets'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M3 17l5-5 3 3 4-6 3 4M4 21h16"/>',
                ],
                [
                    'label'  => 'Cockpit',
                    'href'   => route('cockpit'),
                    'active' => request()->routeIs('cockpit'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M3.75 3v18M3.75 9h12.5l-2 3 2 3H3.75"/>',
                ],
                [
                    'label'  => 'Option History',
                    'href'   => route('option-history'),
                    'active' => request()->routeIs('option-history'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M3.75 3v16.5h16.5M7.5 15l3-4 3 2 4.5-6"/>',
                ],
                [
                    'label'  => 'Options Analyst',
                    'href'   => route('analyst'),
                    'active' => request()->routeIs('analyst'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18Zm0 5v4l2.5 2.5"/>',
                ],
                [
                    'label'  => 'Option Chain',
                    'href'   => route('option-chain'),
                    'active' => request()->routeIs('option-chain'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M3.75 4.5h16.5M3.75 9h16.5M3.75 13.5h16.5M3.75 18h16.5M9 4.5v13.5M15 4.5v13.5"/>',
                ],
                [
                    'label'  => 'Evidence Card',
                    'href'   => route('evidence'),
                    'active' => request()->routeIs('evidence'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M4.5 4.5h15v15h-15zM8 9h8M8 12.5h8M8 16h5"/>',
                ],
            ],
        ],
        [
            'label' => 'OI Terminal',
            'collapsible' => true,
            'items' => [
                [
                    'label'  => 'OI Terminal',
                    'href'   => route('oi-terminal'),
                    'active' => request()->routeIs('oi-terminal') && ! request()->routeIs('oi-terminal.replay'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M3.75 4.5h16.5v15H3.75zM3.75 9h16.5M8.25 13.5h7.5M8.25 16.5h4.5"/>',
                ],
                [
                    'label'  => 'OI Replay',
                    'href'   => route('oi-terminal.replay'),
                    'active' => request()->routeIs('oi-terminal.replay'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M8.25 5.25v13.5l9-6.75-9-6.75zM4.5 5.25v13.5"/>',
                ],
                [
                    'label'  => 'Price Terminal',
                    'href'   => route('price-terminal'),
                    'active' => request()->routeIs('price-terminal'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M3.75 19.5h16.5M6 16.5V9m4 7.5V5.25m4 11.25v-6m4 6V7.5"/>',
                ],
                [
                    'label'  => 'Pattern Library',
                    'href'   => route('oi-terminal.patterns'),
                    'active' => request()->routeIs('oi-terminal.patterns'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M3.75 6h16.5M3.75 12h16.5M3.75 18h16.5M7.5 3v18"/>',
                ],
                [
                    'label'  => 'Commentary Accuracy',
                    'href'   => route('oi-terminal.validation'),
                    'active' => request()->routeIs('oi-terminal.validation'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="m4.5 12.75 6 6 9-13.5"/>',
                ],
                [
                    'label'  => 'Research Scorecard',
                    'href'   => route('oi-terminal.research'),
                    'active' => request()->routeIs('oi-terminal.research'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M9 12.75 11.25 15 15 9.75M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z"/>',
                ],
            ],
        ],
        [
            'label' => 'Market Data',
            'collapsible' => true,
            'items' => [
                [
                    'label'  => 'Operations Center',
                    'href'   => route('market-data.ops'),
                    'active' => request()->routeIs('market-data.ops'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M10.5 6a1.5 1.5 0 0 1 3 0v.4a6 6 0 0 1 1.8.75l.3-.3a1.5 1.5 0 0 1 2.1 2.1l-.3.3a6 6 0 0 1 .75 1.8h.4a1.5 1.5 0 0 1 0 3h-.4a6 6 0 0 1-.75 1.8l.3.3a1.5 1.5 0 0 1-2.1 2.1l-.3-.3a6 6 0 0 1-1.8.75v.4a1.5 1.5 0 0 1-3 0v-.4a6 6 0 0 1-1.8-.75l-.3.3a1.5 1.5 0 0 1-2.1-2.1l.3-.3a6 6 0 0 1-.75-1.8H6a1.5 1.5 0 0 1 0-3h.4a6 6 0 0 1 .75-1.8l-.3-.3a1.5 1.5 0 0 1 2.1-2.1l.3.3a6 6 0 0 1 1.8-.75V6ZM12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6Z"/>',
                ],
                [
                    'label'  => 'Candle Monitor',
                    'href'   => route('market-data.candles'),
                    'active' => request()->routeIs('market-data.candles'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M7 8v8M7 5v2m0 9v2M17 6v9M17 3v3m0 9v3M6 8h2M16 6h2M6 16h2M16 15h2"/>',
                ],
                [
                    'label'  => 'Feed Status',
                    'href'   => route('market-data.feed'),
                    'active' => request()->routeIs('market-data.feed'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M8.5 16.5a5 5 0 0 1 7 0M5 13a10 10 0 0 1 14 0M12 20h.01"/>',
                ],
                [
                    'label'  => 'Scheduler Health',
                    'href'   => route('market-data.scheduler'),
                    'active' => request()->routeIs('market-data.scheduler'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M12 8v4l2.5 2.5M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18Z"/>',
                ],
                [
                    'label'  => 'Data Quality',
                    'href'   => route('market-data.quality'),
                    'active' => request()->routeIs('market-data.quality'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M9 12.75 11.25 15 15 9.75M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z"/>',
                ],
                [
                    'label'  => 'Captures Data',
                    'href'   => route('data.captures'),
                    'active' => request()->routeIs('data.captures'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M4 6h16M4 12h16M4 18h16M9 4v16"/>',
                ],
                [
                    'label'  => 'Candles Data',
                    'href'   => route('data.candles'),
                    'active' => request()->routeIs('data.candles'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M7 8v8M7 5v2m0 9v2M17 6v9M17 3v3m0 9v3M6 8h2M16 6h2M6 16h2M16 15h2"/>',
                ],
                [
                    'label'  => 'Capture Health',
                    'href'   => route('capture-status'),
                    'active' => request()->routeIs('capture-status'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M3.75 12h3l2.25-6 4.5 12 2.25-6h4.5"/>',
                ],
            ],
        ],
        [
            'label' => 'Broker',
            'items' => [
                [
                    'label'  => 'Fetch from Broker',
                    'href'   => route('broker-import.index', ['mode' => 'broker']),
                    'active' => request()->routeIs('broker-import.*') && request()->query('mode') === 'broker',
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M4 12a8 8 0 0 1 13.66-5.66L20 8M20 4v4h-4M20 12a8 8 0 0 1-13.66 5.66L4 16M4 20v-4h4"/>',
                ],
                [
                    'label'  => 'Import File',
                    'href'   => route('broker-import.index'),
                    'active' => request()->routeIs('broker-import.*') && request()->query('mode') !== 'broker',
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M4 16v1a3 3 0 0 0 3 3h10a3 3 0 0 0 3-3v-1M12 4v12m0 0l-4-4m4 4l4-4"/>',
                ],
            ],
        ],
        [
            'label' => 'Legacy',
            'items' => [
                [
                    'label'  => 'Trades',
                    'href'   => route('trades.index'),
                    'active' => request()->routeIs('trades.*'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M12 6v12m4-9.5C16 7.12 14.21 6 12 6s-4 1.12-4 2.5S9.79 11 12 11s4 1.12 4 2.5S14.21 16 12 16s-4-1.12-4-2.5"/>',
                ],
            ],
        ],
        [
            'label' => 'Account',
            'items' => [
                [
                    'label'  => 'Profile',
                    'href'   => route('profile'),
                    'active' => request()->routeIs('profile'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M16 8a4 4 0 1 1-8 0 4 4 0 0 1 8 0Zm-12 12a8 8 0 0 1 16 0"/>',
                ],
            ],
        ],
    ];

    // Super-admin-only: global/system data (not user-scoped). Hidden from traders.
    if ($user?->isSuperAdmin()) {
        $navGroups[] = [
            'label' => 'Admin',
            'items' => [
                [
                    'label'  => 'Market Data',
                    'href'   => route('system.market-data'),
                    'active' => request()->routeIs('system.market-data'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M3 3v18h18M7 15l3-4 3 3 4-6"/>',
                ],
                [
                    'label'  => 'Instruments',
                    'href'   => route('system.instruments'),
                    'active' => request()->routeIs('system.instruments'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M4 6h16M4 12h10M4 18h7"/>',
                ],
                [
                    'label'  => 'Validation Lab',
                    'href'   => route('structure.validate'),
                    'active' => request()->routeIs('structure.validate'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M9 3.75H6.75A1.5 1.5 0 0 0 5.25 5.25v13.5a1.5 1.5 0 0 0 1.5 1.5h10.5a1.5 1.5 0 0 0 1.5-1.5V5.25a1.5 1.5 0 0 0-1.5-1.5H15M9 3.75V6h6V3.75M9 3.75h6M8.25 11.25l2.25 2.25 4.5-4.5"/>',
                ],
                [
                    'label'  => 'Detector Compare',
                    'href'   => route('structure.compare'),
                    'active' => request()->routeIs('structure.compare'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M8 7h8M8 7l-2.5 2.5M8 7 5.5 4.5M16 17H8M16 17l2.5-2.5M16 17l2.5 2.5"/>',
                ],
                [
                    'label'  => 'Strategy Check',
                    'href'   => route('coach'),
                    'active' => request()->routeIs('coach'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M9 12.75 11.25 15 15 9.75M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z"/>',
                ],
                [
                    'label'  => 'Operations',
                    'href'   => route('operations'),
                    'active' => request()->routeIs('operations'),
                    'icon'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M10.5 6a1.5 1.5 0 0 1 3 0v.4a6 6 0 0 1 1.8.75l.3-.3a1.5 1.5 0 0 1 2.1 2.1l-.3.3a6 6 0 0 1 .75 1.8h.4a1.5 1.5 0 0 1 0 3h-.4a6 6 0 0 1-.75 1.8l.3.3a1.5 1.5 0 0 1-2.1 2.1l-.3-.3a6 6 0 0 1-1.8.75v.4a1.5 1.5 0 0 1-3 0v-.4a6 6 0 0 1-1.8-.75l-.3.3a1.5 1.5 0 0 1-2.1-2.1l.3-.3a6 6 0 0 1-.75-1.8H6a1.5 1.5 0 0 1 0-3h.4a6 6 0 0 1 .75-1.8l-.3-.3a1.5 1.5 0 0 1 2.1-2.1l.3.3a6 6 0 0 1 1.8-.75V6ZM12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6Z"/>',
                ],
            ],
        ];
    }
@endphp

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="h-full">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <meta name="description" content="TradeGenome — AI-powered trading intelligence">

        <link rel="icon" type="image/png" href="{{ asset('favicon.png') }}">
        <link rel="apple-touch-icon" href="{{ asset('favicon.png') }}">

        <title>{{ $title ?? config('app.name', 'TradeGenome') }}</title>

        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=figtree:400,500,600,700&display=swap" rel="stylesheet" />

        @vite(['resources/css/app.css', 'resources/js/app.js'])
        @livewireStyles
        @include('components.tg.head')
    </head>
    <body
        class="h-full font-sans antialiased text-slate-900 bg-slate-50"
        x-data="{ sidebarOpen: window.innerWidth >= 1024 }"
    >
        <div class="min-h-screen lg:flex">

            {{-- ───────── Sidebar ───────── --}}
            <aside
                x-cloak
                :class="sidebarOpen ? 'translate-x-0' : '-translate-x-full lg:translate-x-0'"
                class="fixed inset-y-0 left-0 z-40 flex w-72 flex-col border-r border-slate-200 bg-white transition-transform duration-300 ease-out lg:static lg:translate-x-0"
            >
                {{-- Brand --}}
                <div class="flex h-16 items-center justify-between border-b border-slate-100 px-5">
                    <a href="{{ route('dashboard') }}" wire:navigate class="flex items-center gap-2.5">
                        <span class="flex h-9 w-9 items-center justify-center rounded-xl bg-gradient-to-br from-primary-500 to-primary-700 text-white shadow-sm shadow-primary-600/30">
                            <svg viewBox="0 0 24 24" fill="none" class="h-4.5 w-4.5" stroke="currentColor" stroke-width="2.25" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M3 17l5-5 4 4 8-9" /><path d="M14 7h6v6" />
                            </svg>
                        </span>
                        <span class="text-base font-semibold tracking-tight text-slate-900">TradeGenome</span>
                    </a>
                    <button
                        x-on:click="sidebarOpen = false"
                        class="rounded-lg p-1.5 text-slate-400 hover:bg-slate-100 hover:text-slate-600 lg:hidden"
                        aria-label="Close sidebar"
                    >
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="h-5 w-5">
                            <path d="M6 6l12 12M18 6L6 18" stroke-linecap="round" />
                        </svg>
                    </button>
                </div>

                {{-- Quick action --}}
                <div class="px-5 py-4">
                    <a
                        href="{{ route('executions.create') }}"
                        wire:navigate
                        class="group flex w-full items-center justify-center gap-2 rounded-xl bg-primary-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm shadow-primary-600/20 transition hover:bg-primary-700"
                    >
                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4">
                            <path fill-rule="evenodd" d="M10 3a1 1 0 011 1v5h5a1 1 0 110 2h-5v5a1 1 0 11-2 0v-5H4a1 1 0 110-2h5V4a1 1 0 011-1z" clip-rule="evenodd" />
                        </svg>
                        New Execution
                    </a>
                </div>

                {{-- Nav --}}
                <nav class="flex-1 overflow-y-auto px-3 pb-6">
                    @foreach ($navGroups as $group)
                        @php
                            $collapsible = $group['collapsible'] ?? false;
                            // Keep a collapsed group open when the current page lives inside it.
                            $hasActive = collect($group['items'])->contains(fn ($i) => $i['active']);
                            $navKey = 'nav-' . \Illuminate\Support\Str::slug($group['label']);
                        @endphp
                        <div
                            @if ($collapsible)
                                x-data="{ open: $persist(@js($hasActive)).as('{{ $navKey }}') }"
                                x-init="@if ($hasActive) open = true @endif"
                            @endif
                        >
                            @if ($collapsible)
                                <button
                                    type="button"
                                    x-on:click="open = !open"
                                    class="flex w-full items-center justify-between px-2 pb-2 pt-4 text-[11px] font-semibold uppercase tracking-[0.12em] text-slate-400 hover:text-slate-600"
                                >
                                    <span>{{ $group['label'] }}</span>
                                    <svg viewBox="0 0 20 20" fill="currentColor" class="h-3.5 w-3.5 transition-transform duration-200" :class="open ? 'rotate-90' : ''">
                                        <path fill-rule="evenodd" d="M7.21 5.23a.75.75 0 011.06-.02l4.5 4.25a.75.75 0 010 1.08l-4.5 4.25a.75.75 0 11-1.04-1.08L11.06 10 7.23 6.29a.75.75 0 01-.02-1.06z" clip-rule="evenodd"/>
                                    </svg>
                                </button>
                            @else
                                <div class="px-2 pb-2 pt-4 text-[11px] font-semibold uppercase tracking-[0.12em] text-slate-400">
                                    {{ $group['label'] }}
                                </div>
                            @endif
                        <ul class="space-y-0.5"
                            @if ($collapsible)
                                x-show="open"
                                x-cloak
                                x-transition:enter="transition ease-out duration-200"
                                x-transition:enter-start="opacity-0 -translate-y-1"
                                x-transition:enter-end="opacity-100 translate-y-0"
                                x-transition:leave="transition ease-in duration-150"
                                x-transition:leave-start="opacity-100 translate-y-0"
                                x-transition:leave-end="opacity-0 -translate-y-1"
                            @endif
                        >
                            @foreach ($group['items'] as $item)
                                <li>
                                    <a
                                        href="{{ $item['href'] }}"
                                        wire:navigate
                                        @class([
                                            'group relative flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium transition',
                                            'bg-primary-50 text-primary-700' => $item['active'],
                                            'text-slate-600 hover:bg-slate-50 hover:text-slate-900' => ! $item['active'],
                                        ])
                                    >
                                        @if ($item['active'])
                                            <span class="absolute inset-y-1.5 left-0 w-1 rounded-full bg-primary-600"></span>
                                        @endif
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                             class="h-5 w-5 {{ $item['active'] ? 'text-primary-600' : 'text-slate-400 group-hover:text-slate-600' }}">
                                            {!! $item['icon'] !!}
                                        </svg>
                                        <span>{{ $item['label'] }}</span>
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                        </div>
                    @endforeach
                </nav>

                {{-- AI insight chip --}}
                <div class="m-4 rounded-2xl border border-primary-100 bg-gradient-to-br from-primary-50 via-white to-white p-4">
                    <div class="flex items-center gap-2 text-xs font-semibold text-primary-700">
                        <span class="flex h-2 w-2 rounded-full bg-primary-500"></span>
                        AI Insight
                    </div>
                    <p class="mt-1.5 text-xs leading-relaxed text-slate-600">
                        Open executions, win rate, and behavioral signals are summarized on the dashboard.
                    </p>
                    <a href="{{ route('dashboard') }}" wire:navigate class="mt-2 inline-flex items-center gap-1 text-xs font-semibold text-primary-700 hover:text-primary-800">
                        Open dashboard
                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-3 w-3"><path fill-rule="evenodd" d="M10.293 3.293a1 1 0 011.414 0l6 6a1 1 0 010 1.414l-6 6a1 1 0 01-1.414-1.414L14.586 11H3a1 1 0 110-2h11.586l-4.293-4.293a1 1 0 010-1.414z" clip-rule="evenodd"/></svg>
                    </a>
                </div>
            </aside>

            {{-- Mobile overlay --}}
            <div
                x-show="sidebarOpen"
                x-on:click="sidebarOpen = false"
                x-transition.opacity
                class="fixed inset-0 z-30 bg-slate-900/40 backdrop-blur-sm lg:hidden"
                aria-hidden="true"
            ></div>

            {{-- ───────── Main column ───────── --}}
            {{-- min-w-0 lets this flex child shrink so a wide page (charts/tables) scrolls inside
                 its own container instead of stretching the row and squeezing the w-72 sidebar. --}}
            <div class="flex min-h-screen min-w-0 flex-1 flex-col">
                {{-- Top bar --}}
                <header class="sticky top-0 z-20 border-b border-slate-200 bg-white/80 backdrop-blur supports-[backdrop-filter]:bg-white/70">
                    <div class="flex h-16 items-center gap-4 px-4 sm:px-6 lg:px-8">
                        <button
                            x-on:click="sidebarOpen = !sidebarOpen"
                            class="rounded-lg p-2 text-slate-500 hover:bg-slate-100 hover:text-slate-700 lg:hidden"
                            aria-label="Toggle sidebar"
                        >
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="h-5 w-5">
                                <path stroke-linecap="round" d="M4 6h16M4 12h16M4 18h16" />
                            </svg>
                        </button>

                        {{-- Search --}}
                        <div class="relative hidden flex-1 max-w-md md:block">
                            <span class="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3 text-slate-400">
                                <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4">
                                    <path fill-rule="evenodd" d="M9 3.5a5.5 5.5 0 100 11 5.5 5.5 0 000-11zM2 9a7 7 0 1112.452 4.391l3.328 3.329a.75.75 0 11-1.06 1.06l-3.329-3.328A7 7 0 012 9z" clip-rule="evenodd" />
                                </svg>
                            </span>
                            <input
                                type="search"
                                placeholder="Search strategies, executions, symbols…"
                                class="block w-full rounded-xl border-slate-200 bg-slate-50 pl-10 pr-3 py-2 text-sm text-slate-900 placeholder:text-slate-400 focus:border-primary-500 focus:bg-white focus:ring-2 focus:ring-primary-500/30"
                            />
                            <kbd class="absolute right-3 top-1/2 hidden -translate-y-1/2 rounded-md border border-slate-200 bg-white px-1.5 py-0.5 text-[10px] font-medium text-slate-400 lg:inline">⌘K</kbd>
                        </div>

                        <div class="ml-auto flex items-center gap-2">
                            @include('components.tg.header-links')
                            {{-- Env pill --}}
                            <span class="hidden items-center gap-1.5 rounded-full border border-emerald-200 bg-emerald-50 px-2.5 py-1 text-xs font-semibold text-emerald-700 sm:inline-flex">
                                <span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>
                                LIVE
                            </span>

                            {{-- Notifications --}}
                            <button class="relative rounded-lg p-2 text-slate-500 hover:bg-slate-100 hover:text-slate-700">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" class="h-5 w-5">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M14.857 17.082a23.848 23.848 0 0 0 5.454-1.31A8.967 8.967 0 0 1 18 9.75v-.7a6 6 0 0 0-12 0v.7c0 1.953-.69 3.74-1.91 5.022a23.847 23.847 0 0 0 5.454 1.31m4.158 0a23.844 23.844 0 0 1-4.158 0m4.158 0v.225c0 1.243-1.007 2.25-2.25 2.25h-.001a2.25 2.25 0 0 1-2.25-2.25v-.225"/>
                                </svg>
                                <span class="absolute right-1.5 top-1.5 flex h-2 w-2">
                                    <span class="absolute inline-flex h-full w-full animate-ping rounded-full bg-primary-400 opacity-75"></span>
                                    <span class="relative inline-flex h-2 w-2 rounded-full bg-primary-500"></span>
                                </span>
                            </button>

                            {{-- User dropdown --}}
                            <div x-data="{ open: false }" class="relative">
                                <button
                                    x-on:click="open = !open"
                                    class="flex items-center gap-2.5 rounded-xl px-2 py-1.5 transition hover:bg-slate-100"
                                >
                                    <span class="flex h-9 w-9 items-center justify-center rounded-full bg-gradient-to-br from-primary-500 to-primary-700 text-sm font-semibold text-white shadow-sm">
                                        {{ $initials }}
                                    </span>
                                    <span class="hidden text-left sm:block">
                                        <span class="block text-sm font-semibold text-slate-900 leading-tight">{{ $user->name ?? 'User' }}</span>
                                        <span class="block text-xs text-slate-500 leading-tight">{{ $user->email ?? '' }}</span>
                                    </span>
                                    <svg viewBox="0 0 20 20" fill="currentColor" class="hidden h-4 w-4 text-slate-400 sm:block">
                                        <path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 011.06.02L10 11.06l3.71-3.83a.75.75 0 011.08 1.04l-4.25 4.39a.75.75 0 01-1.08 0L5.21 8.27a.75.75 0 01.02-1.06z" clip-rule="evenodd"/>
                                    </svg>
                                </button>

                                <div
                                    x-show="open"
                                    x-on:click.away="open = false"
                                    x-cloak
                                    x-transition:enter="transition ease-out duration-150"
                                    x-transition:enter-start="opacity-0 scale-95"
                                    x-transition:enter-end="opacity-100 scale-100"
                                    x-transition:leave="transition ease-in duration-100"
                                    x-transition:leave-start="opacity-100 scale-100"
                                    x-transition:leave-end="opacity-0 scale-95"
                                    class="absolute right-0 mt-2 w-60 origin-top-right overflow-hidden rounded-xl border border-slate-200 bg-white shadow-lg shadow-slate-900/5"
                                >
                                    <div class="border-b border-slate-100 px-4 py-3">
                                        <p class="text-sm font-semibold text-slate-900">{{ $user->name ?? 'User' }}</p>
                                        <p class="truncate text-xs text-slate-500">{{ $user->email ?? '' }}</p>
                                    </div>
                                    <a href="{{ route('profile') }}" wire:navigate class="flex items-center gap-2.5 px-4 py-2.5 text-sm text-slate-700 hover:bg-slate-50">
                                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4 text-slate-400"><path fill-rule="evenodd" d="M10 9a3 3 0 100-6 3 3 0 000 6zm-7 9a7 7 0 1114 0H3z" clip-rule="evenodd"/></svg>
                                        Profile settings
                                    </a>
                                    <form method="POST" action="{{ route('logout') }}" class="border-t border-slate-100">
                                        @csrf
                                        <button type="submit" class="flex w-full items-center gap-2.5 px-4 py-2.5 text-left text-sm text-rose-600 hover:bg-rose-50">
                                            <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M3 4.25A2.25 2.25 0 015.25 2h5.5A2.25 2.25 0 0113 4.25v2a.75.75 0 01-1.5 0v-2a.75.75 0 00-.75-.75h-5.5a.75.75 0 00-.75.75v11.5c0 .414.336.75.75.75h5.5a.75.75 0 00.75-.75v-2a.75.75 0 011.5 0v2A2.25 2.25 0 0110.75 18h-5.5A2.25 2.25 0 013 15.75V4.25z" clip-rule="evenodd"/><path fill-rule="evenodd" d="M19 10a.75.75 0 00-.75-.75H8.704l1.048-.943a.75.75 0 10-1.004-1.114l-2.5 2.25a.75.75 0 000 1.114l2.5 2.25a.75.75 0 101.004-1.114L8.704 10.75H18.25A.75.75 0 0019 10z" clip-rule="evenodd"/></svg>
                                            Sign out
                                        </button>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>

                    {{-- Global live-price ticker: front-future price of every tracked instrument,
                         refreshed on the 1-min capture cadence. Part of the sticky header so it's
                         visible on every page. --}}
                    @livewire('market.market-ticker')

                    @if (isset($header))
                        <div class="border-t border-slate-100 px-4 py-5 sm:px-6 lg:px-8">
                            {{ $header }}
                        </div>
                    @endif
                </header>

                {{-- Page body --}}
                <main class="flex-1 overflow-x-hidden">
                    <div class="mx-auto max-w-7xl px-4 py-8 sm:px-6 lg:px-8">
                        {{ $slot }}
                    </div>
                </main>

                {{-- Footer --}}
                <footer class="border-t border-slate-200 bg-white">
                    <div class="mx-auto flex max-w-7xl flex-col gap-3 px-4 py-5 text-xs text-slate-500 sm:flex-row sm:items-center sm:justify-between sm:px-6 lg:px-8">
                        <div class="flex items-center gap-2">
                            <span class="flex h-6 w-6 items-center justify-center rounded-md bg-gradient-to-br from-primary-500 to-primary-700 text-white">
                                <svg viewBox="0 0 24 24" fill="none" class="h-3 w-3" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M3 17l5-5 4 4 8-9" /><path d="M14 7h6v6" />
                                </svg>
                            </span>
                            <span>&copy; {{ date('Y') }} TradeGenome. AI-powered trading intelligence.</span>
                        </div>
                        <nav class="flex flex-wrap items-center gap-x-5 gap-y-2">
                            <a href="#" class="hover:text-slate-700">Status</a>
                            <a href="#" class="hover:text-slate-700">Docs</a>
                            <a href="#" class="hover:text-slate-700">Privacy</a>
                            <a href="#" class="hover:text-slate-700">Terms</a>
                            <span class="hidden h-3 w-px bg-slate-200 sm:inline-block"></span>
                            <span class="inline-flex items-center gap-1.5 text-slate-500">
                                <span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>
                                All systems normal
                            </span>
                        </nav>
                    </div>
                </footer>
            </div>
        </div>

        @livewireScripts
    </body>
</html>
