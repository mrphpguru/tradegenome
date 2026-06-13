<?php

namespace App\Domain\Dataset\Enums;

/**
 * Exchange segment a dataset belongs to (Dataset Explorer context), and the single
 * source of truth for exchange → segment → market-session mapping. Accepts both the
 * SmartAPI exch_seg codes (NSE/NFO/MCX/CDS…) and the stored segment values
 * (nse_fo/mcx_fo…). Returns null for an unrecognized exchange so callers fail loudly
 * instead of silently mis-mapping to the wrong trading hours.
 */
enum Segment: string
{
    case NseFo = 'nse_fo';
    case BseFo = 'bse_fo';
    case McxFo = 'mcx_fo';
    case Cds   = 'cds_fo'; // currency derivatives (NSE/BSE) — distinct session hours

    /** Map a SmartAPI exch_seg or a stored segment value onto a Segment (null = unsupported). */
    public static function fromExchange(string $exchange): ?self
    {
        return match (strtoupper($exchange)) {
            'NSE', 'NFO', 'NSE_FO'        => self::NseFo,
            'BSE', 'BFO', 'BSE_FO'        => self::BseFo,
            'MCX', 'MCX_FO'               => self::McxFo,
            'CDS', 'BCD', 'NCD', 'CDS_FO' => self::Cds,
            default                       => null,
        };
    }

    /** The MarketSession key whose trading-hours window applies to this segment. */
    public function sessionKey(): string
    {
        return match ($this) {
            self::McxFo => 'mcx',
            self::Cds   => 'cds',
            default     => 'nse', // nse_fo, bse_fo (equity/index F&O + cash: 09:15–15:30)
        };
    }

    public function label(): string
    {
        return strtoupper(str_replace('_', ' ', $this->value));
    }
}
