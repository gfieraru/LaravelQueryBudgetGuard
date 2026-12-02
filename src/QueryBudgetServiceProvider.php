<?php

declare(strict_types=1);

namespace QueryBudgetGuard;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use QueryBudgetGuard\Analysis\QueryReport;
use QueryBudgetGuard\Http\Middleware\EnforceQueryBudget;
use QueryBudgetGuard\Recording\OriginResolver;
use QueryBudgetGuard\Recording\QueryRecorder;
use QueryBudgetGuard\Recording\TableScanDetector;
use QueryBudgetGuard\Ui\Renderer;

final class QueryBudgetServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/query-budget.php', 'query-budget');

        $this->app->singleton(QueryRecorder::class, static function (Application $app): QueryRecorder {
            $minRows = $app->make('config')->get('query-budget.table_scan_min_rows', 100);

            return new QueryRecorder(
                $app->make('config'),
                new OriginResolver($app->basePath(), [__DIR__]),
                new TableScanDetector(is_numeric($minRows) ? max(0, (int) $minRows) : 100),
            );
        });

        $this->app->singleton(QueryBudgetGuard::class);
        $this->app->singleton(Renderer::class);
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'query-budget');

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/query-budget.php' => $this->app->configPath('query-budget.php'),
            ], 'query-budget-config');

            $this->publishes([
                __DIR__.'/../resources/views' => $this->app->resourcePath('views/vendor/query-budget'),
            ], 'query-budget-views');
        }

        $this->app->make(Router::class)->aliasMiddleware(EnforceQueryBudget::ALIAS, EnforceQueryBudget::class);

        // One listener for the whole app. It returns immediately unless a
        // recording is active, so it is effectively free the rest of the time.
        DB::listen(function (QueryExecuted $query): void {
            $this->app->make(QueryRecorder::class)->record($query);
        });

        // Under Octane the recorder lives as long as the worker. Start every
        // request clean, in case the previous one died without reaching the
        // middleware's `finally` (a timeout or fatal error). Listening by
        // name costs nothing when Octane isn't installed.
        $this->app->make('events')->listen('Laravel\Octane\Events\RequestReceived', function (): void {
            $this->app->make(QueryRecorder::class)->reset();
        });

        $this->registerMacros();
    }

    private function registerMacros(): void
    {
        // Route::get('/posts', ...)->queryBudget(max: 20, duplicates: 0, nPlusOne: 3, slow: 50, scans: true);
        Route::macro('queryBudget', function (
            int|false|null $max = null,
            int|false|null $duplicates = null,
            int|false|null $nPlusOne = null,
            int|false|null $slow = null,
            ?bool $scans = null,
        ): Route {
            /** @var Route $this */
            return $this->middleware(EnforceQueryBudget::using($max, $duplicates, $nPlusOne, $slow, $scans));
        });

        $app = $this->app;

        // $report = DB::measureQueries(fn () => Post::with('author')->get());
        DatabaseManager::macro('measureQueries', fn (callable $callback): QueryReport => $app->make(QueryBudgetGuard::class)->measure($callback));

        // $posts = DB::withQueryBudget(Budget::make()->maxQueries(3), fn () => ...);
        DatabaseManager::macro(
            'withQueryBudget',
            /**
             * @param  Budget|array<mixed>|null  $budget
             */
            function (Budget|array|null $budget, callable $callback) use ($app): mixed {
                return $app->make(QueryBudgetGuard::class)->enforce($budget, $callback);
            },
        );
    }
}
