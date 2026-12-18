<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Cache;

use InvalidArgumentException;

/** Deny persistent observed query caching for explicitly sensitive shared tables. */
final class ObservedTablePolicy
{
    /** @return list<string> */
    private static function deniedTags(): array
    {
        // Config is normally immutable during a worker lifetime. Recompile only
        // if it changes (including in tests), rather than hash each table per query.
        static $compiledMapping = null;
        static $compiledTags = [];
        $mapping = config('laravel-infrastructure.cache.non_cacheable_shared_tables', []);
        if ($mapping === $compiledMapping && is_array($mapping)) {
            return $compiledTags;
        }
        if (! is_array($mapping)) {
            throw new InvalidArgumentException('Non-cacheable shared tables must be a database identity map.');
        }
        $tags = [];
        foreach ($mapping as $identity => $tables) {
            if (! is_string($identity) || ! is_array($tables) || ! array_is_list($tables)) {
                throw new InvalidArgumentException('Invalid non-cacheable shared table configuration.');
            }
            foreach ($tables as $table) {
                if (! is_string($table)) {
                    throw new InvalidArgumentException('A non-cacheable table must be a physical table name.');
                }
                $tags[] = SqlCacheDependency::forTable($identity, $table)[1];
            }
        }
        $compiledMapping = $mapping;
        return $compiledTags = array_values(array_unique($tags));
    }

    public static function validateConfiguration(): void
    {
        self::deniedTags();
    }

    /** Includes row-partition and untracked-write fallback tags, not just whole-table tags. */
    public static function permits(array $dependencies): bool
    {
        $denied = self::deniedTags();
        foreach ($dependencies as $tag) {
            foreach ($denied as $tableTag) {
                if ($tag === $tableTag || str_starts_with($tag, $tableTag.':')) {
                    return false;
                }
            }
        }
        return true;
    }
}
