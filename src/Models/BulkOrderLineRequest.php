<?php

declare(strict_types=1);

namespace Anis\Partners\Models;

use Anis\Partners\Errors\AnisPartnersInvalidArgumentException;
use Anis\Partners\Errors\AnisPartnersUnexpectedValueException;

/** One card of a bulk order, at the unit price read from the catalogue. Each card appears in one line only. */
final readonly class BulkOrderLineRequest implements \JsonSerializable
{
    public int $quantity;

    /**
     * Keeps the quantity exact because weak PHP callers could otherwise coerce it.
     * @param int $quantity The number of cards in this line.
     */
    public function __construct(public string $cardId, mixed $quantity, public Money $expectedUnitPrice)
    {
        $this->quantity = self::requireInteger($quantity);
    }

    /**
     * Reads a recorded line so an interrupted bulk order can be resumed exactly.
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $unitPrice = ModelData::object($data, 'expectedUnitPrice');
        if ($unitPrice === null || !array_key_exists('quantity', $data)) {
            throw new AnisPartnersUnexpectedValueException('A bulk order line requires quantity and expectedUnitPrice.');
        }

        return new self(ModelData::uuid($data, 'cardId'), ModelData::integer($data, 'quantity'), Money::fromArray($unitPrice));
    }

    /**
     * Writes only the members the closed line accepts.
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['cardId' => $this->cardId, 'quantity' => $this->quantity, 'expectedUnitPrice' => $this->expectedUnitPrice->toArray()];
    }

    /**
     * Serializes only the members the closed line accepts.
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /** Refuses a quantity PHP could have coerced from another type. */
    private static function requireInteger(mixed $value): int
    {
        if (!is_int($value)) {
            throw new AnisPartnersInvalidArgumentException('Order quantity must be an integer.');
        }

        return $value;
    }
}
