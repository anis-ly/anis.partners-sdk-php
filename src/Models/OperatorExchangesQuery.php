<?php

declare(strict_types=1);

namespace Anis\Partners\Models;

/** Filters exchanges by request date; a window holds at most 31 days and is the last 7 days by default. */
final readonly class OperatorExchangesQuery
{
    public function __construct(
        public ?string $transferId = null,
        public ?OperatorExchangeStatus $status = null,
        public ?\DateTimeImmutable $from = null,
        public ?\DateTimeImmutable $to = null,
        public ?string $cursor = null,
        public ?int $pageSize = null,
    ) {}
}
