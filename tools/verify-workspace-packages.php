<?php

declare(strict_types=1);

/**
 * Check the local development packages before Laravel package discovery.
 * This deliberately runs without loading Composer or booting the application.
 */
function readPackageJson(string $path): array
{
    if (! is_file($path)) {
        throw new RuntimeException('Missing '.$path.'. Resolve Composer dependencies first.');
    }

    $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    if (! is_array($data)) {
        throw new RuntimeException('Invalid package metadata: '.$path);
    }

    return $data;
}

function packageIndex(array $packages): array
{
    return array_column($packages, null, 'name');
}

function samePackagePath(string $left, string $right): bool
{
    $leftPath = realpath($left);
    $rightPath = realpath($right);
    if ($leftPath === false || $rightPath === false) {
        return false;
    }

    return DIRECTORY_SEPARATOR === '\\'
        ? strcasecmp($leftPath, $rightPath) === 0
        : $leftPath === $rightPath;
}

function packageFileHashes(string $directory): array
{
    $hashes = [];
    $paths = ['src', 'config', 'resources'];
    foreach ($paths as $path) {
        $root = $directory.'/'.$path;
        if (! is_dir($root)) {
            continue;
        }

        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($files as $file) {
            if ($file->isFile()) {
                $relative = $path.'/'.str_replace('\\', '/', $files->getSubPathname());
                $hash = hash_file('sha256', $file->getPathname());
                if ($hash === false) {
                    throw new RuntimeException('Unable to hash '.$relative.'.');
                }
                $hashes[$relative] = $hash;
            }
        }
    }

    $manifestHash = hash_file('sha256', $directory.'/composer.json');
    if ($manifestHash === false) {
        throw new RuntimeException('Unable to hash the package manifest.');
    }
    $hashes['composer.json'] = $manifestHash;
    ksort($hashes);

    return $hashes;
}

try {
    $application = getcwd();
    if ($application === false) {
        throw new RuntimeException('Run this check from buyback or central-admin.');
    }
    $manifest = readPackageJson($application.'/composer.json');
    $sdkDirectory = match ($manifest['name'] ?? null) {
        'laravel/laravel' => '../central-admin/packages/core-sdk',
        'tap2cash/central-admin' => 'packages/core-sdk',
        default => throw new RuntimeException('Run this check from buyback or central-admin.'),
    };
    $expected = [
        'ak279642/laravel-infrastructure' => [
            'directory' => '../laravel-infrastructure',
            'version' => '1.6.3-dev',
            'required_file' => 'src/Models/Concerns/GuardsForeignOwnedModel.php',
        ],
        'tap2cash/core-sdk' => [
            'directory' => $sdkDirectory,
            'version' => '2.1.0-dev',
            'required_file' => 'src/UsesCentralReference.php',
        ],
    ];

    $lock = readPackageJson($application.'/composer.lock');
    $installed = readPackageJson($application.'/vendor/composer/installed.json');
    $lockedPackages = packageIndex(array_merge($lock['packages'] ?? [], $lock['packages-dev'] ?? []));
    $installedPackages = packageIndex($installed['packages'] ?? $installed);

    foreach ($expected as $name => $details) {
        $source = $application.'/'.$details['directory'];
        $destination = $application.'/vendor/'.$name;
        if (! is_file($source.'/'.$details['required_file'])) {
            throw new RuntimeException('Local source is missing '.$name.'/'.$details['required_file'].'. Restore the bundled development package.');
        }

        foreach (['lock' => $lockedPackages, 'vendor' => $installedPackages] as $label => $packages) {
            $package = $packages[$name] ?? [];
            $dist = $package['dist'] ?? [];
            $url = $dist['url'] ?? null;
            if (($dist['type'] ?? null) !== 'path'
                || ! is_string($url)
                || ! samePackagePath($url, $source)
                || ltrim((string) ($package['version'] ?? ''), 'v') !== $details['version']) {
                throw new RuntimeException($label.' does not resolve '.$name.' to the expected local workspace package.');
            }
        }

        if (! is_file($destination.'/composer.json') || ! is_file($destination.'/'.$details['required_file'])) {
            throw new RuntimeException('Installed '.$name.' is incomplete. Reinstall the local package.');
        }

        $sourceHashes = packageFileHashes($source);
        $installedHashes = packageFileHashes($destination);
        if ($sourceHashes !== $installedHashes) {
            $differences = array_keys(array_diff_assoc($sourceHashes, $installedHashes) + array_diff_assoc($installedHashes, $sourceHashes));
            throw new RuntimeException('Installed '.$name.' is stale or differs from local source: '.implode(', ', array_slice($differences, 0, 5)).'.');
        }

        echo 'PASS: '.$name.' uses the current local workspace package.'.PHP_EOL;
    }
} catch (Throwable $exception) {
    fwrite(STDERR, 'Local package verification failed: '.$exception->getMessage().PHP_EOL);
    fwrite(STDERR, 'Run the documented Composer update and reinstall commands with --no-scripts, then retry package discovery.'.PHP_EOL);
    exit(1);
}
