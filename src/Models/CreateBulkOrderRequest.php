<?php

declare(strict_types=1);

namespace Anis\Partners\Models;

use Anis\Partners\Errors\AnisPartnersInvalidArgumentException;
use Anis\Partners\Errors\AnisPartnersOverflowException;
use Anis\Partners\Errors\AnisPartnersUnexpectedValueException;

/**
 * Several different cards to buy together: one order, one invoice, all or nothing.
 *
 * Every line's price is checked against its card's current price, as well as the total. Use {@see self::totalOf()} for
 * the total; never add prices as floats.
 */
final readonly class CreateBulkOrderRequest implements \JsonSerializable
{
    /** The most different cards one bulk order takes. */
    public const MAX_LINES = 20;

    /** The most cards one bulk order takes, over all its lines. */
    public const MAX_CARDS = 100;

    /** @var list<BulkOrderLineRequest> */
    public array $lines;
    public bool $useAllowedDebt;

    /**
     * Keeps the lines and the consent flag exact because weak PHP callers could otherwise coerce them.
     * @param array<array-key, mixed> $lines The {@see BulkOrderLineRequest} lines, one for each card.
     * @param bool $useAllowedDebt Whether the partner consents to using allowed debt.
     */
    public function __construct(
        array $lines,
        public Money $expectedTotal,
        public ?string $externalReference = null,
        mixed $useAllowedDebt = false,
    ) {
        $this->lines = self::requireLines($lines);
        $this->useAllowedDebt = self::requireBoolean($useAllowedDebt);
    }

    /**
     * Adds the lines up exactly, refusing an empty list or lines in different currencies.
     * @param array<array-key, mixed> $lines
     */
    public static function totalOf(array $lines): Money
    {
        $lines = self::requireLines($lines);
        if ($lines === []) {
            throw new AnisPartnersInvalidArgumentException('A bulk order needs at least one line.');
        }
        $currency = $lines[0]->expectedUnitPrice->currency;
        $total = 0;
        foreach ($lines as $line) {
            if ($line->expectedUnitPrice->currency !== $currency) {
                throw new AnisPartnersInvalidArgumentException('Every line must carry the same currency.');
            }
            $amount = $line->expectedUnitPrice->multiply($line->quantity)->thousandths;
            if ($amount > PHP_INT_MAX - abs($total)) {
                throw new AnisPartnersOverflowException('The order total exceeds the supported integer range.');
            }
            $total += $amount;
        }

        return new Money($total, $currency);
    }

    /**
     * Reads a recorded request so an interrupted bulk order can be resumed exactly.
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $total = ModelData::object($data, 'expectedTotal');
        if ($total === null || !array_key_exists('lines', $data)) {
            throw new AnisPartnersUnexpectedValueException('A bulk order request requires lines and expectedTotal.');
        }

        return new self(
            array_map(BulkOrderLineRequest::fromArray(...), ModelData::objectList($data, 'lines')),
            Money::fromArray($total),
            ModelData::nullableString($data, 'externalReference'),
            ModelData::boolean($data, 'useAllowedDebt'),
        );
    }

    /**
     * Writes only contract members; a null reference is omitted because the gateway rejects extras.
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [
            'lines' => array_map(static fn(BulkOrderLineRequest $line): array => $line->toArray(), $this->lines),
            'expectedTotal' => $this->expectedTotal->toArray(),
        ];
        if ($this->externalReference !== null) {
            $data['externalReference'] = $this->externalReference;
        }
        $data['useAllowedDebt'] = $this->useAllowedDebt;

        return $data;
    }

    /**
     * Serializes only the request members accepted by the bulk order route.
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /** Freezes the request JSON with the byte-stable escaping used by signature digests. */
    public function toJson(): string
    {
        return ModelData::json($this->toArray());
    }

    /** Refuses consent PHP could have coerced from another type. */
    private static function requireBoolean(mixed $value): bool
    {
        if (!is_bool($value)) {
            throw new AnisPartnersInvalidArgumentException('UseAllowedDebt consent must be a boolean.');
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $lines
     * @return list<BulkOrderLineRequest>
     */
    private static function requireLines(array $lines): array
    {
        $checked = [];
        foreach ($lines as $line) {
            if (!$line instanceof BulkOrderLineRequest) {
                throw new AnisPartnersInvalidArgumentException('Every line of a bulk order must be a BulkOrderLineRequest.');
            }
            $checked[] = $line;
        }

        return $checked;
    }
}
