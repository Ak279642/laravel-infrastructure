<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Services;

use InvalidArgumentException;
use OpenSSLAsymmetricKey;
use RuntimeException;

/** Issues short-lived RS256 service-to-service JWTs from the Core service. */
final class ServiceTokenIssuer
{
    public function __construct(
        private readonly string $issuer,
        private readonly string $keyId,
        private readonly string $privateKey,
        private readonly int $maxTtlSeconds = 300,
    ) {}

    /**
     * @param  list<string>  $scopes
     */
    public function issue(
        string $clientId,
        string $audience,
        array $scopes,
        int $authorizationVersion,
        int $ttlSeconds = 300,
    ): string {
        $clientId = trim($clientId);
        $audience = trim($audience);
        $scopes = self::normalizeScopes($scopes);

        if (
            $this->issuer === ''
            || strlen($this->issuer) > 512
            || $clientId === ''
            || strlen($clientId) > 128
            || $audience === ''
            || strlen($audience) > 128
        ) {
            throw new InvalidArgumentException('Service token issuer, client ID and audience are required and must be bounded.');
        }

        if (preg_match('/^[A-Za-z0-9._-]+$/D', $this->keyId) !== 1) {
            throw new InvalidArgumentException('A valid service token key ID is required.');
        }

        if ($scopes === [] || count($scopes) > 64) {
            throw new InvalidArgumentException('Service tokens must contain between 1 and 64 scopes.');
        }

        if ($authorizationVersion < 0) {
            throw new InvalidArgumentException('Authorization version cannot be negative.');
        }

        if ($ttlSeconds < 1 || $ttlSeconds > $this->maxTtlSeconds) {
            throw new InvalidArgumentException('Service token TTL is outside the configured limit.');
        }

        $key = openssl_pkey_get_private($this->privateKey);
        if (! $key instanceof OpenSSLAsymmetricKey) {
            throw new RuntimeException('The configured service-token private key is invalid.');
        }

        $keyDetails = openssl_pkey_get_details($key);
        if (
            ! is_array($keyDetails)
            || ($keyDetails['type'] ?? null) !== OPENSSL_KEYTYPE_RSA
            || (int) ($keyDetails['bits'] ?? 0) < 2048
        ) {
            throw new RuntimeException('Service tokens require an RSA private key of at least 2048 bits.');
        }

        $now = time();
        $header = [
            'alg' => 'RS256',
            'typ' => 'JWT',
            'kid' => $this->keyId,
        ];
        $claims = [
            'iss' => $this->issuer,
            'aud' => $audience,
            'sub' => $clientId,
            'principal_type' => 'service',
            'scope' => $scopes,
            'iat' => $now,
            'nbf' => $now,
            'exp' => $now + $ttlSeconds,
            'jti' => bin2hex(random_bytes(16)),
            'authorization_version' => $authorizationVersion,
        ];

        $encodedHeader = self::encodeSegment($header);
        $encodedClaims = self::encodeSegment($claims);
        $signingInput = $encodedHeader.'.'.$encodedClaims;

        if (! openssl_sign($signingInput, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('The service token could not be signed.');
        }

        return $signingInput.'.'.rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
    }

    /**
     * @param  list<string>  $scopes
     * @return list<string>
     */
    private static function normalizeScopes(array $scopes): array
    {
        if (! array_is_list($scopes)) {
            throw new InvalidArgumentException('Service token scopes must be a list.');
        }

        $normalized = [];

        foreach ($scopes as $scope) {
            if (! is_string($scope)) {
                throw new InvalidArgumentException('Service token scopes must be strings.');
            }

            $scope = trim($scope);
            if ($scope === '' || strlen($scope) > 128 || preg_match('/^[A-Za-z0-9:._-]+$/D', $scope) !== 1) {
                throw new InvalidArgumentException('A service token contains an invalid scope.');
            }

            $normalized[] = $scope;
        }

        return array_values(array_unique($normalized));
    }

    private static function encodeSegment(array $value): string
    {
        return rtrim(strtr(
            base64_encode(json_encode(
                $value,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            )),
            '+/',
            '-_'
        ), '=');
    }
}
