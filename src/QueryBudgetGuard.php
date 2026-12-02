<?php

declare(strict_types=1);

namespace QueryBudgetGuard;

use Illuminate\Contracts\Config\Repository;
use QueryBudgetGuard\Analysis\QueryReport;
use QueryBudgetGuard\Exceptions\QueryBudgetExceededException;
use QueryBudgetGuard\Recording\QueryRecorder;

/**
 * Entry point behind the QueryBudget facade and the DB macros.
 */
final class QueryBudgetGuard
{
    public function __construct(
        private readonly QueryRecorder $recorder,
        private readonly Repository $config,
    ) {}

    /**
     * Run the callback and return a report of the queries it executed.
     *
     * @param  bool  $detectTableScans  Also EXPLAIN each distinct SELECT to find full table scans.
     * @param  int|float|null  $slowQueryMs  Track queries at least this slow (default: the config value).
     */
    public function measure(callable $callback, bool $detectTableScans = false, int|float|null $slowQueryMs = null): QueryReport
    {
        $recording = $this->recorder->start($detectTableScans, $slowQueryMs === null ? null : (float) $slowQueryMs);

        try {
            $callback();
        } finally {
            $report = $this->recorder->stop($recording);
        }

        return $report;
    }

    /**
     * Run the callback and throw if it goes over the budget. Returns whatever
     * the callback returns.
     *
     * @template TReturn
     *
     * @param  Budget|array<mixed>|null  $budget
     * @param  callable(): TReturn  $callback
     * @return TReturn
     *
     * @throws QueryBudgetExceededException
     */
    public function enforce(Budget|array|null $budget, callable $callback): mixed
    {
        $budget = $this->resolveBudget($budget);
        $recording = $this->recorder->start($budget->tableScans, $budget->slowQueryMs);

        try {
            $result = $callback();
        } finally {
            $report = $this->recorder->stop($recording);
        }

        $violations = $budget->evaluate($report);

        if ($violations !== []) {
            throw QueryBudgetExceededException::fromViolations($violations, $report, maxSqlLength: $this->maxSqlLength(), budget: $budget);
        }

        return $result;
    }

    /**
     * The budget configured under `query-budget.defaults`.
     */
    public function defaultBudget(): Budget
    {
        /** @var array<mixed> $defaults */
        $defaults = (array) $this->config->get('query-budget.defaults', []);

        return Budget::fromArray($defaults);
    }

    public function recorder(): QueryRecorder
    {
        return $this->recorder;
    }

    public function maxSqlLength(): int
    {
        $length = $this->config->get('query-budget.max_sql_length', 500);

        return is_numeric($length) ? max(20, (int) $length) : 500;
    }

    /**
     * @param  Budget|array<mixed>|null  $budget
     */
    private function resolveBudget(Budget|array|null $budget): Budget
    {
        return match (true) {
            $budget instanceof Budget => $budget,
            is_array($budget) => Budget::fromArray($budget),
            default => $this->defaultBudget(),
        };
    }
}
