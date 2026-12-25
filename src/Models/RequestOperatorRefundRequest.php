<?php

declare(strict_types=1);

namespace Anis\Partners\Models;

use Anis\Partners\Errors\AnisPartnersInvalidArgumentException;

/** Asks for a refund of an exchange. Persist it with its idempotency key before sending. */
final readonly class RequestOperatorRefundRequest implements \JsonSerializable
{
    /**
     * @param string $reason 1 to 100 characters; Anis staff read it, the buyer never sees it
     * @param string|null $refundedPayout partial refunds only: the payout amount with exactly three decimals
     */
    public function __construct(
        public OperatorRefundType $type,
        public string $reason,
        public ?string $refundedPayout = null,
    ) {
        if ($type === OperatorRefundType::Unknown) {
            throw new AnisPartnersInvalidArgumentException('Ask for a full or a partial refund.');
        }
        if (preg_match('/\A.{1,100}\z/Dsu', $reason) !== 1) {
            throw new AnisPartnersInvalidArgumentException('The reason of a refund holds 1 to 100 characters.');
        }
        if (($type === OperatorRefundType::Partial) !== ($refundedPayout !== null)) {
            throw new AnisPartnersInvalidArgumentException('Only a partial refund carries an amount.');
        }
        if ($refundedPayout !== null && preg_match('/\A\d{1,15}\.\d{3}\z/D', $refundedPayout) !== 1) {
            throw new AnisPartnersInvalidArgumentException('The amount of a partial refund needs exactly three decimals, such as 12.500.');
        }
    }

    /** @return array{type: string, reason: string, refundedPayout?: string} */
    public function jsonSerialize(): array
    {
        $members = ['type' => $this->type->value, 'reason' => $this->reason];

        return $this->refundedPayout === null ? $members : $members + ['refundedPayout' => $this->refundedPayout];
    }

    public function toJson(): string
    {
        return ModelData::json($this->jsonSerialize());
    }
}
