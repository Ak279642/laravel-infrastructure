<?php

declare(strict_types=1);

return [
    'cache' => [
        'store' => env('LARAVEL_INFRASTRUCTURE_CACHE_STORE'),
        'namespace' => env('LARAVEL_INFRASTRUCTURE_CACHE_NAMESPACE'),
        'dependency_store' => env('LARAVEL_INFRASTRUCTURE_CACHE_DEPENDENCY_STORE'),
        'dependency_namespace' => env('LARAVEL_INFRASTRUCTURE_CACHE_DEPENDENCY_NAMESPACE'),
        'non_cacheable_shared_tables' => [],
        'shared' => filter_var(
            env('LARAVEL_INFRASTRUCTURE_SHARED_CACHE_ENABLED', false),
            FILTER_VALIDATE_BOOLEAN,
        ) ? [
            'default' => [
                'store' => env(
                    'LARAVEL_INFRASTRUCTURE_SHARED_CACHE_STORE',
                    env('LARAVEL_INFRASTRUCTURE_CACHE_STORE', env('CACHE_STORE')),
                ),
                'namespace' => env('LARAVEL_INFRASTRUCTURE_SHARED_CACHE_NAMESPACE'),
                'databases' => array_values(array_filter(array_map(
                    'trim',
                    explode(',', (string) env('LARAVEL_INFRASTRUCTURE_SHARED_CACHE_DATABASES', '')),
                ), static fn (string $identity): bool => $identity !== '')),
            ],
        ] : [],
    ],
    // Opt in by naming the local service and configuring its owned connection.
    // The host must explicitly migrate its event tables and bind EventTransport.
    'events' => [
        'service' => env('LARAVEL_INFRASTRUCTURE_EVENT_SERVICE'),
        'max_attempts' => 8,
        'base_delay_seconds' => 5,
        'max_delay_seconds' => 900,
        'lease_seconds' => 120,
        'payload_retention_enabled' => (bool) env('LARAVEL_INFRASTRUCTURE_EVENT_PAYLOAD_RETENTION_ENABLED', false),
        'payload_retention_days' => (int) env('LARAVEL_INFRASTRUCTURE_EVENT_PAYLOAD_RETENTION_DAYS', 90),
    ],
    // Multi-service database boundaries. Credentials and physical connection
    // definitions remain in the host application's config/database.php.
    'database' => [
        'service_connection' => env('LARAVEL_INFRASTRUCTURE_SERVICE_CONNECTION'),
        // Include legacy aliases (such as `mysql`) only while they point to
        // this service's own database. The guard is opt-in until configured.
        'owned_connections' => [],
        'service_connections' => [],
        'cache_identities' => [],
        // Laravel connection name => [physical database/schema => logical identity].
        'cache_qualified_identities' => [],
        'scoped_write_tables' => [],
        'qualified_write_guard' => (bool) env('LARAVEL_INFRASTRUCTURE_QUALIFIED_WRITE_GUARD', false),
        'reference_connection' => env('LARAVEL_INFRASTRUCTURE_REFERENCE_CONNECTION'),
        // Configure read-only DB credentials for these connections as well.
        'reference_connections' => [],
        'migration_guard' => [
            'enabled' => (bool) env('LARAVEL_INFRASTRUCTURE_MIGRATION_GUARD_ENABLED', false),
        ],
    ],

    // Service-to-service JWTs. The issuer uses a private RSA key; consumers
    // configure public_keys as key_id => PEM.
    'service_auth' => [
        'issuer' => env('LARAVEL_INFRASTRUCTURE_SERVICE_TOKEN_ISSUER'),
        'audience' => env('LARAVEL_INFRASTRUCTURE_SERVICE_TOKEN_AUDIENCE'),
        'request_attribute' => env('LARAVEL_INFRASTRUCTURE_SERVICE_TOKEN_REQUEST_ATTRIBUTE'),
        'active_key_id' => env('LARAVEL_INFRASTRUCTURE_SERVICE_TOKEN_KEY_ID'),
        'private_key' => env('LARAVEL_INFRASTRUCTURE_SERVICE_TOKEN_PRIVATE_KEY'),
        'private_key_path' => env('LARAVEL_INFRASTRUCTURE_SERVICE_TOKEN_PRIVATE_KEY_PATH'),
        'public_keys' => [],
        'leeway_seconds' => max(0, (int) env('LARAVEL_INFRASTRUCTURE_SERVICE_TOKEN_LEEWAY_SECONDS', 30)),
        'max_ttl_seconds' => max(1, (int) env('LARAVEL_INFRASTRUCTURE_SERVICE_TOKEN_MAX_TTL_SECONDS', 300)),
    ],

    // Workforce credentials are verified by a host-provided trusted adapter.
    // Authorization requires a fresh Core state provider on every decision.
    'workforce_auth' => [
        'issuer' => env('LARAVEL_INFRASTRUCTURE_WORKFORCE_TOKEN_ISSUER'),
        'audience' => env('LARAVEL_INFRASTRUCTURE_WORKFORCE_TOKEN_AUDIENCE'),
    ],

    // Outbound service SDK configuration. The token endpoint contract is
    // POST /internal/v1/service-tokens using OAuth-style client credentials.
    // The receiving service must authenticate the provisioned client and restrict
    // the issued audience/scopes against its authoritative service_clients data.
    'core_client' => [
        'base_url' => env('LARAVEL_INFRASTRUCTURE_CORE_BASE_URL'),
        'token_path' => env('LARAVEL_INFRASTRUCTURE_CORE_TOKEN_PATH', '/internal/v1/service-tokens'),
        'client_id' => env('LARAVEL_INFRASTRUCTURE_CORE_CLIENT_ID'),
        'client_secret' => env('LARAVEL_INFRASTRUCTURE_CORE_CLIENT_SECRET'),
        'audience' => env('LARAVEL_INFRASTRUCTURE_CORE_AUDIENCE'),
        'allowed_scopes' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('LARAVEL_INFRASTRUCTURE_CORE_ALLOWED_SCOPES', 'users.read,addresses.read')),
        ), static fn (string $scope): bool => $scope !== '')),
        'timeout_seconds' => max(1, (int) env('LARAVEL_INFRASTRUCTURE_CORE_TIMEOUT_SECONDS', 8)),
        'connect_timeout_seconds' => max(1, (int) env('LARAVEL_INFRASTRUCTURE_CORE_CONNECT_TIMEOUT_SECONDS', 3)),
        'max_attempts' => max(1, min(3, (int) env('LARAVEL_INFRASTRUCTURE_CORE_MAX_ATTEMPTS', 2))),
        'retry_delay_ms' => max(0, min(5000, (int) env('LARAVEL_INFRASTRUCTURE_CORE_RETRY_DELAY_MS', 100))),
        'token_clock_skew_seconds' => max(0, (int) env('LARAVEL_INFRASTRUCTURE_CORE_TOKEN_CLOCK_SKEW_SECONDS', 15)),
        'token_max_ttl_seconds' => max(1, (int) env('LARAVEL_INFRASTRUCTURE_CORE_TOKEN_MAX_TTL_SECONDS', 300)),
        'token_timeout_seconds' => max(1, (int) env('LARAVEL_INFRASTRUCTURE_CORE_TOKEN_TIMEOUT_SECONDS', 5)),
        'token_connect_timeout_seconds' => max(1, (int) env('LARAVEL_INFRASTRUCTURE_CORE_TOKEN_CONNECT_TIMEOUT_SECONDS', 2)),
        'cache_store' => env('LARAVEL_INFRASTRUCTURE_CORE_TOKEN_CACHE_STORE'),
        'cache_namespace' => env('LARAVEL_INFRASTRUCTURE_CORE_TOKEN_CACHE_NAMESPACE'),
    ],

    // Optional automatic invalidation for successful query-builder/raw SQL
    // mutations, including pivot sync and set-based UPDATE. Uses Laravel's
    // existing cache store; Redis tags are recommended.
    'auto_invalidation' => [
        'enabled' => (bool) env('LARAVEL_INFRASTRUCTURE_AUTO_INVALIDATION', false),
        'durable' => (bool) env('LARAVEL_INFRASTRUCTURE_CACHE_INVALIDATION_DURABLE', false),
        // Empty list = all SQL mutations. A nonempty list protects selected tables.
        'durable_tables' => [],
        'immediate_attempts' => 1,
        // SQL reads, joins, pivot tables and visibility dependencies are
        // discovered automatically from query and policy execution.
    ],

    // Database transaction retry count.
    'transactions' => [
        'attempts' => max(1, (int) env('LARAVEL_INFRASTRUCTURE_TRANSACTION_ATTEMPTS', 1)),
    ],

    // Default upload disk and image processor. Models may override per field.
    'files' => [
        'disk' => env('LARAVEL_INFRASTRUCTURE_FILE_DISK', 'public'),
        'image' => [
            'driver' => env('LARAVEL_INFRASTRUCTURE_IMAGE_DRIVER', 'gd'),
        ],
    ],

    // Public disk => URL alias (e.g. ['public' => 'media']). Legacy
    // alias => disk mappings remain supported for existing applications.
    // Only explicitly listed public disks can ever be routed publicly.
    'assets' => [
        'enabled' => env('LARAVEL_INFRASTRUCTURE_ASSETS_ENABLED', true),
        'public_disks' => ['public'],
        'disk_aliases' => [],
        // Private URLs default to /_infrastructure/files/{token}.
        // Override the path prefix and/or the Laravel route name per application.
        // Do not include {token} in the configured prefix.
        'private_route_path' => '_infrastructure/files',
        'private_route_name' => 'laravel-infrastructure.assets.private',
        'render_error_images' => true,
        'error_images' => [
            403 => null,
            404 => null
        ],
    ],

    // Models whose stored files should be checked by the storage audit command.
    'storage_audit' => [
        'models' => [],
    ],

    // Optional database backups; uses Laravel filesystem disks.
    'database_backup' => [
        'disk' => env('LARAVEL_INFRASTRUCTURE_BACKUP_DISK', 'local'),
        'path' => env('LARAVEL_INFRASTRUCTURE_BACKUP_PATH', 'backups/database'),
        'keep' => max(1, (int) env('LARAVEL_INFRASTRUCTURE_BACKUP_KEEP', 3)),
        'compress' => (bool) env('LARAVEL_INFRASTRUCTURE_BACKUP_COMPRESS', true),
        'exclude_data' => [],
        'mysql_dump_binary' => env('LARAVEL_INFRASTRUCTURE_MYSQLDUMP_BINARY', ''),
        'pgsql_dump_binary' => env('LARAVEL_INFRASTRUCTURE_PG_DUMP_BINARY', ''),
    ],

    // Structured logs use Laravel's configured channel and level.
    'responses' => [
        'exception_renderer_enabled' => env('LARAVEL_INFRASTRUCTURE_EXCEPTION_RENDERER_ENABLED', true),
    ],

    'logging' => [
        'enabled' => env('LARAVEL_INFRASTRUCTURE_LOGGING_ENABLED', true),
        'correlation_header' => 'X-Request-ID',
        'accept_incoming_correlation_id' => true,
        'domain_enabled' => [],
        'channel' => env('LARAVEL_INFRASTRUCTURE_LOG_CHANNEL'),
        'exception_trace_enabled' => env('LARAVEL_INFRASTRUCTURE_EXCEPTION_TRACE', false),
        'log_client_exceptions' => false,
        'log_server_exceptions' => true,
        'domain_channels' => [],
        'directory' => env('LARAVEL_INFRASTRUCTURE_LOG_DIRECTORY', storage_path('logs')),
        'level' => env('LARAVEL_INFRASTRUCTURE_LOG_LEVEL', 'debug'),
        'max_file_mb' => max(1, (int) env('LARAVEL_INFRASTRUCTURE_LOG_MAX_FILE_MB', 10)),
        'retention_days' => max(1, (int) env('LARAVEL_INFRASTRUCTURE_LOG_RETENTION_DAYS', 14)),
    ],
];
