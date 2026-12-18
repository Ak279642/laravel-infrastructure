<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Database;

/**
 * Small SQL statement classifier used by database boundary guards.
 *
 * It classifies commands and selected nested constructs conservatively. It is not a SQL
 * parser and must be paired with database-user privileges for hard isolation.
 */
final class SqlStatement
{
    private const MUTATING_COMMANDS = [
        'ALTER',
        'ANALYZE',
        'CALL',
        'CLUSTER',
        'COMMENT',
        'CREATE',
        'DO',
        'DROP',
        'EXEC',
        'EXECUTE',
        'GRANT',
        'REINDEX',
        'RENAME',
        'REVOKE',
        'TRUNCATE',
        'VACUUM',
    ];

    private const READ_ONLY_COMMANDS = [
        'DESC',
        'DESCRIBE',
        'EXPLAIN',
        'SELECT',
        'SHOW',
        'TABLE',
        'VALUES',
    ];

    private function __construct()
    {
    }

    public static function verb(string $sql): ?string
    {
        $tokens = self::topLevelWords($sql);

        if ($tokens === []) {
            return null;
        }

        $first = strtoupper($tokens[0]);

        if ($first !== 'WITH') {
            return $first;
        }

        // CTE bodies are nested in parentheses and therefore excluded by the
        // scanner. The first top-level DML command after the CTE declarations
        // is the statement that will actually execute.
        foreach (array_slice($tokens, 1) as $token) {
            $token = strtoupper($token);

            if (in_array($token, [
                'SELECT',
                'INSERT',
                'UPDATE',
                'DELETE',
                'MERGE'
            ], true)) {
                return $token;
            }
        }

        return null;
    }

    public static function isMutating(string $sql): bool
    {
        return self::hasMultipleStatements($sql)
            || in_array(self::verb($sql), self::MUTATING_COMMANDS, true)
            || in_array(self::verb($sql), [
            'INSERT',
            'UPDATE',
            'DELETE',
            'MERGE',
            'REPLACE'
        ], true);
    }

    public static function isDdl(string $sql): bool
    {
        return in_array(self::verb($sql), self::MUTATING_COMMANDS, true);
    }

    public static function requiresOwnedConnection(string $sql): bool
    {
        // Fail closed for multi-statement payloads: a leading SELECT must not
        // hide a later schema change or mutation on a foreign connection.
        return self::hasMultipleStatements($sql) || self::isDdl($sql)
            || self::hasExecutableComment($sql)
            || (self::verb($sql) === 'SELECT' && in_array('INTO', array_map('strtoupper', self::topLevelWords($sql, true)), true));
    }

    public static function isReadOnly(string $sql): bool
    {
        if (self::hasMultipleStatements($sql) || self::hasExecutableComment($sql)) {
            return false;
        }

        $verb = self::verb($sql);

        if ($verb === 'PRAGMA') {
            // SQLite PRAGMA assignments mutate connection/database state.
            // Only metadata-reading PRAGMAs are accepted on reference links.
            $readOnlyPragma = '/^\s*PRAGMA\s+(?:table_info|table_xinfo|index_list|index_info|'
                .'foreign_key_list|database_list|compile_options|collation_list|function_list|'
                .'module_list|pragma_list)\b/i';

            return preg_match($readOnlyPragma, self::withoutLeadingComments($sql)) === 1
                && ! str_contains($sql, '=');
        }

        if (! in_array($verb, self::READ_ONLY_COMMANDS, true)) {
            return false;
        }

        // SELECT INTO creates a table/file on supported engines. EXPLAIN
        // ANALYZE may execute its target statement, so fail closed there.
        $words = array_map('strtoupper', self::topLevelWords($sql, true));
        // PostgreSQL data-modifying CTEs can have a SELECT as their outer verb.
        if (($words[0] ?? null) === 'WITH' && array_intersect($words, [
            'INSERT',
            'UPDATE',
            'DELETE',
            'MERGE',
            'REPLACE'
        ]) !== []) {
            return false;
        }

        if ($verb === 'SELECT' && in_array('INTO', $words, true)) {
            return false;
        }

        if ($verb === 'SELECT') {
            foreach ($words as $index => $word) {
                if ($word === 'FOR' && in_array($words[$index + 1] ?? null, ['UPDATE', 'SHARE', 'NO', 'KEY'], true)) {
                    return false;
                }

                if (
                    $word === 'LOCK'
                    && ($words[$index + 1] ?? null) === 'IN'
                    && ($words[$index + 2] ?? null) === 'SHARE'
                    && ($words[$index + 3] ?? null) === 'MODE'
                ) {
                    return false;
                }
            }
        }

        // EXPLAIN ANALYZE executes its target, including nested option syntax.
        if ($verb === 'EXPLAIN' && (in_array('ANALYZE', $words, true) || in_array('ANALYSE', $words, true))) {
            return false;
        }

        return true;
    }

    /**
     * @return list<string>
     */
    private static function topLevelWords(string $sql, bool $includeNested = false): array
    {
        $words = [];
        $length = strlen($sql);
        $depth = 0;
        $quote = null;

        for ($i = 0; $i < $length; $i++) {
            $char = $sql[$i];
            $next = $sql[$i + 1] ?? '';

            if ($quote !== null) {
                if ($char === '\\' && $quote !== '[') {
                    $i++;

                    continue;
                }

                $closing = $quote === '[' ? ']' : $quote;

                if ($char === $closing) {
                    if ($next === $closing) {
                        $i++;

                        continue;
                    }

                    $quote = null;
                }

                continue;
            }

            if ($char === '/' && $next === '*') {
                // MySQL versioned comments execute their contents as SQL.
                if (($sql[$i + 2] ?? '') === '!') {
                    $i += 2;

                    continue;
                }

                $end = strpos($sql, '*/', $i + 2);
                if ($end === false) {
                    break;
                }
                $i = $end + 1;

                continue;
            }

            if (($char === '-' && $next === '-') || $char === '#') {
                $end = strcspn($sql, "\r\n", $i);
                $i += max(0, $end - 1);

                continue;
            }

            if (in_array($char, ["'", '"', '`', '['], true)) {
                $quote = $char;

                continue;
            }

            if ($char === '(') {
                $depth++;

                continue;
            }

            if ($char === ')') {
                $depth = max(0, $depth - 1);

                continue;
            }

            if ((! $includeNested && $depth !== 0) || ! preg_match('/[A-Za-z_]/', $char)) {
                continue;
            }

            $start = $i;
            while ($i + 1 < $length && preg_match('/[A-Za-z0-9_$]/', $sql[$i + 1])) {
                $i++;
            }

            $words[] = substr($sql, $start, $i - $start + 1);
        }

        return $words;
    }

    private static function hasMultipleStatements(string $sql): bool
    {
        $length = strlen($sql);
        $depth = 0;
        $quote = null;
        $statementEnded = false;

        for ($i = 0; $i < $length; $i++) {
            $char = $sql[$i];
            $next = $sql[$i + 1] ?? '';

            if ($quote !== null) {
                if ($char === '\\' && $quote !== '[') {
                    $i++;

                    continue;
                }

                $closing = $quote === '[' ? ']' : $quote;
                if ($char === $closing) {
                    if ($next === $closing) {
                        $i++;

                        continue;
                    }
                    $quote = null;
                }

                continue;
            }

            if ($char === '/' && $next === '*') {
                // Executable MySQL comments are SQL, not comments.
                if (($sql[$i + 2] ?? '') === '!') {
                    $i += 2;
                    if ($statementEnded) {
                        return true;
                    }

                    continue;
                }

                $end = strpos($sql, '*/', $i + 2);
                if ($end === false) {
                    return false;
                }
                $i = $end + 1;

                continue;
            }

            if (($char === '-' && $next === '-') || $char === '#') {
                $end = strcspn($sql, "\r\n", $i);
                $i += max(0, $end - 1);

                continue;
            }

            if ($statementEnded) {
                if (ctype_space($char) || $char === ';') {
                    continue;
                }

                return true;
            }

            if (in_array($char, ["'", '"', '`', '['], true)) {
                $quote = $char;

                continue;
            }

            if ($char === '(') {
                $depth++;

                continue;
            }

            if ($char === ')') {
                $depth = max(0, $depth - 1);

                continue;
            }

            if ($depth === 0 && $char === ';') {
                $statementEnded = true;
            }
        }

        return false;
    }

    private static function hasExecutableComment(string $sql): bool
    {
        // Conservative by design: even a quoted occurrence is refused. MySQL
        // and MariaDB executable comments depend on server version and dialect.
        return preg_match('~/\*(?:!|M!)~i', $sql) === 1;
    }

    private static function withoutLeadingComments(string $sql): string
    {
        $sql = ltrim($sql);

        while ($sql !== '') {
            if (str_starts_with($sql, '/*')) {
                $end = strpos($sql, '*/', 2);
                if ($end === false) {
                    return '';
                }
                $sql = ltrim(substr($sql, $end + 2));

                continue;
            }

            if (str_starts_with($sql, '--') || str_starts_with($sql, '#')) {
                $lineEnd = strcspn($sql, "\r\n");
                $sql = ltrim(substr($sql, $lineEnd));

                continue;
            }

            break;
        }

        return $sql;
    }
}
