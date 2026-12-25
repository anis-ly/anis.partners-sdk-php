<?php

declare(strict_types=1);

namespace Anis\Partners\Models;

/** Acknowledges a refund request that now waits for a decision. Nothing was refunded yet. */
final readonly class OperatorRefundAccepted implements \JsonSerializable
{
    use WireJsonSerialization {
        jsonSerialize as private serializeMembers;
    }

    public function __construct(
        public string $exchangeId,
        public string $requestId,
        public OperatorExchangeStatus $exchangeStatus,
    ) {}

    /**
     * Reads the wire members; an optional member that is absent stays null instead of receiving an invented value.
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(#[\SensitiveParameter] array $data): self
    {
        return new self(
            ModelData::requiredUuid($data, 'exchangeId'),
            ModelData::requiredUuid($data, 'requestId'),
            OperatorExchangeStatus::parse(ModelData::requiredString($data, 'exchangeStatus')),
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
