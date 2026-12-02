<?php

declare(strict_types=1);

namespace QueryBudgetGuard;

use InvalidArgumentException;
use QueryBudgetGuard\Analysis\QueryGroup;
use QueryBudgetGuard\Analysis\QueryReport;
use QueryBudgetGuard\Analysis\Violation;
use QueryBudgetGuard\Analysis\ViolationType;

/**
 * The limits a block of work must stay within. Any limit set to null (or
 * false for table scans) is not checked. Budgets are immutable: every
 * method returns a copy.
 *
 *     Budget::make()
 *         ->maxQueries(10)
 *         ->maxDuplicates(0)
 *         ->detectNPlusOne(3)
 *         ->slowQueries(100)       // ms
 *         ->detectTableScans();
 */
final class Budget
{
    public function __construct(
        public readonly ?int $maxQueries = null,
        public readonly ?int $maxDuplicates = null,
        public readonly ?int $nPlusOneThreshold = null,
        public readonly ?float $slowQueryMs = null,
        public readonly bool $tableScans = false,
    ) {
        if ($maxQueries !== null && $maxQueries < 0) {
            throw new InvalidArgumentException('The query budget must be zero or more.');
        }

        if ($maxDuplicates !== null && $maxDuplicates < 0) {
            throw new InvalidArgumentException('The duplicate query budget must be zero or more.');
        }

        if ($nPlusOneThreshold !== null && $nPlusOneThreshold < 2) {
            throw new InvalidArgumentException('The N+1 threshold must be at least 2.');
        }

        if ($slowQueryMs !== null && $slowQueryMs <= 0) {
            throw new InvalidArgumentException('The slow query threshold must be more than 0 ms.');
        }
    }

    /**
     * A budget with no limits. Chain the methods below to add some.
     */
    public static function make(): self
    {
        return new self;
    }

    /**
     * Keys: max_queries, max_duplicates, n_plus_one_threshold, slow_query_ms,
     * table_scans.
     *
     * @param  array<mixed>  $config
     */
    public static function fromArray(array $config): self
    {
        $slow = self::numberOrNull($config['slow_query_ms'] ?? null);
        $max = self::numberOrNull($config['max_queries'] ?? null);
        $duplicates = self::numberOrNull($config['max_duplicates'] ?? null);
        $nPlusOne = self::numberOrNull($config['n_plus_one_threshold'] ?? null);

        return new self(
            maxQueries: $max === null ? null : (int) $max,
            maxDuplicates: $duplicates === null ? null : (int) $duplicates,
            nPlusOneThreshold: $nPlusOne === null ? null : (int) $nPlusOne,
            slowQueryMs: $slow === null ? null : (float) $slow,
            tableScans: self::bool($config['table_scans'] ?? false),
        );
    }

    public function maxQueries(?int $max): self
    {
        return new self($max, $this->maxDuplicates, $this->nPlusOneThreshold, $this->slowQueryMs, $this->tableScans);
    }

    public function maxDuplicates(?int $max): self
    {
        return new self($this->maxQueries, $max, $this->nPlusOneThreshold, $this->slowQueryMs, $this->tableScans);
    }

    public function detectNPlusOne(?int $threshold = 2): self
    {
        return new self($this->maxQueries, $this->maxDuplicates, $threshold, $this->slowQueryMs, $this->tableScans);
    }

    /**
     * Flag any single query that takes this many milliseconds or more.
     */
    public function slowQueries(int|float|null $thresholdMs = 100): self
    {
        return new self(
            $this->maxQueries,
            $this->maxDuplicates,
            $this->nPlusOneThreshold,
            $thresholdMs === null ? null : (float) $thresholdMs,
            $this->tableScans,
        );
    }

    /**
     * Flag SELECT queries with a WHERE clause that read a whole table
     * because no index could be used. Runs EXPLAIN once per distinct query.
     */
    public function detectTableScans(bool $detect = true): self
    {
        return new self($this->maxQueries, $this->maxDuplicates, $this->nPlusOneThreshold, $this->slowQueryMs, $detect);
    }

    /**
     * Check a report against this budget.
     *
     * @return list<Violation>
     */
    public function evaluate(QueryReport $report): array
    {
        $violations = [];

        if ($this->maxQueries !== null && $report->count() > $this->maxQueries) {
            $violations[] = new Violation(ViolationType::TooManyQueries, $report->count(), $this->maxQueries);
        }

        if ($this->maxDuplicates !== null && $report->duplicateCount() > $this->maxDuplicates) {
            $violations[] = new Violation(
                ViolationType::DuplicateQueries,
                $report->duplicateCount(),
                $this->maxDuplicates,
                $report->duplicates(),
            );
        }

        if ($this->nPlusOneThreshold !== null) {
            $groups = $report->nPlusOne($this->nPlusOneThreshold);

            if ($groups !== []) {
                $violations[] = new Violation(ViolationType::NPlusOne, count($groups), $this->nPlusOneThreshold, $groups);
            }
        }

        if ($this->slowQueryMs !== null) {
            $groups = $report->slowQueries($this->slowQueryMs);

            if ($groups !== []) {
                $slow = array_sum(array_map(static fn (QueryGroup $group): int => $group->count(), $groups));
                $violations[] = new Violation(ViolationType::SlowQueries, $slow, $this->slowQueryMs, $groups);
            }
        }

        if ($this->tableScans) {
            $groups = $report->tableScans();

            if ($groups !== []) {
                $violations[] = new Violation(ViolationType::TableScans, count($groups), 0, $groups);
            }
        }

        return $violations;
    }

    private static function numberOrNull(mixed $value): int|float|null
    {
        if ($value === null || $value === false || $value === '') {
            return null;
        }

        if (is_int($value) || is_float($value)) {
            return $value;
        }

        if (! is_string($value) || ! is_numeric($value)) {
            throw new InvalidArgumentException('Query budget limits must be numbers or null.');
        }

        return $value + 0;
    }

    private static function bool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return is_scalar($value) && in_array(strtolower((string) $value), ['1', 'true', 'on', 'yes'], true);
    }
}
