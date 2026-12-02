<?php

declare(strict_types=1);

namespace QueryBudgetGuard\Testing;

use QueryBudgetGuard\Analysis\QueryReport;
use QueryBudgetGuard\Budget;
use QueryBudgetGuard\QueryBudgetGuard;

/**
 * Query budget assertions for PHPUnit (and Pest, via `uses()`).
 *
 * Every assertion returns the QueryReport so you can inspect it further.
 *
 * @mixin \Illuminate\Foundation\Testing\TestCase
 */
trait InteractsWithQueryBudget
{
    /**
     * Assert the callback stays within budget. Works like the middleware: a
     * limit you leave out comes from config/query-budget.php, and false
     * switches that check off.
     */
    public function assertWithinQueryBudget(
        callable $callback,
        int|false|null $max = null,
        int|false|null $duplicates = null,
        int|false|null $nPlusOne = null,
        int|float|false|null $slowMs = null,
        ?bool $tableScans = null,
    ): QueryReport {
        return QueryBudgetAssertions::assertWithinBudget(
            QueryBudgetAssertions::budget($max, $duplicates, $nPlusOne, $slowMs, $tableScans),
            $callback,
        );
    }

    /**
     * Assert no single query takes `$thresholdMs` or longer (config default: 100 ms).
     */
    public function assertNoSlowQueries(callable $callback, int|float|null $thresholdMs = null): QueryReport
    {
        return QueryBudgetAssertions::assertWithinBudget(
            Budget::make()->slowQueries($thresholdMs ?? QueryBudgetAssertions::defaultSlowMs()),
            $callback,
        );
    }

    /**
     * Assert no filtered SELECT reads a whole table (missing index), using EXPLAIN.
     */
    public function assertNoTableScans(callable $callback): QueryReport
    {
        return QueryBudgetAssertions::assertWithinBudget(Budget::make()->detectTableScans(), $callback);
    }

    /**
     * Assert the callback stays within a Budget object.
     */
    public function assertWithinBudget(Budget $budget, callable $callback): QueryReport
    {
        return QueryBudgetAssertions::assertWithinBudget($budget, $callback);
    }

    /**
     * Assert the callback runs exactly this many queries.
     */
    public function assertQueryCount(int $expected, callable $callback): QueryReport
    {
        return QueryBudgetAssertions::assertQueryCount($expected, $callback);
    }

    /**
     * Assert the callback runs at most this many queries.
     */
    public function assertMaxQueries(int $max, callable $callback): QueryReport
    {
        return QueryBudgetAssertions::assertWithinBudget(new Budget(maxQueries: $max), $callback);
    }

    /**
     * Assert no identical query (same SQL and bindings) runs twice.
     */
    public function assertNoDuplicateQueries(callable $callback): QueryReport
    {
        return QueryBudgetAssertions::assertWithinBudget(new Budget(maxDuplicates: 0), $callback);
    }

    /**
     * Assert no query shape is repeated per row from the same line of code.
     * The default threshold of 2 is deliberately strict for small test data.
     */
    public function assertNoNPlusOneQueries(callable $callback, int $threshold = QueryBudgetAssertions::STRICT_N_PLUS_ONE_THRESHOLD): QueryReport
    {
        return QueryBudgetAssertions::assertWithinBudget(new Budget(nPlusOneThreshold: $threshold), $callback);
    }

    /**
     * Record queries from now until the end of the test, then assert the
     * whole test stayed within budget. Same rules as assertWithinQueryBudget().
     */
    public function expectQueryBudget(
        int|false|null $max = null,
        int|false|null $duplicates = null,
        int|false|null $nPlusOne = null,
        int|float|false|null $slowMs = null,
        ?bool $tableScans = null,
    ): void {
        $budget = QueryBudgetAssertions::budget($max, $duplicates, $nPlusOne, $slowMs, $tableScans);
        $recorder = $this->app->make(QueryBudgetGuard::class)->recorder();
        $recording = $recorder->start($budget->tableScans, $budget->slowQueryMs);

        $this->beforeApplicationDestroyed(static function () use ($recorder, $recording, $budget): void {
            QueryBudgetAssertions::assertReportWithinBudget($budget, $recorder->stop($recording));
        });
    }

    /**
     * Run the callback and return what it executed, without asserting.
     */
    public function measureQueries(callable $callback): QueryReport
    {
        return QueryBudgetAssertions::measure($callback);
    }
}
