<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Tests\Support;

use OpenSSLAsymmetricKey;
use RuntimeException;

final class RsaKeyPair
{
    private static int $count = 0;

    public static function generate(): array
    {
        if (! extension_loaded('openssl')) {
            throw new RuntimeException('ext-openssl is required for RS256 tests.');
        }

        self::$count++;
        $suffix = self::$count % 2 === 1 ? '' : '-2';
        $privatePath = __DIR__.'/test-private'.$suffix.'.pem';
        $publicPath = __DIR__.'/test-public'.$suffix.'.pem';
        $private = is_file($privatePath) ? file_get_contents($privatePath) : false;
        $public = is_file($publicPath) ? file_get_contents($publicPath) : false;
        if (is_string($private) && is_string($public) && $private !== '' && $public !== '') {
            return [$private, $public];
        }

        foreach (self::configPaths() as $config) {
            putenv('OPENSSL_CONF='.$config);
            $options = [
                'private_key_bits' => 2048,
                'private_key_type' => OPENSSL_KEYTYPE_RSA,
            ];
            $key = openssl_pkey_new($options);
            if (! $key instanceof OpenSSLAsymmetricKey) {
                continue;
            }

            $private = '';
            $details = openssl_pkey_get_details($key);
            if (
                openssl_pkey_export($key, $private)
                && is_array($details)
                && is_string($details['key'] ?? null)
            ) {
                return [$private, $details['key']];
            }
        }

        $errors = [];
        while (($error = openssl_error_string()) !== false) {
            $errors[] = $error;
        }

        throw new RuntimeException('Unable to generate a 2048-bit RSA key: '.implode('; ', $errors));
    }

    private static function configPaths(): array
    {
        $paths = [];
        $configured = getenv('OPENSSL_CONF');
        if (is_string($configured) && is_file($configured)) {
            $paths[] = $configured;
        }

        $binaryDirectory = dirname(PHP_BINARY);
        $paths[] = $binaryDirectory.'/extras/ssl/openssl.cnf';
        $paths[] = $binaryDirectory.'/extras/ssl/openssl.cnf.dist';
        $paths[] = '/etc/ssl/openssl.cnf';
        $paths[] = '/etc/pki/tls/openssl.cnf';

        return array_values(array_unique(array_filter($paths, 'is_file')));
    }
}
