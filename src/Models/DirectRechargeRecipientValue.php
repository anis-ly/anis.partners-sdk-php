<?php

declare(strict_types=1);

namespace Anis\Partners\Models;

/** Holds one recipient detail as stored, with the name Anis shows for it. */
final readonly class DirectRechargeRecipientValue implements \JsonSerializable
{
    use WireJsonSerialization {
        jsonSerialize as private serializeMembers;
    }

    public function __construct(
        public string $key,
        public ?LocalizedText $name,
        public string $value,
        public ?string $valueName,
    ) {}

    /**
     * Reads the wire members; an optional member that is absent stays null instead of receiving an invented value.
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(#[\SensitiveParameter] array $data): self
    {
        return new self(
            ModelData::requiredString($data, 'key'),
            self::optional($data, 'name', LocalizedText::fromArray(...)),
            ModelData::requiredString($data, 'value'),
            ModelData::nullableString($data, 'valueName'),
        );
    }

    /**
     * @template T of object
     * @param array<array-key, mixed> $data
     * @param callable(array<array-key, mixed>): T $hydrate
     * @return T|null
     */
    private static function optional(array $data, string $key, callable $hydrate): ?object
    {
        $value = ModelData::object($data, $key);

        return $value === null ? null : $hydrate($value);
    }

    /**
     * Writes the members that are present, and always the value: an optional detail the buyer left out is an empty string.
     * @return array<array-key, mixed>
     */
    public function jsonSerialize(): array
    {
        $members = array_filter($this->serializeMembers(), static fn(mixed $member): bool => $member !== null);
        $members['value'] = $this->value;

        return $members;
    }

    /**
     * Hides the recipient's personal data from var_dump and print_r.
     * @return array<array-key, mixed>
     */
    public function __debugInfo(): array
    {
        return array_replace(get_object_vars($this), [
            'value' => '<redacted>',
            'valueName' => $this->valueName === null ? null : '<redacted>',
        ]);
    }
}
