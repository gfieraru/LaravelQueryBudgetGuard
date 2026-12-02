<?php

declare(strict_types=1);

namespace QueryBudgetGuard\Analysis;

use Countable;
use QueryBudgetGuard\Recording\QueryNormalizer;
use QueryBudgetGuard\Recording\RecordedQuery;

/**
 * What happened during a recording: how many queries ran, which were exact
 * duplicates, which look like N+1 loading, which were slow and which read
 * whole tables.
 *
 * Counts and groups cover every query, not only the ones kept for listing.
 */
final class QueryReport implements Countable
{
    /**
     * @param  list<RecordedQuery>  $queries  Queries kept for listing (the first `max_recorded_queries`).
     * @param  int<0, max>  $total  All queries executed.
     * @param  list<QueryGroup>  $exact  Groups of identical queries (SQL and values).
     * @param  list<QueryGroup>  $shapes  Groups of one query shape from one line.
     * @param  list<QueryGroup>  $slow  Groups of SQL that ran at or above the slow floor.
     * @param  list<QueryGroup>  $scans  Groups of SQL that read a whole table.
     */
    public function __construct(
        private readonly array $queries,
        private readonly int $total,
        private readonly float $totalTimeMs = 0.0,
        private readonly float $slowestMs = 0.0,
        private readonly array $exact = [],
        private readonly array $shapes = [],
        private readonly array $slow = [],
        private readonly array $scans = [],
        private readonly bool $incomplete = false,
    ) {}

    /**
     * Number of queries executed.
     *
     * @return int<0, max>
     */
    public function count(): int
    {
        return $this->total;
    }

    /**
     * The queries kept for listing, in the order they ran.
     *
     * @return list<RecordedQuery>
     */
    public function queries(): array
    {
        return $this->queries;
    }

    /**
     * True when more queries ran than were kept for listing. Counts and
     * detection are still exact; only the list is shortened.
     */
    public function isTruncated(): bool
    {
        return $this->total > count($this->queries);
    }

    /**
     * True when so many different queries ran that some could not be grouped
     * (more than 10 × `max_recorded_queries` distinct statements). Duplicate
     * and N+1 detection may then miss problems among the extra ones.
     */
    public function analysisIncomplete(): bool
    {
        return $this->incomplete;
    }

    public function totalTimeMs(): float
    {
        return $this->totalTimeMs;
    }

    public function slowestMs(): float
    {
        return $this->slowestMs;
    }

    /**
     * Groups of identical queries (same SQL, same values) that ran more than
     * once, most repeated first.
     *
     * @return list<QueryGroup>
     */
    public function duplicates(): array
    {
        return self::byCount(array_filter($this->exact, static fn (QueryGroup $group): bool => $group->count() > 1));
    }

    /**
     * Extra executions caused by duplicates. A query that ran three times
     * counts as two duplicates.
     */
    public function duplicateCount(): int
    {
        return array_sum(array_map(static fn (QueryGroup $group): int => $group->count() - 1, $this->duplicates()));
    }

    /**
     * SELECT queries with the same shape, run from the same line of code,
     * with at least `$threshold` different values: the N+1 signature.
     * Pagination loops (chunk(), chunkById(), lazyById()...) are not N+1.
     *
     * @return list<QueryGroup>
     */
    public function nPlusOne(int $threshold): array
    {
        return self::byCount(array_filter(
            $this->shapes,
            static fn (QueryGroup $group): bool => $group->distinctBindings() >= $threshold
                && QueryNormalizer::isNPlusOneCandidate($group->normalizedSql()),
        ));
    }

    /**
     * All query shapes, most frequent first.
     *
     * @return list<QueryGroup>
     */
    public function byShape(): array
    {
        return self::byCount($this->shapes);
    }

    /**
     * Queries that took at least `$thresholdMs`, grouped by SQL, slowest
     * first. Only sees queries at or above the slow threshold the recording
     * was started with (the budget's, or the config default).
     *
     * @return list<QueryGroup>
     */
    public function slowQueries(float $thresholdMs): array
    {
        $groups = array_values(array_filter(array_map(
            static fn (QueryGroup $group): ?QueryGroup => $group->withMinTimeMs($thresholdMs),
            $this->slow,
        )));

        usort($groups, static fn (QueryGroup $a, QueryGroup $b): int => $b->maxTimeMs() <=> $a->maxTimeMs());

        return $groups;
    }

    /**
     * Queries that read a whole table instead of using an index, grouped by
     * SQL. Only filled when table-scan detection was switched on.
     *
     * @return list<QueryGroup>
     */
    public function tableScans(): array
    {
        return self::byCount($this->scans);
    }

    /**
     * @param  array<int, QueryGroup>  $groups
     * @return list<QueryGroup>
     */
    private static function byCount(array $groups): array
    {
        usort($groups, static fn (QueryGroup $a, QueryGroup $b): int => $b->count() <=> $a->count());

        return $groups;
    }
}
