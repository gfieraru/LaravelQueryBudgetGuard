<?php

declare(strict_types=1);

namespace QueryBudgetGuard\Http\Middleware;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use QueryBudgetGuard\Analysis\QueryReport;
use QueryBudgetGuard\Analysis\Violation;
use QueryBudgetGuard\Budget;
use QueryBudgetGuard\Events\QueryBudgetViolated;
use QueryBudgetGuard\Exceptions\QueryBudgetExceededException;
use QueryBudgetGuard\QueryBudgetGuard;
use QueryBudgetGuard\Recording\QueryRecorder;
use QueryBudgetGuard\Ui\Renderer;
use Symfony\Component\HttpFoundation\Response;

/**
 * Checks a request against its query budget and, in local development,
 * shows the Query Budget overlay on HTML pages.
 *
 *     ->middleware('query.budget');                     // config defaults
 *     ->middleware('query.budget:20');                  // max 20 queries
 *     ->middleware('query.budget:max=20,duplicates=off,n_plus_one=3,slow=50,scans=on');
 *     ->middleware(EnforceQueryBudget::using(max: 20, nPlusOne: 3, slow: 50, scans: true));
 *     ->queryBudget(max: 20);                           // route macro
 */
final class EnforceQueryBudget
{
    public const ALIAS = 'query.budget';

    private const KEYS = [
        'max' => 'max_queries',
        'duplicates' => 'max_duplicates',
        'n_plus_one' => 'n_plus_one_threshold',
        'slow' => 'slow_query_ms',
        'scans' => 'table_scans',
    ];

    private const ACTIONS = ['exception', 'log', 'report'];

    public function __construct(
        private readonly QueryRecorder $recorder,
        private readonly QueryBudgetGuard $guard,
        private readonly Repository $config,
        private readonly Dispatcher $events,
        private readonly Renderer $ui,
        private readonly Application $app,
    ) {}

    /**
     * Build the middleware string for a route. Leave an argument out (null)
     * to use the config default, or pass false to switch that check off.
     */
    public static function using(
        int|false|null $max = null,
        int|false|null $duplicates = null,
        int|false|null $nPlusOne = null,
        int|false|null $slow = null,
        ?bool $scans = null,
    ): string {
        $params = array_filter(
            ['max' => $max, 'duplicates' => $duplicates, 'n_plus_one' => $nPlusOne, 'slow' => $slow, 'scans' => $scans],
            static fn (int|bool|null $value): bool => $value !== null,
        );

        if ($params === []) {
            return self::ALIAS;
        }

        $pairs = [];

        foreach ($params as $key => $value) {
            $pairs[] = $key.'='.match (true) {
                $value === false => 'off',
                $value === true => 'on',
                default => $value,
            };
        }

        return self::ALIAS.':'.implode(',', $pairs);
    }

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string ...$params): Response
    {
        if (! $this->config->get('query-budget.enabled', true) || $this->isExcepted($request)) {
            return $next($request);
        }

        $budget = $this->budget(array_values($params));
        $action = $this->action();
        $recording = $this->recorder->start($budget->tableScans, $budget->slowQueryMs);

        try {
            $response = $next($request);
        } finally {
            $report = $this->recorder->stop($recording);
        }

        if ($this->shouldExposeHeaders()) {
            $response->headers->set('X-Query-Budget-Count', (string) $report->count());
            $response->headers->set('X-Query-Budget-Duplicates', (string) $report->duplicateCount());
        }

        $violations = $budget->evaluate($report);

        if ($violations !== []) {
            $this->handleViolations($request, $budget, $report, $violations, $action);
        }

        if ($this->ui->shouldInject($request, $response)) {
            $this->ui->inject($response, $report, $budget, $violations, $this->context($request));
        }

        return $response;
    }

    /**
     * @param  non-empty-list<Violation>  $violations
     */
    private function handleViolations(Request $request, Budget $budget, QueryReport $report, array $violations, string $action): void
    {
        $this->events->dispatch(new QueryBudgetViolated($request, $budget, $report, $violations));

        $exception = QueryBudgetExceededException::fromViolations(
            $violations,
            $report,
            $this->context($request),
            $this->guard->maxSqlLength(),
            $budget,
        );

        match ($action) {
            'log' => Log::channel($this->logChannel())->warning($exception->getMessage(), [
                'route' => $this->context($request),
                'queries' => $report->count(),
                'violations' => array_map(
                    fn (Violation $violation): array => $violation->toArray($this->guard->maxSqlLength()),
                    $violations,
                ),
            ]),
            'report' => report($exception),
            default => throw $exception,
        };
    }

    /**
     * @param  list<string>  $params
     */
    private function budget(array $params): Budget
    {
        $defaults = $this->guard->defaultBudget();

        $budget = [
            'max_queries' => $defaults->maxQueries,
            'max_duplicates' => $defaults->maxDuplicates,
            'n_plus_one_threshold' => $defaults->nPlusOneThreshold,
            'slow_query_ms' => $defaults->slowQueryMs,
            'table_scans' => $defaults->tableScans,
        ];

        foreach ($params as $index => $param) {
            $param = trim($param);

            // "query.budget:20" is shorthand for "query.budget:max=20".
            [$key, $value] = str_contains($param, '=')
                ? array_map(trim(...), explode('=', $param, 2))
                : [$index === 0 ? 'max' : '', $param];

            if (! isset(self::KEYS[$key])) {
                throw new InvalidArgumentException(sprintf(
                    'Unknown query budget option [%s]. Use one of: %s.',
                    $key,
                    implode(', ', array_keys(self::KEYS)),
                ));
            }

            $budget[self::KEYS[$key]] = $key === 'scans'
                ? $this->switch($key, $value)
                : $this->limit($key, $value);
        }

        return Budget::fromArray($budget);
    }

    private function limit(string $key, string $value): ?int
    {
        if (in_array(strtolower($value), ['off', 'null', 'false'], true)) {
            return null;
        }

        if (! ctype_digit($value)) {
            throw new InvalidArgumentException(sprintf(
                'The query budget option [%s] must be a whole number or "off".',
                $key,
            ));
        }

        return (int) $value;
    }

    private function switch(string $key, string $value): bool
    {
        return match (strtolower($value)) {
            'on', 'true', '1', 'yes' => true,
            'off', 'false', '0', 'no' => false,
            default => throw new InvalidArgumentException(sprintf('The query budget option [%s] must be "on" or "off".', $key)),
        };
    }

    private function action(): string
    {
        $action = $this->config->get('query-budget.action', 'exception');
        $action = is_string($action) ? strtolower(trim($action)) : '';

        if (! in_array($action, self::ACTIONS, true)) {
            throw new InvalidArgumentException(sprintf(
                'Invalid query-budget.action [%s]. Use one of: %s.',
                $action,
                implode(', ', self::ACTIONS),
            ));
        }

        return $action;
    }

    private function logChannel(): ?string
    {
        $channel = $this->config->get('query-budget.log_channel');

        return is_string($channel) && $channel !== '' ? $channel : null;
    }

    private function isExcepted(Request $request): bool
    {
        /** @var array<int, string> $except */
        $except = (array) $this->config->get('query-budget.except', []);

        return $except !== [] && $request->is(...$except);
    }

    private function shouldExposeHeaders(): bool
    {
        return (bool) $this->config->get('query-budget.expose_headers', false)
            && ! $this->app->isProduction();
    }

    /**
     * A label for messages. Uses the route pattern ("posts/{post}") rather
     * than the raw URL, so ids and user input never reach the logs.
     */
    private function context(Request $request): string
    {
        $route = $request->route();
        $path = $route instanceof Route
            ? $route->uri()
            : (string) preg_replace('/[^\x20-\x7E]/', '', mb_substr($request->path(), 0, 200));

        return $request->method().' '.ltrim($path, '/');
    }
}
