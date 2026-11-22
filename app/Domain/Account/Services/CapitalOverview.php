<?php

namespace App\Domain\Account\Services;

/**
 * The top of the account page (ACC-1 extras, mockup 94): every account's balance in one INR total, and what is open
 * now. USDT is converted at CoinDCX's own USDT → INR rate (from Sentinel, with the time it was read); a currency with
 * no rate is listed, never guessed. Open P&L is not part of the balance until the trade closes. Read-only.
 */
final class CapitalOverview
{
    public function __construct(
        private readonly AccountStatementBuilder $statements,
        private readonly OpenPositionsReader $open,
    ) {}

    /**
     * @return array{totalInr: ?string, parts: list<array{name: string, currency: string, balance: string, inr: ?string}>,
     *               unconverted: list<string>, open: array}
     */
    public function build(int $userId, string $tz): array
    {
        $open = $this->open->read();
        $rate = $open['rate'] ?? null;
        $parts = [];
        $total = '0';
        $unconverted = [];
        foreach ($this->statements->accounts($userId) as $a) {
            $s = $this->statements->forAccount($userId, $a->id, $tz);
            if ($s === null) {
                continue;
            }
            $balance = $s->summary->balance;
            $inr = match ($s->currency) {
                'INR' => $balance,
                'USDT' => $rate !== null ? bcmul($balance, (string) $rate, 2) : null,
                default => null,
            };
            if ($inr === null) {
                $unconverted[] = $s->currency;
            } else {
                $total = bcadd($total, $inr, 2);
            }
            $parts[] = ['name' => $a->broker === 'manual' ? $a->name : "CoinDCX {$s->currency}", 'currency' => $s->currency,
                'balance' => $balance, 'inr' => $inr];
        }

        return ['totalInr' => $parts === [] ? null : $total, 'parts' => $parts, 'unconverted' => array_values(array_unique($unconverted)),
            'open' => $open];
    }
}
