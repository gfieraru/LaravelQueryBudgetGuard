<?php

declare(strict_types=1);

use QueryBudgetGuard\Analysis\ViolationType;
use QueryBudgetGuard\Budget;
use QueryBudgetGuard\Facades\QueryBudget;
use QueryBudgetGuard\Tests\Fixtures\Post;

beforeEach(fn () => $this->seedPosts(3, 2));

it('is immutable and fluent', function (): void {
    $base = Budget::make();
    $budget = $base->maxQueries(10)->maxDuplicates(1)->detectNPlusOne(3);

    expect($base->maxQueries)->toBeNull()
        ->and($budget->maxQueries)->toBe(10)
        ->and($budget->maxDuplicates)->toBe(1)
        ->and($budget->nPlusOneThreshold)->toBe(3);
});

it('rejects invalid limits', function (callable $make): void {
    expect($make)->toThrow(InvalidArgumentException::class);
})->with([
    'negative max' => [fn () => new Budget(maxQueries: -1)],
    'negative duplicates' => [fn () => new Budget(maxDuplicates: -1)],
    'n+1 threshold below 2' => [fn () => new Budget(nPlusOneThreshold: 1)],
    'non-numeric config' => [fn () => Budget::fromArray(['max_queries' => 'lots'])],
]);

it('builds from a config array, treating null as "off"', function (): void {
    $budget = Budget::fromArray(['max_queries' => '20', 'max_duplicates' => null]);

    expect($budget->maxQueries)->toBe(20)
        ->and($budget->maxDuplicates)->toBeNull()
        ->and($budget->nPlusOneThreshold)->toBeNull();
});

it('passes when every limit is respected', function (): void {
    $report = QueryBudget::measure(fn () => Post::with('comments')->get());

    expect(Budget::make()->maxQueries(2)->maxDuplicates(0)->detectNPlusOne(2)->evaluate($report))->toBe([]);
});

it('reports too many queries', function (): void {
    $report = QueryBudget::measure(fn () => Post::with('comments', 'author')->get());

    [$violation] = Budget::make()->maxQueries(2)->evaluate($report);

    expect($violation->type)->toBe(ViolationType::TooManyQueries)
        ->and($violation->actual)->toBe(3)
        ->and($violation->limit)->toBe(2)
        ->and($violation->headline())->toBe('Too many queries: 3 executed, budget is 2.');
});

it('reports duplicate queries', function (): void {
    $report = QueryBudget::measure(function (): void {
        Post::query()->find(1);
        Post::query()->find(1);
        Post::query()->find(1);
    });

    [$violation] = Budget::make()->maxDuplicates(1)->evaluate($report);

    expect($violation->type)->toBe(ViolationType::DuplicateQueries)
        ->and($violation->actual)->toBe(2)
        ->and($violation->groups)->toHaveCount(1)
        ->and($violation->groups[0]->count())->toBe(3);
});

it('reports N+1 loading with the line that caused it', function (): void {
    $report = QueryBudget::measure(function (): void {
        foreach (Post::all() as $post) {
            $post->comments->count(); // lazy load, once per post
        }
    });

    [$violation] = Budget::make()->detectNPlusOne(3)->evaluate($report);

    expect($violation->type)->toBe(ViolationType::NPlusOne)
        ->and($violation->groups[0]->count())->toBe(3)
        ->and($violation->groups[0]->origin())->toEndWith('BudgetTest.php:'.(__LINE__ - 8));
});

it('does not treat repeated identical queries as N+1', function (): void {
    $report = QueryBudget::measure(function (): void {
        for ($i = 0; $i < 5; $i++) {
            Post::query()->find(1);
        }
    });

    expect(Budget::make()->detectNPlusOne(2)->evaluate($report))->toBe([]);
});

it('does not group the same query shape from different lines as N+1', function (): void {
    $report = QueryBudget::measure(function (): void {
        Post::query()->find(1);
        Post::query()->find(2);
        Post::query()->find(3);
    });

    expect(Budget::make()->detectNPlusOne(2)->evaluate($report))->toBe([]);
});
