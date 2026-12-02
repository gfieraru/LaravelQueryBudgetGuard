<?php

declare(strict_types=1);

namespace QueryBudgetGuard\Testing;

use InvalidArgumentException;
use Pest\Expectation;
use QueryBudgetGuard\Budget;

/**
 * Registers the Pest expectations:
 *
 *     expect(fn () => $this->get('/posts'))->toStayWithinQueryBudget(max: 10);
 *     expect(fn () => ...)->toStayWithinBudget(Budget::make()->maxQueries(3));
 *     expect(fn () => Post::all())->toExecuteQueries(1);
 *     expect(fn () => ...)->toExecuteAtMostQueries(5);
 *     expect(fn () => ...)->toHaveNoDuplicateQueries();
 *     expect(fn () => ...)->toHaveNoNPlusOneQueries();
 *
 * @internal Called automatically from pest-expectations.php.
 */
final class PestExpectations
{
    private static bool $registered = false;

    public static function register(): void
    {
        if (self::$registered || ! class_exists(Expectation::class)) {
            return;
        }

        self::$registered = true;

        /** @var Expectation<null> $pest */
        $pest = new Expectation(null);

        // Like the middleware: limits left out come from config, false switches a check off.
        $pest->extend('toStayWithinQueryBudget', function (
            int|false|null $max = null,
            int|false|null $duplicates = null,
            int|false|null $nPlusOne = null,
            int|float|false|null $slowMs = null,
            ?bool $tableScans = null,
        ): Expectation {
            QueryBudgetAssertions::assertWithinBudget(
                QueryBudgetAssertions::budget($max, $duplicates, $nPlusOne, $slowMs, $tableScans),
                PestExpectations::callable($this->value),
            );

            return $this;
        });

        $pest->extend('toHaveNoSlowQueries', function (int|float|null $thresholdMs = null): Expectation {
            QueryBudgetAssertions::assertWithinBudget(
                Budget::make()->slowQueries($thresholdMs ?? QueryBudgetAssertions::defaultSlowMs()),
                PestExpectations::callable($this->value),
            );

            return $this;
        });

        $pest->extend('toHaveNoTableScans', function (): Expectation {
            QueryBudgetAssertions::assertWithinBudget(Budget::make()->detectTableScans(), PestExpectations::callable($this->value));

            return $this;
        });

        $pest->extend('toStayWithinBudget', function (Budget $budget): Expectation {
            QueryBudgetAssertions::assertWithinBudget($budget, PestExpectations::callable($this->value));

            return $this;
        });

        $pest->extend('toExecuteQueries', function (int $expected): Expectation {
            QueryBudgetAssertions::assertQueryCount($expected, PestExpectations::callable($this->value));

            return $this;
        });

        $pest->extend('toExecuteAtMostQueries', function (int $max): Expectation {
            QueryBudgetAssertions::assertWithinBudget(new Budget(maxQueries: $max), PestExpectations::callable($this->value));

            return $this;
        });

        $pest->extend('toHaveNoDuplicateQueries', function (): Expectation {
            QueryBudgetAssertions::assertWithinBudget(new Budget(maxDuplicates: 0), PestExpectations::callable($this->value));

            return $this;
        });

        $pest->extend('toHaveNoNPlusOneQueries', function (int $threshold = QueryBudgetAssertions::STRICT_N_PLUS_ONE_THRESHOLD): Expectation {
            QueryBudgetAssertions::assertWithinBudget(new Budget(nPlusOneThreshold: $threshold), PestExpectations::callable($this->value));

            return $this;
        });
    }

    /**
     * @internal
     */
    public static function callable(mixed $value): callable
    {
        if (! is_callable($value)) {
            throw new InvalidArgumentException('Query budget expectations need a callable, e.g. expect(fn () => $this->get(\'/\')).');
        }

        return $value;
    }
}
