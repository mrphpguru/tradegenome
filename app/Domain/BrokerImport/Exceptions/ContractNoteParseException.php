<?php

namespace App\Domain\BrokerImport\Exceptions;

use RuntimeException;

/**
 * Raised when a decrypted contract note cannot be parsed into fills.
 *
 * `tableNotFound` means the trade-table header could not be located at
 * all — the caller surfaces the raw extracted text. `malformedRow`
 * means a line that looked like a trade (it had a BUY/SELL side) carried
 * unreadable numbers; we throw rather than import a partial note
 * (docs/IMP-2 §9, "never partial-import").
 */
final class ContractNoteParseException extends RuntimeException
{
    public static function tableNotFound(): self
    {
        return new self('Could not locate the trade table in this contract note — the layout may be unsupported.');
    }

    public static function malformedRow(string $detail): self
    {
        return new self('A trade row in this contract note could not be read: '.$detail);
    }
}
