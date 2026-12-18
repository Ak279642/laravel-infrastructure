<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Http\Client;

use Illuminate\Container\Container;

final class ServiceEndpoint
{
    public static function allows(string $url): bool
    {
        $parts = parse_url($url);
        if (! is_array($parts) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['fragment']) || str_contains($url, '\\') || preg_match('/[\x00-\x20\x7f]/', $url)) {
            return false;
        }

        $scheme = strtolower($parts['scheme'] ?? '');
        if ($scheme === 'https') {
            return true;
        }

        return $scheme === 'http'
            && in_array(strtolower($parts['host']), ['127.0.0.1', 'localhost', '[::1]'], true)
            && Container::getInstance()->bound('config')
            && config('app.env') === 'local';
    }
}
