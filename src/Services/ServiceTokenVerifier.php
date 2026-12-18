<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Services;

use OpenSSLAsymmetricKey;
use Throwable;

/** Verifies Core-issued RS256 service tokens for a single receiving audience. */
final class ServiceTokenVerifier
{
    /**
     * @param  array<string, string>  $publicKeys  Map of key ID to PEM public key.
     */
    public function __construct(
        private readonly string $issuer,
        private readonly string $audience,
        private readonly array $publicKeys,
        private readonly int $leewaySeconds = 30,
        private readonly int $maxTtlSeconds = 300,
    ) {}

    public function verify(string $token, ?int $now = null): ServiceTokenClaims
    {
        try {
            return $this->verifyOrFail($token, $now ?? time());
        } catch (InvalidServiceTokenException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new InvalidServiceTokenException;
        }
    }

    private function verifyOrFail(string $token, int $now): ServiceTokenClaims
    {
        if ($this->issuer === '' || $this->audience === '' || strlen($token) > 16384) {
            throw new InvalidServiceTokenException;
        }

        $parts = explode('.', $token);
        if (count($parts) !== 3 || in_array('', $parts, true)) {
            throw new InvalidServiceTokenException;
        }

        $header = self::decodeSegment($parts[0]);
        $claims = self::decodeSegment($parts[1]);

        if (
            ($header['alg'] ?? null) !== 'RS256'
            || ($header['typ'] ?? 'JWT') !== 'JWT'
            || array_key_exists('crit', $header)
            || (isset($header['b64']) && $header['b64'] !== true)
        ) {
            throw new InvalidServiceTokenException;
        }

        $keyId = $header['kid'] ?? null;
        if (
            ! is_string($keyId)
            || preg_match('/^[A-Za-z0-9._-]{1,128}$/D', $keyId) !== 1
            || ! isset($this->publicKeys[$keyId])
        ) {
            throw new InvalidServiceTokenException;
        }

        $publicKey = openssl_pkey_get_public($this->publicKeys[$keyId]);
        if (! $publicKey instanceof OpenSSLAsymmetricKey) {
            throw new InvalidServiceTokenException;
        }

        $keyDetails = openssl_pkey_get_details($publicKey);
        if (
            ! is_array($keyDetails)
            || ($keyDetails['type'] ?? null) !== OPENSSL_KEYTYPE_RSA
            || (int) ($keyDetails['bits'] ?? 0) < 2048
        ) {
            throw new InvalidServiceTokenException;
        }

        $signature = self::decodeBase64Url($parts[2]);
        $verified = openssl_verify(
            $parts[0].'.'.$parts[1],
            $signature,
            $publicKey,
            OPENSSL_ALGO_SHA256,
        );

        if ($verified !== 1) {
            throw new InvalidServiceTokenException;
        }

        $issuer = $claims['iss'] ?? null;
        $subject = $claims['sub'] ?? null;
        $principalType = $claims['principal_type'] ?? null;
        $audiences = $claims['aud'] ?? null;
        $issuedAt = $claims['iat'] ?? null;
        $notBefore = $claims['nbf'] ?? $issuedAt;
        $expiresAt = $claims['exp'] ?? null;
        $tokenId = $claims['jti'] ?? null;
        $authorizationVersion = $claims['authorization_version'] ?? null;

        if (
            $issuer !== $this->issuer
            || ! is_string($subject)
            || trim($subject) === ''
            || $principalType !== 'service'
            || ! self::containsAudience($audiences, $this->audience)
            || ! is_int($issuedAt)
            || ! is_int($notBefore)
            || ! is_int($expiresAt)
            || ! is_string($tokenId)
            || preg_match('/^[A-Za-z0-9._:-]{1,128}$/D', $tokenId) !== 1
            || ! is_int($authorizationVersion)
            || $authorizationVersion < 0
        ) {
            throw new InvalidServiceTokenException;
        }

        $leeway = max(0, $this->leewaySeconds);
        $maxTtl = max(1, $this->maxTtlSeconds);

        if (
            $expiresAt <= $issuedAt
            || $notBefore > $expiresAt
            || ($expiresAt - $issuedAt) > $maxTtl
            || $expiresAt <= ($now - $leeway)
            || $issuedAt > ($now + $leeway)
            || $notBefore > ($now + $leeway)
        ) {
            throw new InvalidServiceTokenException;
        }

        $scopes = self::normalizeScopes($claims['scope'] ?? null);
        if ($scopes === []) {
            throw new InvalidServiceTokenException;
        }

        return new ServiceTokenClaims(
            issuer: $issuer,
            clientId: $subject,
            audience: $this->audience,
            scopes: $scopes,
            issuedAt: $issuedAt,
            notBefore: $notBefore,
            expiresAt: $expiresAt,
            tokenId: $tokenId,
            authorizationVersion: $authorizationVersion,
        );
    }

    private static function containsAudience(mixed $audiences, string $expected): bool
    {
        if (is_string($audiences)) {
            return hash_equals($expected, $audiences);
        }

        // A service credential is bound to exactly one receiving service.
        return is_array($audiences) && array_is_list($audiences)
            && count($audiences) === 1 && is_string($audiences[0])
            && hash_equals($expected, $audiences[0]);
    }

    /**
     * @return list<string>
     */
    private static function normalizeScopes(mixed $scopes): array
    {
        if (is_string($scopes)) {
            $scopes = preg_split('/\s+/', trim($scopes), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }

        if (! is_array($scopes) || ! array_is_list($scopes) || count($scopes) > 64) {
            return [];
        }

        $normalized = [];

        foreach ($scopes as $scope) {
            if (
                ! is_string($scope)
                || strlen($scope) > 128
                || preg_match('/^[A-Za-z0-9:._-]+$/D', $scope) !== 1
            ) {
                return [];
            }

            $normalized[] = $scope;
        }

        return array_values(array_unique($normalized));
    }

    /**
     * @return array<string, mixed>
     */
    private static function decodeSegment(string $segment): array
    {
        $decoded = self::decodeBase64Url($segment);
        $value = json_decode($decoded, true, 32, JSON_THROW_ON_ERROR);

        if (! is_array($value)) {
            throw new InvalidServiceTokenException;
        }

        return $value;
    }

    private static function decodeBase64Url(string $value): string
    {
        if ($value === '' || preg_match('/^[A-Za-z0-9_-]+$/D', $value) !== 1) {
            throw new InvalidServiceTokenException;
        }

        $base64 = strtr($value, '-_', '+/');
        $base64 .= str_repeat('=', (4 - (strlen($base64) % 4)) % 4);
        $decoded = base64_decode($base64, true);

        if (! is_string($decoded)) {
            throw new InvalidServiceTokenException;
        }

        return $decoded;
    }
}
