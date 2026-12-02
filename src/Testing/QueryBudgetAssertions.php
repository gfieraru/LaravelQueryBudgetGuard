<?php

declare(strict_types=1);

namespace QueryBudgetGuard\Testing;

use Illuminate\Container\Container;
use PHPUnit\Framework\Assert;
use QueryBudgetGuard\Analysis\QueryReport;
use QueryBudgetGuard\Budget;
use QueryBudgetGuard\Exceptions\QueryBudgetExceededException;
use QueryBudgetGuard\QueryBudgetGuard;

/**
 * Assertion logic shared by the PHPUnit trait and the Pest expectations.
 *
 * @internal
 */
final class QueryBudgetAssertions
{
    /**
     * Fallback threshold for assertNoNPlusOneQueries(). Test databases are
     * small, so any query shape repeated for two different rows is suspect.
     */
    public const STRICT_N_PLUS_ONE_THRESHOLD = 2;

    public static function measure(callable $callback, bool $detectTableScans = false, ?float $slowMs = null): QueryReport
    {
        return self::guard()->measure($callback, $detectTableScans, $slowMs);
    }

    /**
     * Same rules as the middleware: a limit you leave out (null) comes from
     * config/query-budget.php, and false switches that check off. So a test
     * passing max: 10 still checks duplicates, N+1, slow queries and table
     * scans, exactly as the route would.
     */
    public static function budget(
        int|false|null $max,
        int|false|null $duplicates,
        int|false|null $nPlusOne,
        int|float|false|null $slowMs = null,
        ?bool $tableScans = null,
    ): Budget {
        $defaults = self::guard()->defaultBudget();

        return new Budget(
            maxQueries: self::pick($max, $defaults->maxQueries),
            maxDuplicates: self::pick($duplicates, $defaults->maxDuplicates),
            nPlusOneThreshold: self::pick($nPlusOne, $defaults->nPlusOneThreshold),
            slowQueryMs: match (true) {
                $slowMs === false => null,
                $slowMs === null => $defaults->slowQueryMs,
                default => (float) $slowMs,
            },
            tableScans: $tableScans ?? $defaults->tableScans,
        );
    }

    private static function pick(int|false|null $value, ?int $default): ?int
    {
        return match (true) {
            $value === false => null,
            $value === null => $default,
            default => $value,
        };
    }

    /**
     * The slow-query threshold from config, or 100 ms.
     */
    public static function defaultSlowMs(): float
    {
        return self::guard()->defaultBudget()->slowQueryMs ?? 100.0;
    }

    public static function assertWithinBudget(Budget $budget, callable $callback): QueryReport
    {
        $report = self::measure($callback, $budget->tableScans, $budget->slowQueryMs);

        self::assertReportWithinBudget($budget, $report);

        return $report;
    }

    public static function assertReportWithinBudget(Budget $budget, QueryReport $report): void
    {
        $violations = $budget->evaluate($report);

        if ($violations !== []) {
            Assert::fail(QueryBudgetExceededException::format($violations, $report, maxSqlLength: self::guard()->maxSqlLength()));
        }

        // Count a passed assertion so PHPUnit does not flag the test as risky.
        Assert::assertThat($violations, Assert::isEmpty());
    }

    public static function assertQueryCount(int $expected, callable $callback): QueryReport
    {
        $report = self::measure($callback);

        Assert::assertSame(
            $expected,
            $report->count(),
            sprintf('Expected %d %s, but %d ran.%s', $expected, $expected === 1 ? 'query' : 'queries', $report->count(), self::listQueries($report)),
        );

        return $report;
    }

    private static function listQueries(QueryReport $report): string
    {
        $max = self::guard()->maxSqlLength();
        $lines = [];

        foreach (array_slice($report->queries(), 0, 25) as $i => $query) {
            $sql = (string) preg_replace('/\s+/', ' ', $query->sql);
            $lines[] = sprintf('  %d. %s', $i + 1, mb_strlen($sql) > $max ? mb_substr($sql, 0, $max).'…' : $sql);
        }

        return $lines === [] ? '' : PHP_EOL.implode(PHP_EOL, $lines);
    }

    private static function guard(): QueryBudgetGuard
    {
        return Container::getInstance()->make(QueryBudgetGuard::class);
    }
}
