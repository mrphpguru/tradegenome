<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Ops\CommandCatalog;
use Illuminate\Contracts\View\View;

/**
 * The Operations reference page (super-admin) — every project command with purpose, risk and harm, plus
 * the live schedule. Read-only.
 */
final class OperationsController
{
    public function __invoke(CommandCatalog $catalog): View
    {
        $commands = $catalog->commands();

        return view('admin.operations.index', [
            'groups' => $commands->groupBy('group'),
            'commandCount' => $commands->count(),
            'schedule' => $catalog->schedule()->sortBy('command')->values(),
            'risks' => CommandCatalog::RISKS,
        ]);
    }
}
