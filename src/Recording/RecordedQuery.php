<?php

declare(strict_types=1);

namespace QueryBudgetGuard\Recording;

/**
 * A single query captured while a recording was active.
 *
 * When redaction is on, `$sql` is the query's shape (every literal replaced
 * by `?`) and `$bindings` is null, so no value used by the query is kept.
 * Grouping still works because it uses hashes of the original SQL and values.
 */
final class RecordedQuery
{
    /**
     * @param  string  $sql  SQL for display: the original, or its shape when redacted.
     * @param  string  $sqlHash  Hash of the original SQL, literals included.
     * @param  string  $valuesHash  Identifies the values used: bindings plus literals in the SQL, ignoring OFFSET.
     * @param  list<string>|null  $bindings  Formatted values, or null when redacted.
     * @param  list<string>  $scannedTables  Tables read in full (no index), when table-scan detection ran.
     */
    public function __construct(
        public readonly string $sql,
        public readonly string $normalizedSql,
        public readonly string $sqlHash,
        public readonly string $bindingsHash,
        public readonly string $valuesHash,
        public readonly ?array $bindings,
        public readonly float $timeMs,
        public readonly string $connection,
        public readonly ?string $origin,
        public readonly array $scannedTables = [],
    ) {}

    /**
     * Shared by queries that are exactly the same (SQL and values).
     */
    public function duplicateKey(): string
    {
        return $this->connection.'|'.$this->sqlHash.'|'.$this->bindingsHash;
    }

    /**
     * Shared by queries with the same shape, run from the same line.
     */
    public function shapeKey(): string
    {
        return $this->connection.'|'.hash('xxh128', $this->normalizedSql."\0".($this->origin ?? ''));
    }

    /**
     * Shared by queries with the same SQL text, whatever the bound values.
     */
    public function sqlKey(): string
    {
        return $this->connection.'|'.$this->sqlHash;
    }
}
