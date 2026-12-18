<?php

declare(strict_types=1);
use Ak279642\LaravelInfrastructure\Tests\Support\AuthorizationChecks;

// Standalone checks for environments without Composer; not a substitute for Testbench.
spl_autoload_register(static function (string $class): void {
    $prefix = 'Ak279642\\LaravelInfrastructure\\';
    if (! str_starts_with($class, $prefix)) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $dir = str_starts_with($relative, 'Tests\\') ? 'tests/' : 'src/';
    if ($dir === 'tests/') {
        $relative = substr($relative, 6);
    }
    $file = dirname(__DIR__).'/'.$dir.str_replace('\\', '/', $relative).'.php';
    if (is_file($file)) {
        require $file;
    }
});
$count = 0;
AuthorizationChecks::run(static function (bool $ok, string $name) use (&$count): void {
    if (! $ok) {
        throw new RuntimeException('FAIL: '.$name);
    }
    echo 'PASS: '.$name.PHP_EOL;
    $count++;
});
echo "$count checks passed.".PHP_EOL;
