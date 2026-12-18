<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Console\Commands;

use Ak279642\LaravelInfrastructure\Events\EventStore;
use Illuminate\Console\Command;

final class PruneDeliveredEventPayloadsCommand extends Command
{
    protected $signature = 'infrastructure:prune-delivered-event-payloads
        {--days=90 : Retain delivered payloads for at least this many days (minimum 30)}
        {--limit=500 : Maximum payloads to prune in one execution (maximum 1000)}
        {--execute : Apply pruning; default is a read-only preview}';

    protected $description = 'Prune old delivered outbox payloads without removing event identities or deduplication records';

    public function handle(EventStore $store): int
    {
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
            $this->error('Invalid retention days or batch limit.');

            return self::FAILURE;
        }
        $execute = (bool) $this->option('execute');
        $count = $store->pruneDeliveredPayloads($days, $limit, $execute);
        $this->info(($execute ? 'Payloads pruned: ' : 'Eligible payloads in next batch: ').$count);
        $this->line('Event identities, fingerprints, inbox and idempotency records are retained.');

        return self::SUCCESS;
    }
}
