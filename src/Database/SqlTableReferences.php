<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Database;

/** Extract physical relation names from the SQL forms used by Laravel. */
final class SqlTableReferences
{
    private const IDENTIFIER = '/^(?:[a-zA-Z_][\w$]*|`(?:``|[^`])+`|"(?:""|[^"])+"|\[(?:\]\]|[^\]])+\])$/D';

    /** @return list<string>|null */
    public static function tokens(string $sql): ?array
    {
        // Strings and comments are atomic. Unsupported quoting and executable
        // comments cannot contribute tokens to an allegedly complete parse.
        $pattern = <<<'REGEX'
~\G(?:\s+|/\*(?!!|[Mm]!).*?\*/|--[^\r\n]*|\#[^\r\n]*|'(?:''|[^'\\])*'|"(?:""|[^"\\])*"|`(?:``|[^`])*`|\[(?:\]\]|[^\]])*\]|\$(?:[a-zA-Z_]\w*)?\$|[a-zA-Z_][\w$]*|[0-9]+|[^'"`\s])~s
REGEX;
        preg_match_all($pattern, $sql, $matches);
        if (strlen(implode('', $matches[0])) !== strlen($sql)) {
            return null;
        }

        $tokens = [];
        foreach ($matches[0] as $token) {
            if (str_starts_with($token, '--') && isset($token[2]) && ! ctype_space($token[2])) {
                return null;
            }
            if (str_starts_with($token, '/*') && str_contains(substr($token, 2), '/*')) {
                return null;
            }
            if ($token[0] === '#' || ($token === '/' && ($tokens === [] || end($tokens) === ';'))) {
                return null;
            }
            if (str_starts_with($token, '/*') || str_starts_with($token, '--') || ctype_space($token)) {
                continue;
            }
            if (preg_match('/^\$(?:[a-zA-Z_]\w*)?\$$/D', $token) || $token === '\\') {
                return null;
            }
            $tokens[] = $token;
        }

        return $tokens;
    }

    /** @return list<string> */
    public static function parts(string $name): array
    {
        $tokens = self::tokens($name) ?? [];
        $index = 0;
        $parts = self::name($tokens, $index);

        return $index === count($tokens) ? $parts : [];
    }

    /** @param list<string> $parts */
    public static function qualified(array $parts): string
    {
        return implode('.', array_map(
            static fn (string $part): string => preg_match('/^[a-zA-Z_][\w$]*$/D', $part)
                ? $part
                : '"'.str_replace('"', '""', $part).'"',
            $parts,
        ));
    }

    /** @return list<string> */
    public static function name(array $tokens, int &$index, bool $foldUnquoted = false): array
    {
        $parts = [];
        while (preg_match(self::IDENTIFIER, $tokens[$index] ?? '') === 1) {
            $token = $tokens[$index++];
            if (in_array($token[0], ['"', '`', '['], true)) {
                $end = $token[0] === '[' ? ']' : $token[0];
                $token = str_replace($end.$end, $end, substr($token, 1, -1));
            } elseif ($foldUnquoted) {
                $token = strtolower($token);
            }
            $parts[] = $token;
            if (($tokens[$index] ?? null) !== '.') {
                return $parts;
            }
            $index++;
        }

        return [];
    }

    /** @return list<string>|null */
    public static function reads(string $sql, bool $foldUnquoted = false): ?array
    {
        if (! SqlStatement::isReadOnly($sql)) {
            return null;
        }

        return self::selectRelations($sql, $foldUnquoted);
    }

    /** Extract targets for boundary checks only, never for cache dependency tracking. */
    public static function nonReadOnlySelectTables(string $sql, bool $foldUnquoted = false): ?array
    {
        if (
            SqlStatement::verb($sql) !== 'SELECT'
            || SqlStatement::isReadOnly($sql)
            || SqlStatement::requiresOwnedConnection($sql)
            || SqlStatement::isMutating($sql)
        ) {
            return null;
        }

        return self::selectRelations($sql, $foldUnquoted);
    }

    private static function selectRelations(string $sql, bool $foldUnquoted): ?array
    {
        $tokens = self::tokens($sql);
        if ($tokens === null) {
            return null;
        }
        if (end($tokens) === ';') {
            array_pop($tokens);
        }
        $index = 0;
        $tables = [];

        return self::scan($tokens, $index, [], $tables, false, $foldUnquoted) && $index === count($tokens)
            ? array_keys($tables) : null;
    }

    /**
     * Process one parenthesis level. CTE declarations are scoped to their
     * statement and subqueries inherit only the names visible at that point.
     */
    private static function scan(array $tokens, int &$index, array $ctes, array &$tables, bool $nested, bool $foldUnquoted): bool
    {
        $verb = self::word($tokens, $index);
        if ($verb === 'WITH') {
            $index++;
            $recursive = self::word($tokens, $index) === 'RECURSIVE';
            if ($recursive) {
                $index++;
            }
            $declarations = [];
            do {
                $name = self::name($tokens, $index, $foldUnquoted);
                if (count($name) !== 1) {
                    return false;
                }
                if (($tokens[$index] ?? null) === '(' && ! self::skipGroup($tokens, $index)) {
                    return false;
                }
                if (self::word($tokens, $index++) !== 'AS') {
                    return false;
                }
                $index += match (self::word($tokens, $index)) {
                    'NOT' => 2,
                    'MATERIALIZED' => 1,
                    default => 0,
                };
                $start = $index + 1;
                if (! self::skipGroup($tokens, $index)) {
                    return false;
                }
                $declarations[] = [$name[0], $start];
            } while (($tokens[$index] ?? null) === ',' && ++$index);

            if ($recursive) {
                foreach ($declarations as [$name]) {
                    $ctes[$name] = true;
                }
            }
            foreach ($declarations as [$name, $start]) {
                if (! self::scan($tokens, $start, $ctes, $tables, true, $foldUnquoted)) {
                    return false;
                }
                $ctes[$name] = true;
            }
            $verb = self::word($tokens, $index);
            if (! in_array($verb, ['SELECT', 'TABLE', 'VALUES'], true)) {
                return false;
            }
        }

        $select = $verb === 'SELECT';
        $inFrom = false;
        while (isset($tokens[$index])) {
            $token = $tokens[$index++];
            $word = strtoupper($token);
            if ($token === ')') {
                return $nested;
            }
            if ($token === ';') {
                return false;
            }
            if ($token === '(') {
                if (! self::scan($tokens, $index, $ctes, $tables, true, $foldUnquoted)) {
                    return false;
                }

                continue;
            }
            if ($word === 'SELECT') {
                $select = true;
                $inFrom = false;
            } elseif (in_array(
                $word,
                [
                    'WHERE',
                    'GROUP',
                    'HAVING',
                    'ORDER',
                    'LIMIT',
                    'OFFSET',
                    'UNION',
                    'EXCEPT',
                    'INTERSECT',
                    'WINDOW',
                    'FETCH',
                    'FOR'
                ],
                true
            )) {
                $inFrom = false;
            }
            if (
                ! ($word === 'TABLE' && $verb === 'TABLE')
                && ! ($select && in_array($word, ['FROM', 'JOIN'], true))
                && ! ($inFrom && $token === ',')
            ) {
                continue;
            }

            $inFrom = true;
            if (self::word($tokens, $index) === 'LATERAL') {
                $index++;
            }
            if (($tokens[$index] ?? null) === '(') {
                if (! in_array(self::word($tokens, $index + 1), ['SELECT', 'WITH', 'VALUES', 'TABLE'], true)) {
                    return false;
                }

                continue;
            }
            if (in_array(self::word($tokens, $index), ['ONLY', 'UNNEST', 'JSON_TABLE', 'XMLTABLE'], true)) {
                return false;
            }
            $name = self::name($tokens, $index, $foldUnquoted);
            if ($name === [] || ($tokens[$index] ?? null) === '(') {
                return false;
            }
            if (count($name) !== 1 || ! isset($ctes[$name[0]])) {
                // An unquoted/quoted CTE name with different case can be
                // equivalent on some servers. Bypass when that is uncertain.
                if (count($name) === 1 && in_array(strtolower($name[0]), array_map('strtolower', array_keys($ctes)), true)) {
                    return false;
                }
                $tables[self::qualified($name)] = true;
            }
        }

        return ! $nested;
    }

    private static function word(array $tokens, int $index): string
    {
        return strtoupper($tokens[$index] ?? '');
    }

    private static function skipGroup(array $tokens, int &$index): bool
    {
        if (($tokens[$index] ?? null) !== '(') {
            return false;
        }
        $depth = 1;
        while (isset($tokens[++$index])) {
            $depth += match ($tokens[$index]) {
                '(' => 1,
                ')' => -1,
                default => 0,
            };
            if ($depth === 0) {
                $index++;

                return true;
            }
        }

        return false;
    }
}
