<?php

declare(strict_types=1);

namespace QueryBudgetGuard\Events;

use Illuminate\Http\Request;
use QueryBudgetGuard\Analysis\QueryReport;
use QueryBudgetGuard\Analysis\Violation;
use QueryBudgetGuard\Budget;

/**
 * Dispatched by the middleware whenever a request breaks its budget, before
 * the configured action (exception, log, report) runs. Listen to it to send
 * metrics to your own monitoring.
 */
final class QueryBudgetViolated
{
    /**
     * @param  non-empty-list<Violation>  $violations
     */
    public function __construct(
        public readonly Request $request,
        public readonly Budget $budget,
        public readonly QueryReport $report,
        public readonly array $violations,
    ) {}
}
