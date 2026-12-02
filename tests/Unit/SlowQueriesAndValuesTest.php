<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use QueryBudgetGuard\Analysis\ViolationType;
use QueryBudgetGuard\Budget;
use QueryBudgetGuard\Facades\QueryBudget;
use QueryBudgetGuard\Support\ValueFormatter;
use QueryBudgetGuard\Tests\Fixtures\Post;

/**
 * Pretend the database ran a query that took `$ms` milliseconds.
 */
function fakeQuery(string $sql, array $bindings, float $ms): void
{
    event(new QueryExecuted($sql, $bindings, $ms, DB::connection()));
}

beforeEach(fn () => $this->seedPosts(3, 1));

it('flags queries at or over the slow threshold, slowest first', function (): void {
    $report = QueryBudget::measure(function (): void {
        fakeQuery('select * from "posts" where "id" = ?', [1], 20);
        fakeQuery('select * from "reports" where "year" = ?', [2026], 450);
        fakeQuery('select * from "posts" where "title" like ?', ['%a%'], 120);
        fakeQuery('select * from "posts" where "title" like ?', ['%b%'], 100);
    });

    [$violation] = Budget::make()->slowQueries(100)->evaluate($report);

    expect($violation->type)->toBe(ViolationType::SlowQueries)
        ->and($violation->actual)->toBe(3)
        ->and($violation->headline())->toBe('Slow queries: 3 queries took 100 ms or longer.')
        ->and($violation->groups[0]->sql())->toContain('"reports"')
        ->and($violation->groups[1]->count())->toBe(2)
        ->and($violation->details())->toContain('   slowest run: 450 ms');
});

it('passes when every query is fast enough', function (): void {
    $report = QueryBudget::measure(fn () => Post::all());

    expect(Budget::make()->slowQueries(100)->evaluate($report))->toBe([]);
});

it('rejects a zero or negative slow threshold', function (): void {
    Budget::make()->slowQueries(0);
})->throws(InvalidArgumentException::class);

it('lists the values used when redaction is off, so similar queries can be told apart', function (): void {
    config()->set('query-budget.redact_bindings', false);

    $report = QueryBudget::measure(fn () => Post::all()->each(fn (Post $post) => $post->comments));

    [$violation] = Budget::make()->detectNPlusOne(2)->evaluate($report);

    expect($violation->details())->toContain('   values: (1), (2), (3)');
});

it('says how many different values there were when redaction is on', function (): void {
    config()->set('query-budget.redact_bindings', true);

    $report = QueryBudget::measure(fn () => Post::all()->each(fn (Post $post) => $post->comments));

    [$violation] = Budget::make()->detectNPlusOne(2)->evaluate($report);

    expect(implode("\n", $violation->details()))
        ->toContain('3 different values (hidden; set QUERY_BUDGET_REDACT_BINDINGS=false to show them)')
        ->not->toContain('(1)');
});

it('summarises long value lists', function (): void {
    config()->set('query-budget.redact_bindings', false);
    $this->seedPosts(4, 1);

    $report = QueryBudget::measure(fn () => Post::all()->each(fn (Post $post) => $post->comments));

    [$violation] = Budget::make()->detectNPlusOne(2)->evaluate($report);

    expect($violation->details())->toContain('   values: (1), (2), (3) +4 more')
        ->and($violation->toArray()['queries'][0]['distinct_values'])->toBe(7);
});

it('formats values safely and briefly', function (mixed $value, string $expected): void {
    expect(ValueFormatter::value($value))->toBe($expected);
})->with([
    'null' => [null, 'null'],
    'bool' => [true, 'true'],
    'int' => [42, '42'],
    'float' => [1.5, '1.5'],
    'string' => ['ada', "'ada'"],
    'quote' => ["it's", "'it\\'s'"],
    'newline' => ["a\nb", "'a b'"],
    'long' => [str_repeat('x', 80), "'".str_repeat('x', 60)."…'"],
    'binary' => ["\xff\xfe", '<binary 2 bytes>'],
    'date' => [new DateTimeImmutable('2026-01-02 03:04:05'), '2026-01-02 03:04:05'],
    'enum' => [ViolationType::NPlusOne, "'n_plus_one'"],
    'object' => [new stdClass, '<stdClass>'],
]);
