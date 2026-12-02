<?php

declare(strict_types=1);

namespace QueryBudgetGuard\Analysis;

use QueryBudgetGuard\Recording\RecordedQuery;
use QueryBudgetGuard\Support\ValueFormatter;

/**
 * Running totals for a set of queries that belong together: exact
 * duplicates, one query shape from one line (N+1), or one SQL statement
 * (slow queries, table scans).
 *
 * Every query updates the counters, but only a handful of example queries
 * are kept, so memory stays small however many times the query runs.
 */
final class QueryGroup
{
    /** Different value sets tracked per group; enough for any N+1 threshold. */
    public const MAX_DISTINCT = 1000;

    private const MAX_SAMPLES = 5;

    private const MAX_TIMES = 1000;

    private int $count = 0;

    private float $totalTimeMs = 0.0;

    private float $maxTimeMs = 0.0;

    private float $minTimeMs = INF;

    /** @var array<string, true> */
    private array $hashes = [];

    /** @var non-empty-list<RecordedQuery> */
    private array $samples;

    /** @var list<float> */
    private array $times = [];

    /** @var array<string, true> */
    private array $tables = [];

    public function __construct(public readonly string $key, RecordedQuery $first)
    {
        $this->samples = [$first];
        $this->tally($first);
    }

    public function add(RecordedQuery $query): void
    {
        $isNew = ! isset($this->hashes[$query->valuesHash]);

        if ($isNew && count($this->samples) < self::MAX_SAMPLES) {
            $this->samples[] = $query;
        }

        $this->tally($query);
    }

    public function count(): int
    {
        return $this->count;
    }

    public function sql(): string
    {
        return $this->samples[0]->sql;
    }

    public function normalizedSql(): string
    {
        return $this->samples[0]->normalizedSql;
    }

    public function connection(): string
    {
        return $this->samples[0]->connection;
    }

    public function origin(): ?string
    {
        return $this->samples[0]->origin;
    }

    /**
     * How many different sets of values were used, counting both bound
     * values and values written into the SQL (capped at MAX_DISTINCT).
     */
    public function distinctBindings(): int
    {
        return count($this->hashes);
    }

    /**
     * "20", or "1000+" when there were more than can be tracked.
     */
    /**
     * True when values were hidden by redact_bindings.
     */
    public function valuesRedacted(): bool
    {
        return $this->samples[0]->bindings === null;
    }

    public function distinctLabel(): string
    {
        return $this->distinctBindings().($this->distinctBindings() >= self::MAX_DISTINCT ? '+' : '');
    }

    public function totalTimeMs(): float
    {
        return $this->totalTimeMs;
    }

    public function maxTimeMs(): float
    {
        return $this->maxTimeMs;
    }

    /**
     * The first few distinct value sets, e.g. ["(1)", "(2)", "(3)"]. Empty
     * when values are redacted or the query has none.
     *
     * @return list<string>
     */
    public function valueSamples(int $limit = 3): array
    {
        $samples = [];

        foreach ($this->samples as $query) {
            if ($query->bindings === null || $query->bindings === []) {
                return [];
            }

            $samples[] = ValueFormatter::tuple($query->bindings);
        }

        return array_slice($samples, 0, $limit);
    }

    /**
     * Tables read in full by the queries in this group.
     *
     * @return list<string>
     */
    public function scannedTables(): array
    {
        return array_keys($this->tables);
    }

    /**
     * A copy holding only the runs that took at least `$thresholdMs`, or null
     * when none did.
     */
    public function withMinTimeMs(float $thresholdMs): ?self
    {
        // Every run qualifies (the usual case: the recording tracked slow
        // queries from this same threshold). Exact, however many runs.
        if ($thresholdMs <= $this->minTimeMs) {
            return $this;
        }

        // A higher threshold than the recording used: filter the stored
        // timings, which cover the first 1,000 runs of this statement.
        $times = array_values(array_filter($this->times, static fn (float $time): bool => $time >= $thresholdMs));

        if ($times === []) {
            return null;
        }

        $copy = clone $this;
        $copy->times = $times;
        $copy->count = count($times);
        $copy->totalTimeMs = array_sum($times);

        $samples = array_values(array_filter($this->samples, static fn (RecordedQuery $q): bool => $q->timeMs >= $thresholdMs));
        $copy->samples = $samples === [] ? $this->samples : $samples;

        return $copy;
    }

    private function tally(RecordedQuery $query): void
    {
        $this->count++;
        $this->totalTimeMs += $query->timeMs;
        $this->maxTimeMs = max($this->maxTimeMs, $query->timeMs);
        $this->minTimeMs = min($this->minTimeMs, $query->timeMs);

        if (count($this->hashes) < self::MAX_DISTINCT) {
            $this->hashes[$query->valuesHash] = true;
        }

        if (count($this->times) < self::MAX_TIMES) {
            $this->times[] = $query->timeMs;
        }

        foreach ($query->scannedTables as $table) {
            $this->tables[$table] = true;
        }
    }
}
