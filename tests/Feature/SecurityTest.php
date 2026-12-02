<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use QueryBudgetGuard\Exceptions\QueryBudgetExceededException;
use QueryBudgetGuard\Facades\QueryBudget;
use QueryBudgetGuard\Tests\Fixtures\Author;

beforeEach(function (): void {
    $this->seedPosts(1, 0);

    Route::get('/login-like', function () {
        Author::query()->where('email', 'secret@example.com')->first();
        Author::query()->where('email', 'secret@example.com')->first();

        return 'ok';
    })->middleware('query.budget:duplicates=0');
});

it('never keeps binding values when redaction is on', function (): void {
    config()->set('query-budget.redact_bindings', true);

    $report = QueryBudget::measure(fn () => Author::query()->where('email', 'secret@example.com')->first());

    expect($report->queries()[0]->bindings)->toBeNull()
        ->and(serialize($report))->not->toContain('secret@example.com');
});

it('keeps short display values when redaction is off', function (): void {
    config()->set('query-budget.redact_bindings', false);

    $report = QueryBudget::measure(fn () => Author::query()->where('email', 'secret@example.com')->first());

    expect($report->queries()[0]->bindings)->toBe(["'secret@example.com'"]);
});

it('does not put binding values in exception messages when redaction is on', function (): void {
    config()->set('query-budget.redact_bindings', true);
    $this->withoutExceptionHandling();

    try {
        $this->get('/login-like');
        $this->fail('Expected the budget to be exceeded.');
    } catch (QueryBudgetExceededException $e) {
        expect($e->getMessage())->not->toContain('secret@example.com')
            ->toContain('"email" = ?');
    }
});

it('hides SQL details from users when debug mode is off', function (): void {
    config()->set('app.debug', false);

    $this->get('/login-like')
        ->assertServerError()
        ->assertDontSee('authors')
        ->assertDontSee('Query budget');
});

it('does not add headers unless asked to', function (): void {
    config()->set('query-budget.action', 'log');

    $this->get('/login-like')->assertHeaderMissing('X-Query-Budget-Count');
});

it('adds headers when asked to, outside production', function (): void {
    config()->set('query-budget.action', 'log');
    config()->set('query-budget.expose_headers', true);

    $this->get('/login-like')
        ->assertHeader('X-Query-Budget-Count', '2')
        ->assertHeader('X-Query-Budget-Duplicates', '1');
});

it('never adds headers in production', function (): void {
    config()->set('query-budget.action', 'log');
    config()->set('query-budget.expose_headers', true);
    $this->app['env'] = 'production';

    $this->get('/login-like')->assertHeaderMissing('X-Query-Budget-Count');
});

it('shortens very long SQL in messages', function (): void {
    config()->set('query-budget.max_sql_length', 30);

    try {
        QueryBudget::enforce(['max_duplicates' => 0], function (): void {
            Author::query()->where('email', 'a')->where('name', 'b')->first();
            Author::query()->where('email', 'a')->where('name', 'b')->first();
        });
        $this->fail('Expected the budget to be exceeded.');
    } catch (QueryBudgetExceededException $e) {
        expect($e->getMessage())->toContain('2× select * from "authors" where…');
    }
});
