<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;

/**
 * Strategy OS — the AI-first front door into the existing TradeGenome platform.
 *
 * Sprint 001 is a static experience only: no AI, no persistence, no backend
 * logic. It renders a ChatGPT-style workspace inside the existing admin shell.
 */
class StrategyOsController extends Controller
{
    public function __invoke(): View
    {
        return view('admin.strategy-os.index');
    }
}
