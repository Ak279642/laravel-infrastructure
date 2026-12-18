<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Tests\Unit;

use Ak279642\LaravelInfrastructure\Cache\CacheKey;
use PHPUnit\Framework\TestCase;

final class CacheKeyTest extends TestCase
{
    public function test_cache_key_is_identical_for_reordered_associative_parameters(): void
    {
        self::assertSame(
            CacheKey::make('users', [
                'status' => 'active',
                'page' => 2
            ]),
            CacheKey::make('users', [
                'page' => 2,
                'status' => 'active'
            ]),
        );
    }

    public function test_cache_key_ignores_item_order_for_unordered_arrays(): void
    {
        self::assertSame(
            CacheKey::make('users', ['ids' => CacheKey::unordered([3, 1, 2])]),
            CacheKey::make('users', ['ids' => CacheKey::unordered([1, 2, 3])]),
        );
    }

    public function test_cache_key_preserves_item_order_for_ordered_arrays(): void
    {
        self::assertNotSame(
            CacheKey::make('users', ['ids' => [3, 1, 2]]),
            CacheKey::make('users', ['ids' => [1, 2, 3]]),
        );
    }
}
