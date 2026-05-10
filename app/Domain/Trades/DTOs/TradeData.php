<?php

namespace App\Domain\Trades\DTOs;

use App\Domain\Trades\Enums\Market;
use App\Domain\Trades\Enums\TradeSide;
use App\Domain\Trades\Enums\TradeStatus;
use Carbon\CarbonImmutable;

final class TradeData
{
    public function __construct(
        public readonly int $userId,
        public readonly string $symbol,
        public readonly Market $market,
        public readonly TradeSide $side,
        public readonly string $quantity,
        public readonly string $entryPrice,
        public readonly TradeStatus $status,
        public readonly CarbonImmutable $openedAt,
        public readonly ?string $exitPrice = null,
        public readonly ?string $stopLoss = null,
        public readonly ?string $takeProfit = null,
        public readonly ?string $pnl = null,
        public readonly ?CarbonImmutable $closedAt = null,
        public readonly ?string $notes = null,
    ) {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            userId:     (int) $data['user_id'],
            symbol:     (string) $data['symbol'],
            market:     $data['market'] instanceof Market ? $data['market'] : Market::from($data['market']),
            side:       $data['side'] instanceof TradeSide ? $data['side'] : TradeSide::from($data['side']),
            quantity:   (string) $data['quantity'],
            entryPrice: (string) $data['entry_price'],
            status:     $data['status'] instanceof TradeStatus ? $data['status'] : TradeStatus::from($data['status']),
            openedAt:   self::toCarbon($data['opened_at']),
            exitPrice:  isset($data['exit_price'])  ? (string) $data['exit_price']  : null,
            stopLoss:   isset($data['stop_loss'])   ? (string) $data['stop_loss']   : null,
            takeProfit: isset($data['take_profit']) ? (string) $data['take_profit'] : null,
            pnl:        isset($data['pnl'])         ? (string) $data['pnl']         : null,
            closedAt:   isset($data['closed_at'])   ? self::toCarbon($data['closed_at']) : null,
            notes:      $data['notes'] ?? null,
        );
    }

    public function toArray(): array
    {
        return [
            'user_id'     => $this->userId,
            'symbol'      => $this->symbol,
            'market'      => $this->market->value,
            'side'        => $this->side->value,
            'quantity'    => $this->quantity,
            'entry_price' => $this->entryPrice,
            'exit_price'  => $this->exitPrice,
            'stop_loss'   => $this->stopLoss,
            'take_profit' => $this->takeProfit,
            'pnl'         => $this->pnl,
            'status'      => $this->status->value,
            'opened_at'   => $this->openedAt,
            'closed_at'   => $this->closedAt,
            'notes'       => $this->notes,
        ];
    }

    private static function toCarbon(mixed $value): CarbonImmutable
    {
        return $value instanceof CarbonImmutable
            ? $value
            : CarbonImmutable::parse($value);
    }
}
