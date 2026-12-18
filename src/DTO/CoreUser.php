<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\DTO;

use UnexpectedValueException;

final readonly class CoreUser
{
    public function __construct(
        public string $id,
        public string $name,
        public ?string $email,
        public ?string $mobileE164,
        public string $status,
        public int $profileVersion,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $id = $data['id'] ?? null;
        $name = $data['name'] ?? null;
        $status = $data['status'] ?? null;
        $profileVersion = $data['profile_version'] ?? null;
        $email = $data['email'] ?? null;
        $mobile = $data['mobile_e164'] ?? null;

        if (
            (! is_string($id) && ! is_int($id))
            || ! is_string($name)
            || ! is_string($status)
            || ! is_int($profileVersion)
            || $profileVersion < 0
            || ($email !== null && ! is_string($email))
            || ($mobile !== null && ! is_string($mobile))
        ) {
            throw new UnexpectedValueException('Core user payload does not match the shared DTO contract.');
        }

        $normalizedId = (string) $id;
        if (preg_match('/^[1-9][0-9]{0,19}$/D', $normalizedId) !== 1 || self::exceedsUnsignedBigInt($normalizedId)) {
            throw new UnexpectedValueException('Core user ID is outside the supported unsigned BIGINT range.');
        }

        return new self(
            id: $normalizedId,
            name: $name,
            email: $email,
            mobileE164: $mobile,
            status: $status,
            profileVersion: $profileVersion,
        );
    }

    private static function exceedsUnsignedBigInt(string $value): bool
    {
        $maximum = '18446744073709551615';

        return strlen($value) > strlen($maximum)
            || (strlen($value) === strlen($maximum) && strcmp($value, $maximum) > 0);
    }
}
