<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use QueryBudgetGuard\Facades\QueryBudget;
use QueryBudgetGuard\Recording\OriginResolver;
use QueryBudgetGuard\Recording\QueryRecorder;
use QueryBudgetGuard\Tests\Fixtures\Post;

beforeEach(fn () => $this->seedPosts(2, 1));

it('records nothing when no recording is active', function (): void {
    $recorder = app(QueryRecorder::class);

    Post::all();

    expect($recorder->isRecording())->toBeFalse();
});

it('supports nested recordings', function (): void {
    $inner = null;

    $outer = QueryBudget::measure(function () use (&$inner): void {
        Post::all();
        $inner = QueryBudget::measure(fn () => Post::all());
    });

    expect($outer)->toHaveCount(2)
        ->and($inner)->toHaveCount(1)
        ->and(app(QueryRecorder::class)->isRecording())->toBeFalse();
});

it('stops recording when the callback throws', function (): void {
    expect(fn () => QueryBudget::measure(function (): void {
        Post::all();
        throw new RuntimeException('boom');
    }))->toThrow(RuntimeException::class, 'boom');

    expect(app(QueryRecorder::class)->isRecording())->toBeFalse();
});

it('skips ignored queries, case-insensitively', function (): void {
    config()->set('query-budget.ignore', ['*FROM "COMMENTS"*']);

    $report = QueryBudget::measure(function (): void {
        Post::all();
        DB::table('comments')->get();
    });

    expect($report)->toHaveCount(1);
});

it('only counts the configured connections', function (): void {
    config()->set('query-budget.connections', ['some-other-connection']);

    expect(QueryBudget::measure(fn () => Post::all()))->toHaveCount(0);
});

it('caps the queries kept in memory but still counts them all', function (): void {
    config()->set('query-budget.max_recorded_queries', 3);

    $report = QueryBudget::measure(function (): void {
        for ($i = 0; $i < 10; $i++) {
            Post::query()->find(1);
        }
    });

    expect($report->count())->toBe(10)
        ->and($report->queries())->toHaveCount(3)
        ->and($report->isTruncated())->toBeTrue();
});

it('can skip origin tracking', function (): void {
    config()->set('query-budget.track_origin', false);

    $report = QueryBudget::measure(fn () => Post::all());

    expect($report->queries()[0]->origin)->toBeNull();
});

it('reports origins relative to the base path and skips vendor and excluded frames', function (): void {
    $resolver = new OriginResolver(dirname(__DIR__), [dirname(__DIR__, 2).'/src']);

    expect($resolver->resolve())->toBe('Unit/QueryRecorderTest.php:'.__LINE__);
});

it('sums query time', function (): void {
    $report = QueryBudget::measure(fn () => Post::all());

    expect($report->totalTimeMs())->toBeFloat()->toBeGreaterThanOrEqual(0.0);
});
