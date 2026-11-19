<?php

namespace App\Domain\Account\Support;

/** Display of a decimal-string amount: truncated (never rounded) to 2 places, INR in lakh grouping. */
final class Money
{
    public static function format(string $amount, string $currency, bool $sign = false): string
    {
        $v = bcadd($amount, '0', 2);
        $neg = str_starts_with($v, '-');
        $v = ltrim($v, '-');
        [$int, $dec] = explode('.', $v) + [1 => '00'];
        if ($int === '0' && $dec === '00') {
            $neg = false;
        }
        $int = $currency === 'INR' ? self::lakh($int) : number_format((float) $int, 0, '.', ',');
        $body = ($currency === 'INR' ? '₹' : '').$int.'.'.$dec.($currency === 'INR' ? '' : ' '.$currency);

        return ($neg ? '−' : ($sign && ($int !== '0' || $dec !== '00') ? '+' : '')).$body;
    }

    private static function lakh(string $int): string
    {
        if (strlen($int) <= 3) {
            return $int;
        }
        $last = substr($int, -3);
        $rest = substr($int, 0, -3);

        return ltrim(strrev(implode(',', str_split(strrev($rest), 2))), ',').','.$last;
    }
}
