<?php

declare(strict_types=1);

namespace QueryBudgetGuard\Exceptions;

use Illuminate\Container\Container;
use Illuminate\Http\Request;
use QueryBudgetGuard\Analysis\QueryReport;
use QueryBudgetGuard\Analysis\Violation;
use QueryBudgetGuard\Budget;
use QueryBudgetGuard\Ui\Renderer;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Thrown when a request or callback goes over its query budget.
 *
 * In local development (UI enabled, APP_DEBUG=true, HTML request) it renders
 * the Query Budget report page. Everywhere else it is a plain 500, so with
 * APP_DEBUG=false users only see Laravel's generic error page.
 */
final class QueryBudgetExceededException extends RuntimeException
{
    /**
     * @param  non-empty-list<Violation>  $violations
     */
    public function __construct(
        string $message,
        public readonly array $violations,
        public readonly QueryReport $report,
        public readonly ?string $context = null,
        public readonly ?Budget $budget = null,
    ) {
        parent::__construct($message);
    }

    /**
     * @param  non-empty-list<Violation>  $violations
     */
    public static function fromViolations(
        array $violations,
        QueryReport $report,
        ?string $context = null,
        int $maxSqlLength = 500,
        ?Budget $budget = null,
    ): self {
        return new self(self::format($violations, $report, $context, $maxSqlLength), $violations, $report, $context, $budget);
    }

    /**
     * @param  list<Violation>  $violations
     */
    public static function format(array $violations, QueryReport $report, ?string $context = null, int $maxSqlLength = 500): string
    {
        $lines = [$context === null ? 'Query budget exceeded:' : "Query budget exceeded for [{$context}]:"];

        foreach ($violations as $violation) {
            $lines[] = '  - '.$violation->headline();

            foreach ($violation->details($maxSqlLength) as $detail) {
                $lines[] = '      '.$detail;
            }

            $lines[] = '      Fix: '.$violation->type->fix();
        }

        if ($report->analysisIncomplete()) {
            $lines[] = '  (So many different queries ran that some could not be grouped; duplicate and N+1 detection may be incomplete.'
                .' Raise query-budget.max_recorded_queries to track more.)';
        }

        return implode(PHP_EOL, $lines);
    }

    /**
     * Called by Laravel's exception handler. Returning false falls back to
     * the normal error page.
     */
    public function render(Request $request): Response|false
    {
        $container = Container::getInstance();

        if (! $container->bound(Renderer::class)) {
            return false;
        }

        $renderer = $container->make(Renderer::class);

        return $renderer->canRenderErrorPage($request) ? $renderer->errorPage($this) : false;
    }
}
