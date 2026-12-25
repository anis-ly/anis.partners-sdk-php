<?php

declare(strict_types=1);

namespace Anis\Partners\Models;

/** Says how much of an exchange a refund covers. Partial refunds are not generally available yet. */
enum OperatorRefundType: string
{
    case Unknown = 'unknown';
    case Full = 'full';
    case Partial = 'partial';

    /** Maps a value this SDK does not know to Unknown, which never means success or failure. */
    public static function parse(mixed $value): self
    {
        return is_string($value) ? (self::tryFrom($value) ?? self::Unknown) : self::Unknown;
    }
}
