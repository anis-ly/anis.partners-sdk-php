<?php

declare(strict_types=1);

namespace Anis\Partners\Errors;

/** One card that caused the refusal of a bulk order; lines of one order can be refused for different reasons. */
final readonly class RefusedOrderLine
{
    /** Pairs the card with its own code; $rawCode keeps a value this SDK version does not know. */
    public function __construct(public string $cardId, public ErrorCode $errorCode, public string $rawCode) {}
}
