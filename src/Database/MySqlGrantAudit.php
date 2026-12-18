<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Database;

/** Conservative inspection of direct MySQL grants. Never executes a write probe. */
final class MySqlGrantAudit
{
    /** @param list<string> $grants @param list<string> $readDatabases @return list<string> */
    public static function violations(
        array $grants,
        ?string $writeDatabase,
        array $readDatabases,
        bool $literalSchemaGrants,
        array $writeTables = [],
        array $readTables = []
    ): array
    {
        $violations = [];
        if ($grants === []) {
            return ['No direct grants returned.'];
        }
        foreach ($grants as $index => $grant) {
            // Reject roles, dynamic privileges, column lists, delegation, and partial revoke
            // statements rather than pretending to calculate their effective privileges.
            if (
                preg_match('/\bWITH\s+(?:GRANT|ADMIN)\s+OPTION\b/i', $grant)
                || ! preg_match('/^GRANT\s+([A-Z ,_]+)\s+ON\s+(\*|`[^`]+`)\.(\*|`[^`]+`)\s+TO\s+.+$/iD', $grant, $match)
            ) {
                $violations[] = 'Grant '.($index + 1).': unsupported or delegated privilege.';
                continue;
            }
            $privileges = array_map('trim', explode(',', strtoupper($match[1])));
            if ($match[2] === '*') {
                if ($match[3] !== '*' || $privileges !== ['USAGE']) {
                    $violations[] = 'Grant '.($index + 1).': global privilege is not permitted.';
                }
                continue;
            }
            $schema = substr($match[2], 1, -1);
            // MySQL treats schema-wide % and _ as patterns unless partial_revokes is on.
            if ($match[3] === '*' && ! $literalSchemaGrants && preg_match('/(?<!\\\\)[_%]/', $schema)) {
                $violations[] = 'Grant '.($index + 1).': wildcard schema grant is not permitted.';
                continue;
            }
            if ($match[3] === '*' && ! $literalSchemaGrants) {
                $schema = str_replace(['\\_', '\\%'], ['_', '%'], $schema);
            }
            $table = $match[3] === '*' ? null : substr($match[3], 1, -1);
            $tableWrite = $table !== null && in_array($table, $writeTables[$schema] ?? [], true);
            $allowed = ($schema === $writeDatabase || $tableWrite) ? ['SELECT', 'INSERT', 'UPDATE', 'DELETE']
                : ((
                in_array($schema, $readDatabases, true)
                    && (! array_key_exists($schema, $readTables) || ($table !== null && in_array($table, $readTables[$schema], true)))
            ) ? ['SELECT'] : []);
            if ($allowed === [] || array_diff($privileges, $allowed) !== []) {
                $violations[] = 'Grant '.($index + 1).': exceeds the allowed database boundary.';
            }
        }
        return $violations;
    }

    /** Called after violations() accepts the direct grants. Require every named privilege. */
    public static function missingTablePrivileges(array $grants, array $required, bool $literalSchemaGrants): array
    {
        $coverage = [];
        foreach ($grants as $grant) {
            if (! preg_match('/^GRANT\s+([A-Z ,_]+)\s+ON\s+`([^`]+)`\.(\*|`[^`]+`)\s+TO\s+.+$/iD', $grant, $match)) {
                continue;
            }
            $schema = $match[2];
            if ($match[3] === '*' && ! $literalSchemaGrants) {
                $schema = str_replace(['\\_', '\\%'], ['_', '%'], $schema);
            }
            $table = $match[3] === '*' ? '*' : substr($match[3], 1, -1);
            foreach (array_map('trim', explode(',', strtoupper($match[1]))) as $privilege) {
                $coverage[$schema][$table][$privilege] = true;
            }
        }
        $missing = [];
        foreach ($required as $schema => $tables) {
            foreach ($tables as $table => $privileges) {
                foreach ($privileges as $privilege) {
                    if (! isset($coverage[$schema][$table][$privilege]) && ! isset($coverage[$schema]['*'][$privilege])) {
                        $missing[] = "Missing {$privilege} on {$schema}.{$table}.";
                    }
                }
            }
        }
        return $missing;
    }

}
