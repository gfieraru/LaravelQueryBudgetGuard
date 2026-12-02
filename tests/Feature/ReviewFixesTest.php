<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\AssertionFailedError;
use QueryBudgetGuard\Budget;
use QueryBudgetGuard\Exceptions\QueryBudgetExceededException;
use QueryBudgetGuard\Facades\QueryBudget;
use QueryBudgetGuard\Recording\QueryRecorder;
use QueryBudgetGuard\Tests\Fixtures\Author;
use QueryBudgetGuard\Tests\Fixtures\Comment;
use QueryBudgetGuard\Tests\Fixtures\Post;

beforeEach(fn () => $this->seedPosts(3, 2));

$twice = fn () => function (): void {
    Post::query()->find(1);
    Post::query()->find(1);
};

// ---------------------------------------------------------------------------
// Test helpers use the same defaults as the middleware
// ---------------------------------------------------------------------------

it('keeps the config defaults for limits a test leaves out', function () use ($twice): void {
    // Only max is given, but max_duplicates: 0 still applies from config,
    // exactly as `query.budget:10` would on a route.
    expect(fn () => $this->assertWithinQueryBudget($twice(), max: 10))
        ->toThrow(AssertionFailedError::class, 'Duplicate queries');
});

it('lets a test switch a single check off with false', function () use ($twice): void {
    $this->assertWithinQueryBudget($twice(), max: 10, duplicates: false);
});

it('applies the same rule to Pest and expectQueryBudget()', function () use ($twice): void {
    expect(fn () => expect($twice())->toStayWithinQueryBudget(max: 10))
        ->toThrow(AssertionFailedError::class, 'Duplicate queries');

    expect($twice())->toStayWithinQueryBudget(max: 10, duplicates: false);
});

it('gives the same verdict in a test as on the route', function () use ($twice): void {
    Route::get('/twice', fn () => $twice()() ?? 'ok')->middleware('query.budget:10');

    $this->get('/twice')->assertServerError();

    expect(fn () => $this->assertWithinQueryBudget(fn () => $twice()(), max: 10))
        ->toThrow(AssertionFailedError::class);
});

// ---------------------------------------------------------------------------
// Values written straight into the SQL are redacted too
// ---------------------------------------------------------------------------

it('removes values written into the SQL when redaction is on', function (): void {
    config()->set('query-budget.redact_bindings', true);

    $report = QueryBudget::measure(function (): void {
        Author::query()->whereRaw("email = 'secret@example.com'")->first();
        DB::select("select * from authors where name = 'Author 1' and id = 987654321 /* token=abc123xyz */ -- user 7");
        DB::select('select * from authors where id = 0xDEADBEEF');
        Post::query()->whereIntegerInRaw('id', [7771001, 7772002])->get();
    });

    $text = serialize($report).implode(' ', array_map(fn ($q) => $q->sql, $report->queries()));

    expect($text)
        ->not->toContain('secret@example.com')
        ->not->toContain('Author 1')
        ->not->toContain('987654321')
        ->not->toContain('abc123xyz')
        ->not->toContain('user 7')
        ->not->toContain('DEADBEEF')
        ->not->toContain('7771001')
        ->and($report->queries()[0]->sql)->toBe('select * from "authors" where email = ? limit ?');
});

it('keeps inline values out of exception messages and logs', function (): void {
    config()->set('query-budget.redact_bindings', true);

    try {
        QueryBudget::enforce(['max_duplicates' => 0], function (): void {
            Author::query()->whereRaw("email = 'secret@example.com'")->first();
            Author::query()->whereRaw("email = 'secret@example.com'")->first();
        });
        $this->fail('Expected the budget to be exceeded.');
    } catch (QueryBudgetExceededException $e) {
        expect($e->getMessage())->toContain('email = ?')->not->toContain('secret');
    }
});

it('still tells apart queries that differ only by an inline value', function (): void {
    config()->set('query-budget.redact_bindings', true);

    $report = QueryBudget::measure(function (): void {
        DB::select("select * from authors where email = 'a@example.com'");
        DB::select("select * from authors where email = 'b@example.com'");
    });

    // Both display as "email = ?", but they are not duplicates of each other.
    expect($report->duplicates())->toBe([]);
});

it('shows the original SQL when redaction is off', function (): void {
    config()->set('query-budget.redact_bindings', false);

    $report = QueryBudget::measure(fn () => Author::query()->whereRaw("email = 'a@example.com'")->first());

    expect($report->queries()[0]->sql)->toContain("'a@example.com'");
});

// ---------------------------------------------------------------------------
// The memory cap no longer hides problems
// ---------------------------------------------------------------------------

it('finds duplicates and N+1 after the listing cap', function (): void {
    config()->set('query-budget.max_recorded_queries', 2);

    $report = QueryBudget::measure(function (): void {
        Post::all();
        Post::all();                                            // listing is full from here on
        foreach (Post::all() as $post) {
            $post->comments->count();                           // N+1, entirely past the cap
        }
        Comment::query()->find(1);
        Comment::query()->find(1);                              // duplicate, past the cap
    });

    expect($report->count())->toBe(8)
        ->and($report->queries())->toHaveCount(2)
        ->and($report->isTruncated())->toBeTrue()
        ->and($report->analysisIncomplete())->toBeFalse()
        ->and($report->duplicateCount())->toBe(3)
        ->and($report->nPlusOne(3))->toHaveCount(1);
});

it('says so when there are too many different queries to group', function (): void {
    config()->set('query-budget.max_recorded_queries', 1);        // groups capped at 1,000 per kind

    $report = QueryBudget::measure(function (): void {
        for ($i = 0; $i < 1_005; $i++) {
            event(new QueryExecuted("select * from t{$i} where id = ?", [1], 0.1, DB::connection()));
        }
    });

    expect($report->count())->toBe(1_005)
        ->and($report->analysisIncomplete())->toBeTrue();
});

it('caps the per-group value tracking and shows it as 1000+', function (): void {
    $report = QueryBudget::measure(function (): void {
        for ($i = 0; $i < 1_200; $i++) {
            event(new QueryExecuted('select * from "posts" where "id" = ?', [$i], 0.1, DB::connection()));
        }
    });

    [$group] = $report->nPlusOne(2);

    expect($group->count())->toBe(1_200)
        ->and($group->distinctLabel())->toBe('1000+');
});

it('does not report slow queries below the threshold even with a lower floor', function (): void {
    $report = QueryBudget::measure(function (): void {
        event(new QueryExecuted('select * from "posts" where "id" = ?', [1], 60.0, DB::connection()));
        event(new QueryExecuted('select * from "posts" where "id" = ?', [2], 150.0, DB::connection()));
    }, slowQueryMs: 50);

    expect($report->slowQueries(100))->toHaveCount(1)
        ->and($report->slowQueries(100)[0]->count())->toBe(1)
        ->and($report->slowQueries(50)[0]->count())->toBe(2);
});

// ---------------------------------------------------------------------------
// Pagination and write loops are not N+1
// ---------------------------------------------------------------------------

it('does not flag chunk(), chunkById(), eachById() or lazyById() as N+1', function (callable $loop): void {
    $this->seedPosts(5, 0);

    $report = QueryBudget::measure($loop);

    expect(Budget::make()->detectNPlusOne(2)->evaluate($report))->toBe([]);
})->with([
    'chunk' => [fn () => Post::query()->orderBy('id')->chunk(2, fn () => null)],
    'chunkById' => [fn () => Post::query()->chunkById(2, fn () => null)],
    'eachById' => [fn () => Post::query()->eachById(fn () => null, 2)],
    'lazyById' => [fn () => Post::query()->lazyById(2)->each(fn () => null)],
]);

it('does not flag a loop of inserts or updates as N+1', function (): void {
    $report = QueryBudget::measure(function (): void {
        foreach ([1, 2, 3, 4] as $i) {
            DB::table('comments')->insert(['post_id' => 1, 'body' => "c{$i}"]);
            DB::table('comments')->where('id', $i)->update(['body' => "u{$i}"]);
        }
    });

    expect(Budget::make()->detectNPlusOne(2)->evaluate($report))->toBe([]);
});

it('still flags a real N+1 next to a chunk loop', function (): void {
    $report = QueryBudget::measure(function (): void {
        Post::query()->chunkById(1, function ($posts): void {
            $posts->each(fn (Post $post) => $post->comments);
        });
    });

    expect(Budget::make()->detectNPlusOne(2)->evaluate($report))->toHaveCount(1);
});

// ---------------------------------------------------------------------------
// Octane: every request starts clean
// ---------------------------------------------------------------------------

it('drops leftover recordings when Octane starts a new request', function (): void {
    $recorder = app(QueryRecorder::class);
    $recorder->start(); // a request that died without reaching `finally`

    event('Laravel\Octane\Events\RequestReceived');

    expect($recorder->isRecording())->toBeFalse();
});

// ---------------------------------------------------------------------------
// Second review
// ---------------------------------------------------------------------------

it('compares array values by content', function (): void {
    expect(QueryBudgetGuard\Recording\QueryNormalizer::hashBindings([[1, 2]]))
        ->not->toBe(QueryBudgetGuard\Recording\QueryNormalizer::hashBindings([[3, 4]]))
        ->toBe(QueryBudgetGuard\Recording\QueryNormalizer::hashBindings([[1, 2]]))
        ->and(QueryBudgetGuard\Support\ValueFormatter::value([1, 'a', [2], 4, 5, 6, 7]))->toBe("[1, 'a', […], 4, 5, … +2]");
});

it('counts slow runs exactly at the recording threshold, past 1,000 runs', function (): void {
    $report = QueryBudget::measure(function (): void {
        for ($i = 0; $i < 1_500; $i++) {
            event(new QueryExecuted('select * from "posts" where "id" = ?', [$i], 120.0, DB::connection()));
        }
    }, slowQueryMs: 100);

    [$violation] = Budget::make()->slowQueries(100)->evaluate($report);

    expect($violation->actual)->toBe(1_500);
});

it('finds N+1 when the changing value is written into the SQL', function (): void {
    $report = QueryBudget::measure(function (): void {
        foreach (Post::all() as $post) {
            DB::select("select * from comments where post_id = {$post->id}");
        }
    });

    [$violation] = Budget::make()->detectNPlusOne(3)->evaluate($report);

    expect($violation->groups[0]->count())->toBe(3)
        ->and(implode("\n", $violation->details()))->toContain('3 different values');
});

it('does not flag a hand-written forPage() loop, but does flag per-item skip/take', function (): void {
    $pages = QueryBudget::measure(function (): void {
        for ($page = 1; $page <= 3; $page++) {
            Post::query()->forPage($page, 1)->get();
        }
    });

    $perItem = QueryBudget::measure(function (): void {
        foreach (Post::all() as $post) {
            $post->comments()->skip(1)->take(1)->get();
        }
    });

    expect(Budget::make()->detectNPlusOne(2)->evaluate($pages))->toBe([])
        ->and(Budget::make()->detectNPlusOne(2)->evaluate($perItem))->toHaveCount(1);
});

it('still checks the budget when the controller throws', function (): void {
    config()->set('query-budget.action', 'log');
    Illuminate\Support\Facades\Log::shouldReceive('channel')->once()->andReturnSelf();
    Illuminate\Support\Facades\Log::shouldReceive('warning')->once()
        ->withArgs(fn (string $message): bool => str_contains($message, 'Duplicate queries'));
    Illuminate\Support\Facades\Log::shouldReceive('error')->zeroOrMoreTimes();

    Route::get('/throws', function () {
        Post::query()->find(1);
        Post::query()->find(1);

        throw new RuntimeException('controller failed');
    })->middleware('query.budget:duplicates=0');

    // Laravel turns the exception into a 500 response inside the pipeline,
    // so the middleware still sees the queries and evaluates them.
    $this->get('/throws')->assertServerError();
});
