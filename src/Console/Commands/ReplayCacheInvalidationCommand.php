<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Console\Commands;

use Ak279642\LaravelInfrastructure\Cache\CacheInvalidationOutbox;
use Ak279642\LaravelInfrastructure\Events\RetryPolicy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class ReplayCacheInvalidationCommand extends Command
{
    protected $signature = 'infrastructure:cache-invalidation
        {--limit=25 : Maximum number of deliveries to attempt}
        {--status : Show outbox status counts}
        {--health : Report failed or stalled cache deliveries}
        {--max-age=300 : Maximum undelivered age in seconds}
        {--replay= : Requeue a terminally failed numeric outbox ID}
        {--prune-delivered : Preview old delivered cache payloads}
        {--days=90 : Retention age in days (minimum 30)}
        {--execute : Apply payload pruning; otherwise read-only}';

    protected $description = 'Deliver or inspect durable database cache invalidations';

    public function handle(CacheInvalidationOutbox $outbox, RetryPolicy $policy): int
    {
        $name = config('laravel-infrastructure.database.service_connection');
        if (! is_string($name) || ! (bool) config('laravel-infrastructure.auto_invalidation.durable', false)) {
            $this->error('Durable cache invalidation requires a configured service connection.');

            return self::FAILURE;
        }
        $connection = DB::connection($name);
        $store = $outbox->store($connection);
        if (
            (int) (bool) $this->option('status') + (int) (bool) $this->option('health') + (int) ($this->option('replay') !== null) + (int) (bool) $this->option('prune-delivered') > 1
            || ($this->option('execute') && ! $this->option('prune-delivered'))
        ) {
            $this->error('Choose one inspection or replay operation.');
            return self::FAILURE;
        }
        if ($this->option('prune-delivered')) {
            $days = filter_var($this->option('days'), FILTER_VALIDATE_INT, [
                'options' => [
                    'min_range' => 30,
                    'max_range' => 36500
                ]
            ]);
            $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, [
                'options' => [
                    'min_range' => 1,
                    'max_range' => 1000
                ]
            ]);
            if ($days === false || $limit === false) {
                $this->error('Invalid cache retention days or batch limit.');
                return self::FAILURE;
            }
            $execute = (bool) $this->option('execute');
            $count = $store->pruneDeliveredPayloads($days, $limit, $execute);
            $this->info(($execute ? 'Payloads pruned: ' : 'Eligible payloads in next batch: ').$count);
            return self::SUCCESS;
        }
        if ($this->option('health')) {
            $maxAge = filter_var($this->option('max-age'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($maxAge === false) {
                $this->error('Invalid maximum undelivered age.');
                return self::FAILURE;
            }
            $health = $store->health();
            foreach ($health as $key => $value) {
                $this->line("{$key}: {$value}");
            }
            return ($health['failed'] > 0 || $health['expired_leases'] > 0 || $health['oldest_undelivered_seconds'] > $maxAge)
                ? self::FAILURE : self::SUCCESS;
        }
        if ($this->option('status')) {
            $counts = $store->statusCounts();
            $this->table(array_keys($counts), [array_values($counts)]);

            return $counts['failed'] > 0 ? self::FAILURE : self::SUCCESS;
        }
        $replay = $this->option('replay');
        if ($replay !== null && (! ctype_digit($replay) || ! $store->replayFailed((int) $replay))) {
            $this->error('No failed cache invalidation matched that outbox ID.');

            return self::FAILURE;
        }
        $publisher = $outbox->publisher($connection, $policy);
        $limit = max(1, min(100, (int) $this->option('limit')));
        $failed = false;
        for ($attempt = 0; $attempt < $limit; $attempt++) {
            $result = $publisher->runOnce();
            if ($result === 'idle') {
                break;
            }
            $failed = $result !== 'delivered' || $failed;
        }

        return ($failed || $store->statusCounts()['failed'] > 0) ? self::FAILURE : self::SUCCESS;
    }
}
