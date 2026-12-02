<?php

declare(strict_types=1);

namespace QueryBudgetGuard\Recording;

use QueryBudgetGuard\Analysis\QueryGroup;
use QueryBudgetGuard\Analysis\QueryReport;

/**
 * Collects the queries for one measured block of work (a request, a test,
 * a callback). Several recordings can be active at once, e.g. a test helper
 * wrapping a request that also has the middleware.
 *
 * Analysis is done as queries arrive, with running totals per group, so it
 * stays exact however many queries run. Only two things are bounded:
 * - the "all queries" list keeps the first `$limit` queries;
 * - each kind of group holds at most `10 × $limit` different queries. Past
 *   that, new distinct queries are counted but not grouped, and the report
 *   says its analysis is incomplete.
 */
final class Recording
{
    /** @var list<RecordedQuery> */
    private array $queries = [];

    /** @var int<0, max> */
    private int $total = 0;

    private float $timeMs = 0.0;

    private float $slowestMs = 0.0;

    /** @var array<string, QueryGroup> */
    private array $exact = [];

    /** @var array<string, QueryGroup> */
    private array $shapes = [];

    /** @var array<string, QueryGroup> */
    private array $slow = [];

    /** @var array<string, QueryGroup> */
    private array $scans = [];

    private bool $incomplete = false;

    private readonly int $maxGroups;

    /**
     * @param  int  $limit  Queries kept for the "all queries" list.
     * @param  bool  $explain  Whether this recording wants table-scan detection.
     * @param  float|null  $slowFloorMs  Queries at least this slow are tracked as slow.
     */
    public function __construct(
        private readonly int $limit,
        public readonly bool $explain = false,
        public readonly ?float $slowFloorMs = null,
    ) {
        $this->maxGroups = max(1000, $limit * 10);
    }

    public function add(RecordedQuery $query): void
    {
        $this->total++;
        $this->timeMs += $query->timeMs;
        $this->slowestMs = max($this->slowestMs, $query->timeMs);

        if (count($this->queries) < $this->limit) {
            $this->queries[] = $query;
        }

        $this->group($this->exact, $query->duplicateKey(), $query);
        $this->group($this->shapes, $query->shapeKey(), $query);

        if ($this->slowFloorMs !== null && $query->timeMs >= $this->slowFloorMs) {
            $this->group($this->slow, $query->sqlKey(), $query);
        }

        if ($query->scannedTables !== []) {
            $this->group($this->scans, $query->sqlKey(), $query);
        }
    }

    public function report(): QueryReport
    {
        return new QueryReport(
            queries: $this->queries,
            total: $this->total,
            totalTimeMs: $this->timeMs,
            slowestMs: $this->slowestMs,
            exact: array_values($this->exact),
            shapes: array_values($this->shapes),
            slow: array_values($this->slow),
            scans: array_values($this->scans),
            incomplete: $this->incomplete,
        );
    }

    /**
     * @param  array<string, QueryGroup>  $groups
     */
    private function group(array &$groups, string $key, RecordedQuery $query): void
    {
        if (isset($groups[$key])) {
            $groups[$key]->add($query);

            return;
        }

        if (count($groups) >= $this->maxGroups) {
            $this->incomplete = true;

            return;
        }

        $groups[$key] = new QueryGroup($key, $query);
    }
}
