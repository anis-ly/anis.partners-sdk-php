<?php

declare(strict_types=1);

namespace Anis\Partners\Models;

/** Says where an exchange stands, as the operator of its transfer sees it. */
enum OperatorExchangeStatus: string
{
    case Unknown = 'unknown';
    case AwaitingPayment = 'awaitingPayment';
    case PaymentFailed = 'paymentFailed';
    case InProgress = 'inProgress';
    case RejectedAwaitingRefund = 'rejectedAwaitingRefund';
    case RejectedWithRefund = 'rejectedWithRefund';
    case SuspendedDataError = 'suspendedDataError';
    case Completed = 'completed';
    case Reserved = 'reserved';
    case Completing = 'completing';
    case Transferred = 'transferred';
    case Pending = 'pending';
    case PartiallyRefundedAwaitingRefund = 'partiallyRefundedAwaitingRefund';
    case PartiallyRefunded = 'partiallyRefunded';
    case RefundAwaitingApproval = 'refundAwaitingApproval';

    /** Maps a value this SDK does not know to Unknown, which never means success or failure. */
    public static function parse(mixed $value): self
    {
        return is_string($value) ? (self::tryFrom($value) ?? self::Unknown) : self::Unknown;
    }
}
