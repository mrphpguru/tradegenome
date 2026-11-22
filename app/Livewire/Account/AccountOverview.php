<?php

namespace App\Livewire\Account;

use App\Domain\Account\DTOs\ManualEntryData;
use App\Domain\Account\Enums\TransactionKind;
use App\Domain\Account\Services\AccountJourneyAssembler;
use App\Domain\Account\Services\AccountStatementBuilder;
use App\Domain\Account\Services\CapitalOverview;
use App\Domain\Account\Services\ManualAccountService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * /admin/account (ACC-1): each trading account's money journey — brought in, taken out, what trading did (P&L, fees,
 * funding), the balance day by day, checked against the broker, month by month beside the trades, and by market and
 * setup. Broker accounts are read-only; accounts kept by hand take entries here.
 */
class AccountOverview extends Component
{
    #[Url(as: 'a', except: 0)]
    public int $accountId = 0;

    public bool $addingAccount = false;

    public string $newAccountName = '';

    public string $newAccountCurrency = 'INR';

    public string $entryKind = 'deposit';

    public string $entryAt = '';

    public string $entryAmount = '';

    public string $entryNote = '';

    public ?int $confirmDelete = null;

    public function show(int $id): void
    {
        $this->accountId = $id;
        $this->confirmDelete = null;
        $this->resetErrorBag();
    }

    public function openAccount(ManualAccountService $service): void
    {
        $this->validate([
            'newAccountName' => ['required', 'string', 'max:64'],
            'newAccountCurrency' => ['required', Rule::in(ManualAccountService::CURRENCIES)],
        ], [], ['newAccountName' => 'name']);
        try {
            $a = $service->openAccount(auth()->id(), $this->newAccountName, $this->newAccountCurrency);
        } catch (InvalidArgumentException $e) {
            $this->addError('newAccountName', $e->getMessage());

            return;
        }
        $this->reset('addingAccount', 'newAccountName');
        $this->accountId = $a->id;
        session()->flash('account_saved', "Account “{$a->name}” added.");
    }

    public function addEntry(ManualAccountService $service): void
    {
        $this->entryAmount = str_replace(['−', '–', ',', ' ', '₹'], ['-', '-', '', '', ''], trim($this->entryAmount));
        $this->validate([
            'entryKind' => ['required', Rule::in(array_column(TransactionKind::cases(), 'value'))],
            'entryAt' => ['required', 'date'],
            'entryAmount' => ['required', 'numeric', 'not_in:0'],
            'entryNote' => ['nullable', 'string', 'max:500'],
        ], [], ['entryAt' => 'date', 'entryAmount' => 'amount']);
        $tz = $this->tz();
        try {
            $service->addEntry(new ManualEntryData(auth()->id(), $this->accountId, TransactionKind::from($this->entryKind),
                CarbonImmutable::parse($this->entryAt, $tz), (string) $this->entryAmount, $this->entryNote));
        } catch (InvalidArgumentException $e) {
            $this->addError('entryAmount', $e->getMessage());

            return;
        }
        $this->reset('entryAmount', 'entryNote');
        session()->flash('account_saved', 'Entry saved.');
    }

    public function askDelete(int $id): void
    {
        $this->confirmDelete = $id;
    }

    public function deleteEntry(int $id, ManualAccountService $service): void
    {
        if ($this->confirmDelete !== $id) {
            $this->confirmDelete = $id;

            return;
        }
        try {
            $service->deleteEntry(auth()->id(), $id);
            session()->flash('account_saved', 'Entry deleted.');
        } catch (InvalidArgumentException $e) {
            session()->flash('account_saved', $e->getMessage());
        }
        $this->confirmDelete = null;
    }

    /**
     * Every account's ledger as one CSV (mockup 94): money in and out, trades, fees and funding, one row each, in the
     * trader's time zone, for records or an accountant. The signed-in user's accounts only.
     */
    public function exportCsv()
    {
        $userId = auth()->id();
        $tz = $this->tz();
        $accounts = DB::table('trading_accounts')->where('user_id', $userId)->get(['id', 'name', 'broker', 'currency'])->keyBy('id');
        $name = fn ($a) => $a->broker === 'manual' ? $a->name : "CoinDCX {$a->currency}";
        $local = fn ($ts) => CarbonImmutable::parse($ts, 'UTC')->setTimezone($tz)->format('Y-m-d H:i:s');

        return response()->streamDownload(function () use ($userId, $accounts, $name, $local) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['account', 'currency', 'time', 'type', 'kind', 'market', 'amount', 'fee', 'note', 'reference']);
            foreach (DB::table('account_transactions')->where('user_id', $userId)->orderBy('occurred_at')->cursor() as $r) {
                $a = $accounts[$r->trading_account_id] ?? null;
                fputcsv($out, [$a ? $name($a) : '', $a->currency ?? '', $local($r->occurred_at), 'money', $r->kind, '', $r->amount, '',
                    trim(($r->broker_reason ?? '').' '.($r->note ?? '')), $r->dedup_key]);
            }
            foreach (DB::table('account_trade_entries')->where('user_id', $userId)->orderBy('occurred_at')->cursor() as $r) {
                $a = $accounts[$r->trading_account_id] ?? null;
                fputcsv($out, [$a ? $name($a) : '', $a->currency ?? '', $local($r->occurred_at), 'trade', $r->stage, $r->pair, $r->pnl, $r->fee,
                    '', $r->broker_ref]);
            }
            fclose($out);
        }, 'tradegenome-account-'.CarbonImmutable::now($tz)->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function render(AccountStatementBuilder $builder, AccountJourneyAssembler $journey, CapitalOverview $overview)
    {
        $user = auth()->user();
        $accounts = $builder->accounts($user->id);
        $ids = array_map(fn ($a) => $a->id, $accounts);
        $id = in_array($this->accountId, $ids, true) ? $this->accountId : ($ids[0] ?? 0);
        $tz = $this->tz();
        if ($this->entryAt === '') {
            $this->entryAt = CarbonImmutable::now($tz)->format('Y-m-d\TH:i');
        }
        $statement = $id ? $builder->forAccount($user->id, $id, $tz) : null;
        $account = $id ? collect($accounts)->firstWhere('id', $id) : null;

        return view('livewire.account.account-overview', [
            'accounts' => $accounts,
            'current' => $id,
            'statement' => $statement,
            'journey' => $statement && $account ? $journey->forStatement($user->id, $statement, $account->broker, $tz) : null,
            'kinds' => TransactionKind::cases(),
            'overview' => $overview->build($user->id, $tz),
            'tzName' => $tz,
        ]);
    }

    private function tz(): string
    {
        return (string) (auth()->user()->timezone ?: config('app.timezone'));
    }
}
