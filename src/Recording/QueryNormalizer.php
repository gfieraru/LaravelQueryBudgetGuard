<?php

declare(strict_types=1);

namespace QueryBudgetGuard\Recording;

use BackedEnum;
use DateTimeInterface;
use Stringable;
use UnitEnum;

/**
 * Turns SQL into a "shape" so queries that only differ by values group
 * together, and hashes bindings so duplicates can be found without keeping
 * the values themselves.
 *
 * @internal
 */
final class QueryNormalizer
{
    /**
     * SQL longer than this is not normalised further; a hash of it is used
     * instead. Keeps the regex work bounded for huge bulk inserts.
     */
    private const MAX_NORMALIZE_LENGTH = 20_000;

    public static function normalize(string $sql): string
    {
        if (strlen($sql) > self::MAX_NORMALIZE_LENGTH) {
            // Never show (or regex) huge statements; the hash still groups them.
            return sprintf('[long query, %d characters, #%s]', strlen($sql), hash('xxh128', $sql));
        }

        // Order matters: strings go first so quotes inside comments or
        // strings cannot confuse the later patterns.
        $patterns = [
            // Quoted string literals: 'it''s', 'a\'b', E'...', X'ff'
            "/'(?:[^'\\\\]|\\\\.|'')*'/s" => '?',
            // PostgreSQL dollar-quoted strings: $$...$$ or $tag$...$tag$
            '/\$(\w*)\$.*?\$\1\$/s' => '?',
            // Comments can carry values too: /* ... */ and -- ... (to end of line)
            '/\/\*.*?\*\//s' => ' ',
            '/--[^\n]*/' => ' ',
            '/\s+/' => ' ',
            // Hex literals: 0xFF
            '/\b0x[0-9a-f]+\b/i' => '?',
            // Numeric literals that are not part of an identifier (e.g. eager
            // loads use `in (1, 2, 3)` for integer keys).
            '/(?<![\w.`"\]$])-?\d+(?:\.\d+)?(?:e[+-]?\d+)?(?![\w`"])/i' => '?',
            // Collapse IN lists of any length.
            '/\bin\s*\(\s*\?(?:\s*,\s*\?)*\s*\)/i' => 'in (?)',
        ];

        $normalized = $sql;

        foreach ($patterns as $pattern => $replacement) {
            $normalized = preg_replace($pattern, $replacement, $normalized) ?? $normalized;
        }

        return trim($normalized);
    }

    /**
     * A read-only query: SELECT, or a WITH (CTE) query that ends in a SELECT
     * and contains no INSERT/UPDATE/DELETE/MERGE (PostgreSQL allows
     * data-modifying CTEs; those are left alone).
     */
    public static function isRead(string $sql): bool
    {
        $sql = ltrim($sql, " \t\n\r(");

        if (preg_match('/^select\b/i', $sql) === 1) {
            return true;
        }

        return preg_match('/^with\b/i', $sql) === 1
            && preg_match('/\b(insert|update|delete|merge)\b/i', $sql) !== 1;
    }

    /**
     * Whether a repeated query shape can be N+1 loading. Only reads count (a
     * loop of inserts is a different problem). Keyset pagination
     * (chunkById(), eachById(), lazyById(): "where id > ? order by id limit ?")
     * is excluded. Offset pagination (chunk(), forPage()) needs no rule: the
     * offset is ignored when values are compared (see valuesHash()).
     */
    public static function isNPlusOneCandidate(string $normalizedSql): bool
    {
        return self::isRead($normalizedSql)
            && preg_match('/[<>]=? \? order by [^?]+ limit \?\s*$/i', $normalizedSql) !== 1;
    }

    /**
     * Identifies the values a query ran with: its bindings plus any values
     * written into the SQL itself, so `where id = 5` and `where id = 6` count
     * as different values too. The OFFSET is left out, so the pages of one
     * paginated loop count as the same values, not as N+1.
     */
    public static function valuesHash(string $sql, string $bindingsHash): string
    {
        if (strlen($sql) <= self::MAX_NORMALIZE_LENGTH) {
            $sql = (string) preg_replace('/\boffset\s+\d+/i', 'offset ?', $sql);
        }

        return hash('xxh128', $sql."\0".$bindingsHash);
    }

    /**
     * @param  array<int|string, mixed>  $bindings
     */
    public static function hashBindings(array $bindings): string
    {
        return hash('xxh128', serialize(array_map(self::comparable(...), $bindings)));
    }

    /**
     * @return string|int|float|bool|array<mixed>|null
     */
    private static function comparable(mixed $value, int $depth = 0): string|int|float|bool|array|null
    {
        return match (true) {
            $value === null, is_scalar($value) => $value,
            // Arrays (e.g. PostgreSQL array or JSON bindings) compare by content.
            is_array($value) => $depth < 8
                ? array_map(static fn (mixed $item): mixed => self::comparable($item, $depth + 1), $value)
                : 'array',
            $value instanceof DateTimeInterface => $value->format('Y-m-d H:i:s.u e'),
            $value instanceof BackedEnum => $value->value,
            $value instanceof UnitEnum => $value->name,
            $value instanceof Stringable => (string) $value,
            is_object($value) => get_debug_type($value).'#'.spl_object_id($value),
            default => get_debug_type($value),
        };
    }
}
