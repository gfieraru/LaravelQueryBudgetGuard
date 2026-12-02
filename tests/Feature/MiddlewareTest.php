<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use QueryBudgetGuard\Events\QueryBudgetViolated;
use QueryBudgetGuard\Exceptions\QueryBudgetExceededException;
use QueryBudgetGuard\Http\Middleware\EnforceQueryBudget;
use QueryBudgetGuard\Tests\Fixtures\Post;

beforeEach(function (): void {
    $this->seedPosts(3, 2);

    $lazy = function () {
        return Post::all()->map(fn (Post $post): array => [
            'title' => $post->title,
            'comments' => $post->comments->count(),
        ]);
    };

    $eager = fn () => Post::with('comments')->get()->map(fn (Post $post): array => [
        'title' => $post->title,
        'comments' => $post->comments->count(),
    ]);

    Route::get('/lazy', $lazy)->middleware('query.budget:max=100,duplicates=off,n_plus_one=3');
    Route::get('/eager', $eager)->middleware('query.budget:max=2,n_plus_one=2');
    Route::get('/shorthand', $eager)->middleware('query.budget:1');
    Route::get('/defaults', $lazy)->middleware('query.budget');
    Route::get('/using', $eager)->middleware(EnforceQueryBudget::using(max: 1, duplicates: false));
    Route::get('/duplicates', function () {
        Post::query()->find(1);
        Post::query()->find(1);

        return 'ok';
    })->middleware('query.budget:duplicates=0');
    Route::get('/bad-option', $eager)->middleware('query.budget:maximum=3');
    Route::get('/bad-value', $eager)->middleware('query.budget:max=-1');
});

it('lets requests within budget through', function (): void {
    $this->get('/eager')->assertOk()->assertJsonCount(3);
});

it('fails a request that triggers N+1 loading', function (): void {
    $this->withoutExceptionHandling();

    expect(fn () => $this->get('/lazy'))->toThrow(
        QueryBudgetExceededException::class,
        'Possible N+1',
    );
});

it('renders a 500 response when exception handling is on', function (): void {
    $this->get('/lazy')->assertServerError();
});

it('fails a request with too many queries via the shorthand syntax', function (): void {
    $this->withoutExceptionHandling();

    expect(fn () => $this->get('/shorthand'))->toThrow(
        QueryBudgetExceededException::class,
        'Too many queries: 2 executed, budget is 1.',
    );
});

it('fails a request with duplicate queries', function (): void {
    $this->withoutExceptionHandling();

    expect(fn () => $this->get('/duplicates'))->toThrow(QueryBudgetExceededException::class, 'Duplicate queries');
});

it('uses the config defaults when no arguments are given', function (): void {
    config()->set('query-budget.defaults', ['max_queries' => 100, 'max_duplicates' => null, 'n_plus_one_threshold' => null]);

    $this->get('/defaults')->assertOk();

    config()->set('query-budget.defaults.n_plus_one_threshold', 2);

    $this->get('/defaults')->assertServerError();
});

it('builds middleware strings with EnforceQueryBudget::using()', function (): void {
    expect(EnforceQueryBudget::using())->toBe('query.budget')
        ->and(EnforceQueryBudget::using(max: 5, duplicates: false, nPlusOne: 3))
        ->toBe('query.budget:max=5,duplicates=off,n_plus_one=3');

    $this->get('/using')->assertServerError();
});

it('names the route pattern, not the raw URL, in the message', function (): void {
    Route::get('/posts/{post}', function (int $post) {
        Post::query()->find($post);
        Post::query()->find($post);

        return 'ok';
    })->middleware('query.budget:duplicates=0');

    $this->withoutExceptionHandling();

    expect(fn () => $this->get('/posts/1'))->toThrow(
        QueryBudgetExceededException::class,
        'Query budget exceeded for [GET posts/{post}]',
    );
});

it('rejects unknown or invalid options', function (string $uri, string $message): void {
    $this->withoutExceptionHandling();

    expect(fn () => $this->get($uri))->toThrow(InvalidArgumentException::class, $message);
})->with([
    ['/bad-option', 'Unknown query budget option [maximum]'],
    ['/bad-value', 'must be a whole number or "off"'],
]);

it('rejects an invalid action', function (): void {
    config()->set('query-budget.action', 'explode');
    $this->withoutExceptionHandling();

    expect(fn () => $this->get('/eager'))->toThrow(InvalidArgumentException::class, 'Invalid query-budget.action');
});

it('dispatches an event on every violation', function (): void {
    Event::fake([QueryBudgetViolated::class]);
    config()->set('query-budget.action', 'log');

    $this->get('/lazy')->assertOk();

    Event::assertDispatched(
        QueryBudgetViolated::class,
        fn (QueryBudgetViolated $event): bool => $event->report->count() === 4 && count($event->violations) === 1,
    );
});

it('logs instead of failing when action is "log"', function (): void {
    config()->set('query-budget.action', 'log');
    Log::shouldReceive('channel')->once()->andReturnSelf();
    Log::shouldReceive('warning')->once()->withArgs(
        fn (string $message, array $context): bool => str_contains($message, 'Possible N+1')
            && $context['route'] === 'GET lazy'
            && $context['queries'] === 4
            && $context['violations'][0]['type'] === 'n_plus_one',
    );

    $this->get('/lazy')->assertOk();
});

it('reports to the exception handler when action is "report"', function (): void {
    config()->set('query-budget.action', 'report');
    $reported = [];
    $this->app->make(Illuminate\Contracts\Debug\ExceptionHandler::class)
        ->reportable(function (QueryBudgetExceededException $e) use (&$reported): bool {
            $reported[] = $e;

            return false;
        });

    $this->get('/lazy')->assertOk();

    expect($reported)->toHaveCount(1);
});

it('does nothing when disabled', function (): void {
    config()->set('query-budget.enabled', false);

    $this->get('/lazy')->assertOk();
});

it('skips paths listed in "except"', function (): void {
    config()->set('query-budget.except', ['la*']);

    $this->get('/lazy')->assertOk();
});

it('works as global middleware, before routing', function (): void {
    config()->set('query-budget.defaults.n_plus_one_threshold', 2);
    Route::get('/unguarded', fn () => Post::all()->map(fn (Post $post) => $post->comments->count()));
    $this->app->make(Illuminate\Contracts\Http\Kernel::class)->pushMiddleware(EnforceQueryBudget::class);
    $this->withoutExceptionHandling();

    expect(fn () => $this->get('/unguarded?id=1'))->toThrow(QueryBudgetExceededException::class);
});

it('accepts slow= and scans= options', function (): void {
    Route::get('/scan', fn () => QueryBudgetGuard\Tests\Fixtures\Author::query()->where('name', 'x')->get())
        ->middleware('query.budget:max=10,slow=off,scans=on');
    Route::get('/no-scan', fn () => QueryBudgetGuard\Tests\Fixtures\Author::query()->where('name', 'x')->get())
        ->middleware('query.budget:max=10,slow=500,scans=off');

    $this->get('/no-scan')->assertOk();

    $this->withoutExceptionHandling();
    expect(fn () => $this->get('/scan'))->toThrow(QueryBudgetExceededException::class, 'Full table scans');
});

it('rejects an invalid scans value', function (): void {
    Route::get('/bad-scans', fn () => 'ok')->middleware('query.budget:scans=maybe');
    $this->withoutExceptionHandling();

    expect(fn () => $this->get('/bad-scans'))->toThrow(InvalidArgumentException::class, 'must be "on" or "off"');
});

it('builds slow and scans options with using()', function (): void {
    expect(EnforceQueryBudget::using(slow: 50, scans: true))->toBe('query.budget:slow=50,scans=on')
        ->and(EnforceQueryBudget::using(slow: false, scans: false))->toBe('query.budget:slow=off,scans=off');
});

it('includes the values in the log when redaction is off', function (): void {
    config()->set('query-budget.action', 'log');
    config()->set('query-budget.redact_bindings', false);
    Log::shouldReceive('channel')->once()->andReturnSelf();
    Log::shouldReceive('warning')->once()->withArgs(
        fn (string $message, array $context): bool => str_contains($message, 'values: (1), (2), (3)')
            && $context['violations'][0]['queries'][0]['values'] === ['(1)', '(2)', '(3)'],
    );

    $this->get('/lazy')->assertOk();
});
