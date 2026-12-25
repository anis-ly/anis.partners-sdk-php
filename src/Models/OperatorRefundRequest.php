<?php

declare(strict_types=1);

namespace Anis\Partners\Models;

/** Holds a refund this application asked for, with the decision of Anis once it is taken. */
final readonly class OperatorRefundRequest implements \JsonSerializable
{
    use WireJsonSerialization {
        jsonSerialize as private serializeMembers;
    }

    public function __construct(
        public string $requestId,
        public OperatorRefundType $type,
        public string $reason,
        public OperatorRefundStatus $status,
        public \DateTimeImmutable $requestedAt,
        public ?string $refundedPayout,
        public ?\DateTimeImmutable $decidedAt,
        public ?string $rejectionReason,
    ) {}

    /**
     * Reads the wire members; an optional member that is absent stays null instead of receiving an invented value.
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(#[\SensitiveParameter] array $data): self
    {
        return new self(
            ModelData::requiredUuid($data, 'requestId'),
            OperatorRefundType::parse(ModelData::requiredString($data, 'type')),
            ModelData::requiredString($data, 'reason'),
            OperatorRefundStatus::parse(ModelData::requiredString($data, 'status')),
            ModelData::requiredDateTime($data, 'requestedAt'),
            ModelData::nullableDecimalString($data, 'refundedPayout'),
            ModelData::dateTime($data, 'decidedAt'),
            ModelData::nullableString($data, 'rejectionReason'),
        );
    }

    /**
     * Writes the members that are present; an absent optional member is left out rather than sent as null.
     * @return array<array-key, mixed>
     */
    public function jsonSerialize(): array
    {
        return array_filter($this->serializeMembers(), static fn(mixed $member): bool => $member !== null);
    }
}
