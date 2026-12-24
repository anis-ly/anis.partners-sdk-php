<?php

declare(strict_types=1);

namespace Anis\Partners\Models;

/** Says where a refund request stands; pending waits for a decision by Anis staff. */
enum OperatorRefundStatus: string
{
    case Unknown = 'unknown';
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';

    /** Maps a value this SDK does not know to Unknown, which never means success or failure. */
    public static function parse(mixed $value): self
    {
        return is_string($value) ? (self::tryFrom($value) ?? self::Unknown) : self::Unknown;
    }
}
