<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use QueryBudgetGuard\Analysis\QueryReport;
use QueryBudgetGuard\Budget;
use QueryBudgetGuard\Exceptions\QueryBudgetExceededException;
use QueryBudgetGuard\Facades\QueryBudget;
use QueryBudgetGuard\Tests\Fixtures\Post;

beforeEach(fn () => $this->seedPosts(3, 1));

it('adds a queryBudget() macro to routes', function (): void {
    $route = Route::get('/macro', fn () => Post::all()->each(fn (Post $p) => $p->comments))
        ->queryBudget(max: 50, duplicates: false, nPlusOne: 3);

    expect($route->middleware())->toBe(['query.budget:max=50,duplicates=off,n_plus_one=3']);

    $this->get('/macro')->assertServerError();
});

it('adds DB::measureQueries()', function (): void {
    $report = DB::measureQueries(fn () => Post::with('comments')->get());

    expect($report)->toBeInstanceOf(QueryReport::class)->toHaveCount(2);
});

it('adds DB::withQueryBudget() which returns the callback result', function (): void {
    $posts = DB::withQueryBudget(Budget::make()->maxQueries(2), fn () => Post::with('comments')->get());

    expect($posts)->toHaveCount(3);
});

it('throws from DB::withQueryBudget() when the budget is broken', function (): void {
    DB::withQueryBudget(['max_queries' => 1], fn () => Post::with('comments')->get());
})->throws(QueryBudgetExceededException::class, 'Too many queries: 2 executed, budget is 1.');

it('enforces the config defaults when no budget is given', function (): void {
    config()->set('query-budget.defaults.max_queries', 0);

    QueryBudget::enforce(null, fn () => Post::all());
})->throws(QueryBudgetExceededException::class);

it('exposes the violations and report on the exception', function (): void {
    try {
        QueryBudget::enforce(Budget::make()->detectNPlusOne(2), function (): void {
            Post::all()->each(fn (Post $post) => $post->comments);
        });
    } catch (QueryBudgetExceededException $e) {
        expect($e->violations)->toHaveCount(1)
            ->and($e->report)->toHaveCount(4)
            ->and($e->violations[0]->toArray()['type'])->toBe('n_plus_one');

        return;
    }

    $this->fail('Expected the budget to be exceeded.');
});
