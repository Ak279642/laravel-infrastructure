<?php

declare(strict_types=1);

$opensslConfig = getenv('OPENSSL_CONF');
if (! is_string($opensslConfig) || ! is_file($opensslConfig)) {
    $candidates = [
        dirname(PHP_BINARY).'/extras/ssl/openssl.cnf',
        dirname(PHP_BINARY).'/extras/ssl/openssl.cnf.dist',
        '/etc/ssl/openssl.cnf',
        '/etc/pki/tls/openssl.cnf',
    ];
    foreach ($candidates as $candidate) {
        if (is_file($candidate)) {
            putenv('OPENSSL_CONF='.$candidate);
            break;
        }
    }
}

require dirname(__DIR__).'/vendor/autoload.php';
