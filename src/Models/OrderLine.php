<?php

declare(strict_types=1);

namespace Anis\Partners\Models;

/** One card of a bulk order, as its answers state it; $cardId is card->id on each of this line's credentials. */
final readonly class OrderLine implements \JsonSerializable
{
    use WireJsonSerialization;

    /** Keeps one line of the order; its total is present only once the order is completed. */
    public function __construct(public string $cardId, public int $quantity = 0, public ?Money $total = null) {}

    /**
     * Reads one line of an order answer.
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $total = ModelData::object($data, 'total');

        return new self(ModelData::uuid($data, 'cardId'), ModelData::integer($data, 'quantity'), $total === null ? null : Money::fromArray($total));
    }
}
