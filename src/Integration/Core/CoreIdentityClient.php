<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Integration\Core;

use Ak279642\LaravelInfrastructure\DTO\CoreAddress;
use Ak279642\LaravelInfrastructure\DTO\CoreUser;
use Ak279642\LaravelInfrastructure\Exceptions\CoreApiException;
use InvalidArgumentException;
use UnexpectedValueException;

/** Typed read-only client for Core-owned customer identity and addresses. */
final readonly class CoreIdentityClient
{
    public function __construct(private CoreApiClient $client)
    {
    }

    public function getUser(int|string $userId): CoreUser
    {
        $id = self::normalizeId($userId);
        $response = $this->client->request('GET', '/internal/v1/users/'.$id, ['users.read']);

        if (! is_array($response->data)) {
            throw new CoreApiException('Core user response data is invalid.', $response->statusCode, 'CORE_INVALID_USER');
        }

        try {
            $user = CoreUser::fromArray($response->data);
            if ($user->id !== $id) {
                throw new UnexpectedValueException('Core returned a different customer ID.');
            }

            return $user;
        } catch (UnexpectedValueException $exception) {
            throw new CoreApiException(
                'Core user response does not match the shared DTO contract.',
                $response->statusCode,
                'CORE_INVALID_USER',
                [],
                $response->correlationId,
                false,
                $exception
            );
        }
    }

    /** @return list<CoreAddress> */
    public function getAddressesForUser(int|string $userId): array
    {
        $id = self::normalizeId($userId);
        $response = $this->client->request('GET', '/internal/v1/users/'.$id.'/addresses', ['addresses.read']);

        if (! is_array($response->data) || ! array_is_list($response->data)) {
            throw new CoreApiException(
                'Core address collection response is invalid.',
                $response->statusCode,
                'CORE_INVALID_ADDRESS_COLLECTION',
                [],
                $response->correlationId
            );
        }

        $addresses = [];
        foreach ($response->data as $row) {
            if (! is_array($row)) {
                throw new CoreApiException(
                    'Core address collection contains an invalid item.',
                    $response->statusCode,
                    'CORE_INVALID_ADDRESS_COLLECTION',
                    [],
                    $response->correlationId
                );
            }
            try {
                $addresses[] = CoreAddress::fromArray($row);
            } catch (UnexpectedValueException $exception) {
                throw new CoreApiException(
                    'Core address item does not match the shared DTO contract.',
                    $response->statusCode,
                    'CORE_INVALID_ADDRESS',
                    [],
                    $response->correlationId,
                    false,
                    $exception
                );
            }
        }

        return $addresses;
    }

    public function getAddress(int|string $userId, int|string $addressId): CoreAddress
    {
        $user = self::normalizeId($userId);
        $address = self::normalizeId($addressId);
        $response = $this->client->request(
            'GET',
            '/internal/v1/users/'.$user.'/addresses/'.$address,
            ['addresses.read'],
        );

        if (! is_array($response->data)) {
            throw new CoreApiException('Core address response data is invalid.', $response->statusCode, 'CORE_INVALID_ADDRESS');
        }

        try {
            return CoreAddress::fromArray($response->data);
        } catch (UnexpectedValueException $exception) {
            throw new CoreApiException(
                'Core address response does not match the shared DTO contract.',
                $response->statusCode,
                'CORE_INVALID_ADDRESS',
                [],
                $response->correlationId,
                false,
                $exception
            );
        }
    }

    public static function normalizeId(int|string $id): string
    {
        $id = (string) $id;
        $maximum = '18446744073709551615';
        if (
            preg_match('/^[1-9][0-9]{0,19}$/D', $id) !== 1
            || strlen($id) > strlen($maximum)
            || (strlen($id) === strlen($maximum) && strcmp($id, $maximum) > 0)
        ) {
            throw new InvalidArgumentException('Core identity IDs must be positive unsigned numeric identifiers.');
        }

        return $id;
    }
}
