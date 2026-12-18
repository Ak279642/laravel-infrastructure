<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Database;

use Illuminate\Database\Connection;

/** Conservative catalog inspection; never issues a write probe. */
final class PostgresReadOnlyGrantAudit
{
    public static function violations(Connection $connection): array
    {
        if ($connection->getDriverName() !== 'pgsql' || $connection->getConfig('read') || $connection->getConfig('write')) {
            return ['An unsplit PostgreSQL reference connection is required.'];
        }
        $checks = [
            'Privileged role membership' => "SELECT 1 FROM pg_roles WHERE pg_has_role(current_user, oid, 'MEMBER') AND (rolsuper OR rolcreaterole OR rolcreatedb OR rolreplication OR rolbypassrls) LIMIT 1",
            'Database ownership or create privilege' => "SELECT 1 FROM pg_database WHERE datname = current_database() AND (pg_has_role(current_user, datdba, 'MEMBER') OR has_database_privilege(current_user, oid, 'CREATE')) LIMIT 1",
            'Schema ownership or create privilege' => "SELECT 1 FROM pg_namespace WHERE nspname NOT LIKE 'pg_temp_%' AND (pg_has_role(current_user, nspowner, 'MEMBER') OR has_schema_privilege(current_user, oid, 'CREATE')) LIMIT 1",
            'Relation ownership or write privilege' => "SELECT 1 FROM pg_class WHERE relkind IN ('r','p','v','m','f') AND (pg_has_role(current_user, relowner, 'MEMBER') OR has_table_privilege(current_user, oid, 'INSERT,UPDATE,DELETE,TRUNCATE,REFERENCES,TRIGGER') OR has_any_column_privilege(current_user, oid, 'INSERT,UPDATE,REFERENCES')) LIMIT 1",
            'Sequence ownership or mutation privilege' => "SELECT 1 FROM pg_class WHERE relkind = 'S' AND (pg_has_role(current_user, relowner, 'MEMBER') OR has_sequence_privilege(current_user, oid, 'USAGE,UPDATE')) LIMIT 1",
            'Executable non-system security-definer routine' => "SELECT 1 FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace WHERE p.prosecdef AND n.nspname NOT IN ('pg_catalog','information_schema') AND has_function_privilege(current_user, p.oid, 'EXECUTE') LIMIT 1",
        ];
        $violations = [];
        foreach ($checks as $label => $sql) {
            if ($connection->selectOne($sql, [], false) !== null) {
                $violations[] = $label.' is not allowed on the reference connection.';
            }
        }
        return $violations;
    }
}
