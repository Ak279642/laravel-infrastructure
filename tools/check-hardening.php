<?php

declare(strict_types=1);

use Ak279642\LaravelInfrastructure\Database\MigrationConnectionGuard;
use Ak279642\LaravelInfrastructure\Database\SqlStatement;
use Ak279642\LaravelInfrastructure\Logging\LogContextRedactor;

function config(string $key, mixed $default = null): mixed
{
    return $default;
}
spl_autoload_register(static function (string $class): void {
    $prefix = 'Ak279642\\LaravelInfrastructure\\';
    if (str_starts_with($class, $prefix)) {
        $path = dirname(__DIR__).'/src/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
        if (is_file($path)) {
            require $path;
        }
    }
});
$count = 0;
function check(bool $ok, string $name): void
{
    global $count;
    if (! $ok) {
        throw new RuntimeException('FAILED: '.$name);
    }
    $count++;
    echo "PASS: $name\n";
}
foreach ([
    'SELECT * FROM users',
    '/* lookup */ SELECT id FROM users',
    'WITH active_users AS (SELECT id FROM users) SELECT * FROM active_users',
    'SHOW TABLES',
    'DESCRIBE users',
    'PRAGMA table_info(users)',
    "SELECT 'a;b' FROM users",
    'EXPLAIN SELECT * FROM users',
    "SELECT 'UPDATE' AS label",
    'SELECT 1; -- trailing comment',
] as $sql) {
    check(SqlStatement::isReadOnly($sql), 'read permitted: '.$sql);
}
foreach ([
    'UPDATE users SET active=0',
    'DELETE FROM users',
    'CREATE TABLE a (id INT)',
    'SELECT * INTO copied FROM users',
    'SELECT * FROM users FOR UPDATE',
    'SELECT * FROM users FOR NO KEY UPDATE',
    'SELECT * FROM users FOR KEY SHARE',
    'SELECT * FROM users LOCK IN SHARE MODE',
    'PRAGMA foreign_keys = OFF',
    'WITH removed AS (DELETE FROM users RETURNING id) SELECT * FROM removed',
    'WITH changed AS (UPDATE users SET active=0 RETURNING id) SELECT * FROM changed',
    'EXPLAIN (ANALYZE TRUE) DELETE FROM users',
    'EXPLAIN ANALYZE SELECT * FROM users',
    '/*!50000 SELECT * FROM users */',
    '/*M!100100 DELETE FROM users */',
    'SELECT 1; DELETE FROM users',
    'SELECT 1; -- test'."\n".'SELECT 2',
] as $sql) {
    check(! SqlStatement::isReadOnly($sql), 'read rejected: '.str_replace("\n", ' ', $sql));
}
foreach ([
    'CREATE TABLE a (id INT)',
    'DROP TABLE a',
    'SELECT * INTO copied FROM users',
    '/*M!100100 DROP TABLE a */',
    'SELECT 1; DROP TABLE a'
] as $sql) {
    check(MigrationConnectionGuard::requiresOwnedConnection($sql), 'ownership required: '.$sql);
}
foreach (['SELECT * FROM users', 'UPDATE users SET active = 1'] as $sql) {
    check(! MigrationConnectionGuard::requiresOwnedConnection($sql), 'migration guard retains DDL-only contract: '.$sql);
}
check(LogContextRedactor::redact('Basic Y2xpZW50OnNlY3JldA==') === 'Basic ********', 'Basic authorization redacted');
check(LogContextRedactor::redact('Bearer abc.def.ghi') === 'Bearer ********', 'Bearer authorization redacted');
check(LogContextRedactor::redact(
    new class
    {
        public function __toString(): string
        {
            return 'Basic Y2xpZW50OnNlY3JldA==';
        }
    }
) === 'Basic ********', 'stringable credentials redacted');
check(LogContextRedactor::redact([
    'Authorization' => 'Basic secret',
    'safe' => 'visible'
]) === [
    'Authorization' => '********',
    'safe' => 'visible'
], 'key redaction preserved');
echo "Hardening checks: $count passed.\n";
