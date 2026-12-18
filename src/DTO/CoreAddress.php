<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\DTO;

use UnexpectedValueException;

final readonly class CoreAddress
{
    public function __construct(
        public string $id,
        public string $userId,
        public ?string $stateId,
        public ?string $cityId,
        public ?string $areaId,
        public ?string $pincodeId,
        public string $type,
        public ?string $street,
        public ?string $flatNo,
        public int|float|null $latitude,
        public int|float|null $longitude,
        public int $version,
        public ?string $archivedAt,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $id = $data['id'] ?? null;
        $userId = $data['user_id'] ?? null;
        $type = $data['type'] ?? null;
        $version = $data['version'] ?? null;
        $optionalIds = ['state_id', 'city_id', 'area_id', 'pincode_id'];

        if (
            (! is_string($id) && ! is_int($id))
            || (! is_string($userId) && ! is_int($userId))
            || ! is_string($type)
            || ! is_int($version)
            || $version < 0
        ) {
            throw new UnexpectedValueException('Core address payload does not match the shared DTO contract.');
        }

        foreach ([
            'id' => (string) $id,
            'user_id' => (string) $userId
        ] as $field => $value) {
            if (! self::isUnsignedBigInt($value)) {
                throw new UnexpectedValueException('Core address identifiers must be positive unsigned BIGINT values.');
            }
        }

        foreach ($optionalIds as $field) {
            if (array_key_exists($field, $data) && $data[$field] !== null) {
                $value = $data[$field];
                if ((! is_int($value) && ! is_string($value)) || ! self::isUnsignedBigInt((string) $value)) {
                    throw new UnexpectedValueException('Core address geography IDs must be positive unsigned BIGINT values when supplied.');
                }
            }
        }

        foreach (['street', 'flat_no', 'archived_at'] as $field) {
            if (isset($data[$field]) && ! is_string($data[$field])) {
                throw new UnexpectedValueException('Core address text fields must be strings when supplied.');
            }
        }

        foreach (['latitude', 'longitude'] as $field) {
            if (isset($data[$field]) && ! is_int($data[$field]) && ! is_float($data[$field])) {
                throw new UnexpectedValueException('Core address coordinates must be numeric when supplied.');
            }
        }

        return new self(
            id: (string) $id,
            userId: (string) $userId,
            stateId: isset($data['state_id']) ? (string) $data['state_id'] : null,
            cityId: isset($data['city_id']) ? (string) $data['city_id'] : null,
            areaId: isset($data['area_id']) ? (string) $data['area_id'] : null,
            pincodeId: isset($data['pincode_id']) ? (string) $data['pincode_id'] : null,
            type: $type,
            street: $data['street'] ?? null,
            flatNo: $data['flat_no'] ?? null,
            latitude: $data['latitude'] ?? null,
            longitude: $data['longitude'] ?? null,
            version: $version,
            archivedAt: $data['archived_at'] ?? null,
        );
    }

    private static function isUnsignedBigInt(string $value): bool
    {
        $maximum = '18446744073709551615';

        return preg_match('/^[1-9][0-9]{0,19}$/D', $value) === 1
            && strlen($value) <= strlen($maximum)
            && (strlen($value) < strlen($maximum) || strcmp($value, $maximum) <= 0);
    }
}
