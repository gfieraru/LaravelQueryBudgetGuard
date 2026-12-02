<?php

declare(strict_types=1);

namespace QueryBudgetGuard\Facades;

use Illuminate\Support\Facades\Facade;
use QueryBudgetGuard\QueryBudgetGuard;

/**
 * @method static \QueryBudgetGuard\Analysis\QueryReport measure(callable $callback)
 * @method static mixed enforce(\QueryBudgetGuard\Budget|array<mixed>|null $budget, callable $callback)
 * @method static \QueryBudgetGuard\Budget defaultBudget()
 * @method static \QueryBudgetGuard\Recording\QueryRecorder recorder()
 *
 * @see QueryBudgetGuard
 */
final class QueryBudget extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return QueryBudgetGuard::class;
    }
}
