<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\AssertionFailedError;
use QueryBudgetGuard\Budget;
use QueryBudgetGuard\Tests\Fixtures\Post;

beforeEach(function (): void {
    $this->seedPosts(3, 2);

    Route::get('/posts', fn () => Post::with('comments')->get());
});

$lazy = fn () => fn () => Post::all()->each(fn (Post $post) => $post->comments);
$eager = fn () => fn () => Post::with('comments')->get();

it('passes toStayWithinQueryBudget() for efficient code', function () use ($eager): void {
    expect($eager())->toStayWithinQueryBudget(max: 2, duplicates: 0, nPlusOne: 2);
});

it('works around HTTP requests', function (): void {
    expect(fn () => $this->get('/posts')->assertOk())->toStayWithinQueryBudget(max: 2);
});

it('fails toStayWithinQueryBudget() with a helpful message', function () use ($lazy): void {
    expect(fn () => expect($lazy())->toStayWithinQueryBudget(nPlusOne: 3))
        ->toThrow(AssertionFailedError::class, 'Possible N+1');
});

it('supports Budget objects', function () use ($eager): void {
    expect($eager())->toStayWithinBudget(Budget::make()->maxQueries(2));
});

it('counts queries exactly', function () use ($eager): void {
    expect($eager())->toExecuteQueries(2);

    expect(fn () => expect($eager())->toExecuteQueries(1))
        ->toThrow(AssertionFailedError::class, 'Expected 1 query, but 2 ran.');
});

it('checks a maximum', function () use ($eager, $lazy): void {
    expect($eager())->toExecuteAtMostQueries(2);

    expect(fn () => expect($lazy())->toExecuteAtMostQueries(2))->toThrow(AssertionFailedError::class);
});

it('detects duplicates', function (): void {
    expect(fn () => Post::query()->find(1))->toHaveNoDuplicateQueries();

    expect(fn () => expect(fn () => [Post::query()->find(1), Post::query()->find(1)])->toHaveNoDuplicateQueries())
        ->toThrow(AssertionFailedError::class, 'Duplicate queries');
});

it('detects N+1 loading', function () use ($eager, $lazy): void {
    expect($eager())->toHaveNoNPlusOneQueries();

    expect(fn () => expect($lazy())->toHaveNoNPlusOneQueries())->toThrow(AssertionFailedError::class, 'Possible N+1');
});

it('supports negation', function () use ($lazy): void {
    expect($lazy())->not->toHaveNoNPlusOneQueries();
});

it('requires a callable', function (): void {
    expect(fn () => expect('not callable')->toExecuteQueries(1))
        ->toThrow(InvalidArgumentException::class, 'need a callable');
});

it('detects slow queries', function (): void {
    expect(fn () => Post::all())->toHaveNoSlowQueries(100);

    $slow = fn () => event(new Illuminate\Database\Events\QueryExecuted('select * from "posts" where "id" = ?', [1], 300.0, Illuminate\Support\Facades\DB::connection()));

    expect(fn () => expect($slow)->toHaveNoSlowQueries())->toThrow(AssertionFailedError::class, 'Slow queries: 1 query took 100 ms or longer.');
});

it('detects full table scans', function (): void {
    expect(fn () => Post::query()->where('author_id', 1)->get())->toHaveNoTableScans();

    expect(fn () => expect(fn () => Post::query()->where('title', 'x')->get())->toHaveNoTableScans())
        ->toThrow(AssertionFailedError::class, 'scanned: posts');
});

it('combines every check in toStayWithinQueryBudget()', function () use ($eager): void {
    expect($eager())->toStayWithinQueryBudget(max: 2, duplicates: 0, nPlusOne: 2, slowMs: 100, tableScans: true);
});
