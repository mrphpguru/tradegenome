<?php

namespace App\Livewire\Account;

use App\Domain\Account\Services\AccountStatementBuilder;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * /admin/account (ACC-1): each trading account's money journey — brought in, taken out, what trading did, the balance
 * checked against the broker, and month by month. Read-only; the ledger fills from the broker sync.
 */
class AccountOverview extends Component
{
    #[Url(as: 'a', except: 0)]
    public int $accountId = 0;

    public function show(int $id): void
    {
        $this->accountId = $id;
    }

    public function render(AccountStatementBuilder $builder)
    {
        $user = auth()->user();
        $accounts = $builder->accounts($user->id);
        $ids = array_map(fn ($a) => $a->id, $accounts);
        $id = in_array($this->accountId, $ids, true) ? $this->accountId : ($ids[0] ?? 0);
        $tz = (string) ($user->timezone ?: config('app.timezone'));

        return view('livewire.account.account-overview', [
            'accounts' => $accounts,
            'current' => $id,
            'statement' => $id ? $builder->forAccount($user->id, $id, $tz) : null,
        ]);
    }
}
