<?php

declare(strict_types=1);

use Ak279642\LaravelInfrastructure\Events\CanonicalJson;
use Ak279642\LaravelInfrastructure\Events\DeliveryFailure;
use Ak279642\LaravelInfrastructure\Events\EventEnvelope;
use Ak279642\LaravelInfrastructure\Events\RetryPolicy;

spl_autoload_register(static function (string $class): void {
    $prefix = 'Ak279642\\LaravelInfrastructure\\';
    if (str_starts_with($class, $prefix)) {
        require dirname(__DIR__).'/src/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
    }
});
$count = 0;
function check(bool $condition, string $name): void
{
    global $count;
    if (! $condition) {
        throw new RuntimeException('FAIL '.$name);
    }
    $count++;
    echo "PASS {$name}\n";
}
function rejects(callable $callback, string $name): void
{
    try {
        $callback();
    } catch (InvalidArgumentException|JsonException $e) {
        check(true, $name);

        return;
    }
    check(false, $name);
}
$id = EventEnvelope::uuid();
$event = new EventEnvelope($id, 'core', 'identity.changed', '1', 1, 1, 1700000000, [
    'b' => 2,
    'a' => 1
]);
check(EventEnvelope::fromArray(json_decode($event->encode(), true))->fingerprint() === $event->fingerprint(), 'envelope round trip');
check(strlen($event->fingerprint()) === 64, 'fingerprint length');
check(CanonicalJson::encode([
    'b' => 2,
    'a' => 1
]) === CanonicalJson::encode([
    'a' => 1,
    'b' => 2
]), 'canonical key order');
check(CanonicalJson::encode([1, 2]) !== CanonicalJson::encode([2, 1]), 'list order preserved');
check(CanonicalJson::encode([1]) !== CanonicalJson::encode([1.0]), 'number type preserved');
check(count(array_unique(array_map(fn () => EventEnvelope::uuid(), range(1, 100)))) === 100, 'unique UUID sample');
check($event->fingerprint() !== (new EventEnvelope($id, 'core', 'identity.changed', '1', 1, 1, 1700000000, ['a' => 2]))->fingerprint(), 'changed payload changes hash');
rejects(fn () => EventEnvelope::fromArray(array_replace($event->toArray(), ['schema_version' => '1'])), 'reject string schema version');
rejects(fn () => EventEnvelope::fromArray(array_replace($event->toArray(), ['source' => '../core'])), 'reject source traversal');
rejects(fn () => EventEnvelope::fromArray(array_replace($event->toArray(), ['event_id' => 'bad'])), 'reject invalid ID');
rejects(fn () => EventEnvelope::fromArray(array_replace($event->toArray(), ['aggregate_version' => 0])), 'reject zero version');
rejects(fn () => EventEnvelope::fromArray(array_replace($event->toArray(), ['payload' => ['x' => str_repeat('x', 262144)]])), 'reject oversized envelope');
rejects(fn () => CanonicalJson::encode(['x' => new stdClass]), 'reject non-JSON objects');
$p = new RetryPolicy(8, 5, 30, 120);
check($p->delay(1) === 5 && $p->delay(2) === 10 && $p->delay(3) === 20, 'exponential delay');
check($p->delay(8) === 30, 'delay cap');
rejects(fn () => new RetryPolicy(0), 'reject invalid max attempts');
rejects(fn () => new RetryPolicy(1, 5, 3), 'reject invalid delay cap');
rejects(fn () => new DeliveryFailure('secret with spaces'), 'reject unsafe error code');
check(! (new DeliveryFailure('REJECTED', false))->retryable, 'terminal error classification');
echo "{$count} checks passed\n";
