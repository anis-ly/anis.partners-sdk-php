<?php

declare(strict_types=1);

namespace Anis\Partners\Models;

/** Describes an exchange on a transfer this application operates: the recipient's personal data, never who bought it. */
final readonly class OperatorExchange implements \JsonSerializable
{
    use WireJsonSerialization {
        jsonSerialize as private serializeMembers;
    }

    /**
     * @param list<DirectRechargeRecipientValue> $recipient an optional value the buyer left out is an empty string
     * @param list<OperatorRefundRequest> $refundRequests newest first
     */
    public function __construct(
        public string $exchangeId,
        public int $number,
        public OperatorExchangeStatus $status,
        public OperatorTransferReference $transfer,
        public DirectRechargePayout $payout,
        public Money $price,
        public Money $extraFee,
        public Money $commission,
        public Money $total,
        public OperatorExchangeLocation $location,
        public array $recipient,
        public \DateTimeImmutable $requestedAt,
        public string $refundedPayout,
        public array $refundRequests,
        public ?string $note,
        public ?string $referenceNumber,
        public ?\DateTimeImmutable $completedAt,
    ) {}

    /**
     * Reads the wire members; an optional member that is absent stays null instead of receiving an invented value.
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(#[\SensitiveParameter] array $data): self
    {
        return new self(
            ModelData::requiredUuid($data, 'exchangeId'),
            ModelData::requiredInteger($data, 'number'),
            OperatorExchangeStatus::parse(ModelData::requiredString($data, 'status')),
            OperatorTransferReference::fromArray(ModelData::requiredObject($data, 'transfer')),
            DirectRechargePayout::fromArray(ModelData::requiredObject($data, 'payout')),
            Money::fromArray(ModelData::requiredObject($data, 'price')),
            Money::fromArray(ModelData::requiredObject($data, 'extraFee')),
            Money::fromArray(ModelData::requiredObject($data, 'commission')),
            Money::fromArray(ModelData::requiredObject($data, 'total')),
            OperatorExchangeLocation::fromArray(ModelData::requiredObject($data, 'location')),
            array_map(DirectRechargeRecipientValue::fromArray(...), ModelData::requiredObjectList($data, 'recipient')),
            ModelData::requiredDateTime($data, 'requestedAt'),
            ModelData::decimalString($data, 'refundedPayout'),
            array_map(OperatorRefundRequest::fromArray(...), ModelData::requiredObjectList($data, 'refundRequests')),
            ModelData::nullableString($data, 'note'),
            ModelData::nullableString($data, 'referenceNumber'),
            ModelData::dateTime($data, 'completedAt'),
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

    /**
     * Hides the free note from var_dump and print_r; each recipient value hides itself.
     * @return array<array-key, mixed>
     */
    public function __debugInfo(): array
    {
        return array_replace(get_object_vars($this), [
            'note' => $this->note === null ? null : '<redacted>',
        ]);
    }
}
