<?php

declare(strict_types=1);

namespace QueryBudgetGuard\Tests\Feature;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Test;
use QueryBudgetGuard\Budget;
use QueryBudgetGuard\Tests\Fixtures\Post;
use QueryBudgetGuard\Tests\TestCase;

/**
 * Written as a classic PHPUnit test class on purpose, to prove the trait
 * works without Pest.
 */
final class PhpUnitTraitTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->seedPosts(3, 2);

        Route::get('/posts', fn () => Post::with('comments')->get());
        Route::get('/posts-lazy', fn () => Post::all()->each(fn (Post $post) => $post->comments));
    }

    #[Test]
    public function it_asserts_a_request_stays_within_budget(): void
    {
        $report = $this->assertWithinQueryBudget(
            fn () => $this->get('/posts')->assertOk(),
            max: 2,
            duplicates: 0,
            nPlusOne: 2,
        );

        $this->assertCount(2, $report);
    }

    #[Test]
    public function it_uses_config_defaults_when_no_limits_are_given(): void
    {
        config()->set('query-budget.defaults', ['max_queries' => 1]);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('Too many queries: 2 executed, budget is 1.');

        $this->assertWithinQueryBudget(fn () => $this->get('/posts'));
    }

    #[Test]
    public function it_asserts_with_a_budget_object(): void
    {
        $this->assertWithinBudget(Budget::make()->maxQueries(2), fn () => $this->get('/posts'));
    }

    #[Test]
    public function it_asserts_an_exact_query_count_and_lists_the_queries_on_failure(): void
    {
        $this->assertQueryCount(2, fn () => $this->get('/posts'));

        try {
            $this->assertQueryCount(1, fn () => $this->get('/posts'));
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString('Expected 1 query, but 2 ran.', $e->getMessage());
            $this->assertStringContainsString('1. select * from "posts"', $e->getMessage());

            return;
        }

        $this->fail('The query count assertion should have failed.');
    }

    #[Test]
    public function it_asserts_a_maximum(): void
    {
        $this->assertMaxQueries(2, fn () => $this->get('/posts'));

        $this->expectException(AssertionFailedError::class);
        $this->assertMaxQueries(3, fn () => $this->get('/posts-lazy'));
    }

    #[Test]
    public function it_asserts_no_duplicates(): void
    {
        $this->assertNoDuplicateQueries(fn () => $this->get('/posts'));

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('Duplicate queries: 1 repeated execution, budget is 0.');
        $this->assertNoDuplicateQueries(function (): void {
            Post::query()->find(1);
            Post::query()->find(1);
        });
    }

    #[Test]
    public function it_asserts_no_n_plus_one(): void
    {
        $this->assertNoNPlusOneQueries(fn () => $this->get('/posts'));

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('Possible N+1');
        $this->assertNoNPlusOneQueries(fn () => $this->get('/posts-lazy'));
    }

    #[Test]
    public function it_allows_a_custom_n_plus_one_threshold(): void
    {
        $this->assertNoNPlusOneQueries(fn () => $this->get('/posts-lazy'), threshold: 4);
    }

    #[Test]
    public function it_checks_the_whole_test_with_expect_query_budget(): void
    {
        $this->expectQueryBudget(max: 3);

        $this->get('/posts')->assertOk();
        Post::query()->count();
    }

    #[Test]
    public function it_measures_without_asserting(): void
    {
        $report = $this->measureQueries(fn () => $this->get('/posts-lazy'));

        $this->assertSame(4, $report->count());
        $this->assertCount(1, $report->nPlusOne(3));
    }

    #[Test]
    public function it_asserts_no_slow_queries(): void
    {
        $this->assertNoSlowQueries(fn () => $this->get('/posts'), 100);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('Slow queries');
        $this->assertNoSlowQueries(fn () => event(new QueryExecuted('select 1 where 1 = ?', [1], 250.0, DB::connection())));
    }

    #[Test]
    public function it_asserts_no_table_scans(): void
    {
        $this->assertNoTableScans(fn () => $this->get('/posts'));

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('Full table scans');
        $this->assertNoTableScans(fn () => Post::query()->where('title', 'Post 1')->first());
    }
}
