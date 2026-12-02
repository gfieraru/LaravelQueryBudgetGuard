<?php

declare(strict_types=1);

namespace QueryBudgetGuard\Recording;

use Illuminate\Database\Connection;
use PDO;
use Throwable;

/**
 * Finds SELECT queries that read a whole table instead of using an index,
 * by asking the database for its query plan (EXPLAIN).
 *
 * Safety rules:
 * - only single read statements (SELECT, or WITH ... SELECT without
 *   INSERT/UPDATE/DELETE/MERGE) with a WHERE clause are explained (a plain
 *   "select * from posts" is meant to read everything);
 * - plain EXPLAIN is used, never EXPLAIN ANALYZE, so nothing is executed;
 *   on PostgreSQL one extra catalog read (pg_class) gets table sizes;
 * - it talks to PDO directly, so it fires no query events and never shows up
 *   in your query counts, Telescope or Debugbar;
 * - inside a PostgreSQL transaction it runs within a savepoint, so a failed
 *   EXPLAIN cannot abort your transaction;
 * - any error is swallowed: detection is best effort and never breaks a request.
 *
 * Supported: MySQL, MariaDB, PostgreSQL, SQLite. Other drivers are skipped.
 *
 * @internal
 */
final class TableScanDetector
{
    private const SAVEPOINT = 'query_budget_guard_explain';

    public function __construct(private readonly int $minRows = 100) {}

    /**
     * @param  array<int|string, mixed>  $bindings
     * @return list<string> Names of the tables read in full.
     */
    public function detect(Connection $connection, string $sql, array $bindings): array
    {
        if (! self::isExplainable($sql)) {
            return [];
        }

        try {
            return match ($connection->getDriverName()) {
                'mysql', 'mariadb' => self::parseMysql($this->run($connection, 'EXPLAIN '.$sql, $bindings), $this->minRows),
                'pgsql' => $this->pgsql($connection, $sql, $bindings),
                'sqlite' => self::parseSqlite($this->run($connection, 'EXPLAIN QUERY PLAN '.$sql, $bindings)),
                default => [],
            };
        } catch (Throwable) {
            return [];
        }
    }

    public static function isExplainable(string $sql): bool
    {
        $sql = trim($sql);

        return QueryNormalizer::isRead($sql)
            && preg_match('/\bwhere\b/i', $sql) === 1
            && ! str_contains(rtrim($sql, "; \t\n\r"), ';');
    }

    /**
     * MySQL / MariaDB: a row with type "ALL" is a full table scan.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<string>
     */
    public static function parseMysql(array $rows, int $minRows): array
    {
        $tables = [];

        foreach ($rows as $row) {
            $row = array_change_key_case($row);
            $rowsRead = $row['rows'] ?? 0;

            if (strtoupper(self::string($row['type'] ?? '')) === 'ALL'
                && is_numeric($rowsRead)
                && (int) $rowsRead >= $minRows) {
                $tables[] = self::string($row['table'] ?? '?');
            }
        }

        return array_values(array_unique($tables));
    }

    /**
     * PostgreSQL: every table read by a "Seq Scan" node.
     *
     * The plan's "Plan Rows" is how many rows the scan *returns* after its
     * filter (1 for `where email = ?`), not how many it *reads*, so it can't
     * tell a big table from a small one. Table size is checked separately,
     * from the catalog (see filterPgsqlBySize()).
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<string>
     */
    public static function parsePgsql(array $rows): array
    {
        $first = $rows[0] ?? [];
        $json = $first !== [] ? reset($first) : null;
        $plans = is_string($json) ? json_decode($json, true) : $json;

        if (! is_array($plans)) {
            return [];
        }

        $tables = [];

        self::walkPgsql($plans, $tables);

        return array_values(array_unique($tables));
    }

    /**
     * Keep the scanned tables that hold at least `$minRows` rows, using the
     * planner's own table statistics (pg_class.reltuples). Tables never
     * analysed (reltuples -1, or 0 on PostgreSQL < 14) are estimated from
     * their size on disk. Tables missing from the catalog are kept.
     *
     * @param  list<string>  $tables
     * @param  list<array<string, mixed>>  $sizes  Rows of relname, reltuples, bytes.
     * @return list<string>
     */
    public static function filterPgsqlBySize(array $tables, array $sizes, int $minRows): array
    {
        $estimates = [];

        foreach ($sizes as $row) {
            $tuples = is_numeric($row['reltuples'] ?? null) ? (float) $row['reltuples'] : -1.0;
            $bytes = is_numeric($row['bytes'] ?? null) ? (float) $row['bytes'] : 0.0;
            $name = self::string($row['relname'] ?? '');

            // ~50 rows per 8 KB page is a deliberately low guess.
            $estimate = $tuples > 0 ? $tuples : $bytes / 8192 * 50;
            $estimates[$name] = max($estimates[$name] ?? 0.0, $estimate);
        }

        return array_values(array_filter(
            $tables,
            static fn (string $table): bool => ($estimates[$table] ?? INF) >= $minRows,
        ));
    }

    /**
     * SQLite: "SCAN posts" (or "SCAN TABLE posts" on older versions) without
     * "USING ... INDEX" is a full table scan. SQLite gives no row estimates.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<string>
     */
    public static function parseSqlite(array $rows): array
    {
        $tables = [];

        foreach ($rows as $row) {
            $detail = self::string(array_change_key_case($row)['detail'] ?? '');

            if (preg_match('/^SCAN (?:TABLE )?"?([\w.]+)"?(?: AS \w+)?$/i', trim($detail), $match) === 1) {
                $tables[] = $match[1];
            }
        }

        return array_values(array_unique($tables));
    }

    /**
     * @param  array<int|string, mixed>  $bindings
     * @return list<string>
     */
    private function pgsql(Connection $connection, string $sql, array $bindings): array
    {
        $tables = self::parsePgsql($this->run($connection, 'EXPLAIN (FORMAT JSON) '.$sql, $bindings));

        if ($tables === []) {
            return [];
        }

        $sizes = $this->run(
            $connection,
            'select relname, reltuples, pg_relation_size(oid) as bytes from pg_class '
                ."where relkind in ('r', 'p', 'm') and relname in (".implode(', ', array_fill(0, count($tables), '?')).')',
            $tables,
        );

        return self::filterPgsqlBySize($tables, $sizes, $this->minRows);
    }

    /**
     * @param  array<mixed>  $node
     * @param  list<string>  $tables
     */
    private static function walkPgsql(array $node, array &$tables): void
    {
        if (($node['Node Type'] ?? null) === 'Seq Scan') {
            $tables[] = self::string($node['Relation Name'] ?? '?');
        }

        foreach ($node as $child) {
            if (is_array($child)) {
                self::walkPgsql($child, $tables);
            }
        }
    }

    /**
     * Run a read-only statement (an EXPLAIN or a catalog lookup) straight on
     * PDO, so it fires no query events.
     *
     * @param  array<int|string, mixed>  $bindings
     * @return list<array<string, mixed>>
     */
    private function run(Connection $connection, string $sql, array $bindings): array
    {
        $pdo = $connection->getReadPdo();
        $savepoint = $connection->getDriverName() === 'pgsql' && $connection->transactionLevel() > 0;

        if ($savepoint) {
            $pdo->exec('SAVEPOINT '.self::SAVEPOINT);
        }

        try {
            $statement = $pdo->prepare($sql);
            $connection->bindValues($statement, $connection->prepareBindings($bindings));
            $statement->execute();

            /** @var list<array<string, mixed>> $rows */
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            if ($savepoint) {
                $pdo->exec('ROLLBACK TO SAVEPOINT '.self::SAVEPOINT);
            }

            throw $e;
        }

        if ($savepoint) {
            $pdo->exec('RELEASE SAVEPOINT '.self::SAVEPOINT);
        }

        return $rows;
    }

    private static function string(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
