<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use QueryBudgetGuard\Tests\Fixtures\Post;
use QueryBudgetGuard\Ui\SqlHighlighter;

beforeEach(function (): void {
    $this->seedPosts(3, 2);

    config()->set('query-budget.ui.enabled', true);
    config()->set('app.debug', true);

    $page = fn (string $body) => response("<!doctype html><html><head><title>t</title></head><body><h1>App</h1>{$body}</body></html>");

    Route::get('/page-ok', fn () => $page(Post::with('comments')->get()->count().' posts'))
        ->middleware('query.budget:max=10,n_plus_one=2');

    Route::get('/page-lazy', fn () => $page((string) Post::all()->sum(fn (Post $post) => $post->comments->count())))
        ->middleware('query.budget:max=3,n_plus_one=2');

    Route::get('/json', fn () => Post::all()->each(fn (Post $post) => $post->comments))
        ->middleware('query.budget:n_plus_one=2');

    Route::get('/no-body', fn () => response('plain text, no body tag'))->middleware('query.budget');
    Route::get('/redirect', fn () => redirect('/page-ok'))->middleware('query.budget');

    Route::get('/xss', function () use ($page) {
        DB::select("select '<script>alert(1)</script>' as x where 1 = ?", ['<img src=x onerror=alert(2)>']);

        return $page('');
    })->middleware('query.budget');
});

it('adds the overlay to HTML pages within budget', function (): void {
    $this->get('/page-ok')
        ->assertOk()
        ->assertSee('id="query-budget-guard"', false)
        ->assertSee('data-status="ok"', false)
        ->assertSee('Within budget')
        ->assertSee('<h1>App</h1>', false);
});

it('shows problems in the overlay when the action does not stop the request', function (): void {
    config()->set('query-budget.action', 'log');

    $this->get('/page-lazy')
        ->assertOk()
        ->assertSee('data-status="fail"', false)
        ->assertSee('2 problems found')
        ->assertSee('Possible N+1')
        ->assertSee('How to fix')
        ->assertSee('UiTest.php', false);
});

it('puts the overlay just before the closing body tag', function (): void {
    $html = $this->get('/page-ok')->getContent();

    expect(strrpos($html, '</body>'))->toBeGreaterThan(strrpos($html, 'query-budget-guard-template'));
});

it('shows the full report page instead of the error page in debug mode', function (): void {
    $this->get('/page-lazy')
        ->assertStatus(500)
        ->assertSee('Query budget exceeded')
        ->assertSee('This request was stopped')
        ->assertSee('N+1')
        ->assertSee('What to fix');
});

it('keeps the normal JSON error for API requests', function (): void {
    $this->getJson('/json')
        ->assertStatus(500)
        ->assertDontSee('query-budget-guard');
});

it('never injects into JSON, plain-text or redirect responses', function (string $uri): void {
    config()->set('query-budget.action', 'log');

    $this->get($uri)->assertDontSee('query-budget-guard');
})->with(['/json', '/no-body', '/redirect']);

it('is not shown when the UI is disabled', function (): void {
    config()->set('query-budget.ui.enabled', false);

    $this->get('/page-ok')->assertDontSee('query-budget-guard');
});

it('is never shown in production, even if enabled', function (): void {
    config()->set('query-budget.action', 'log');
    $this->app['env'] = 'production';

    $this->get('/page-ok')->assertDontSee('query-budget-guard');
    $this->get('/page-lazy')->assertDontSee('query-budget-guard');
});

it('does not render the report page when debug mode is off', function (): void {
    config()->set('app.debug', false);

    $this->get('/page-lazy')->assertStatus(500)->assertDontSee('What to fix');
});

it('does not show the badge when debug mode is off, even if the UI is switched on', function (): void {
    config()->set('app.debug', false);
    config()->set('query-budget.ui.enabled', true);
    config()->set('query-budget.action', 'log');

    $this->get('/page-ok')->assertOk()->assertDontSee('query-budget-guard');
    $this->get('/page-lazy')->assertOk()->assertDontSee('query-budget-guard');
});

it('escapes SQL and values so nothing from a query can become markup', function (): void {
    config()->set('query-budget.redact_bindings', false);

    $html = $this->get('/xss')->assertOk()->getContent();

    expect($html)->not->toContain('<script>alert(1)')
        ->not->toContain('<img src=x')
        ->toContain('&lt;script&gt;alert(1)');
});

it('uses the CSP nonce from Vite when the app sets one', function (): void {
    app(Illuminate\Foundation\Vite::class)->useCspNonce('test-nonce-123');

    $this->get('/page-ok')->assertSee('nonce="test-nonce-123"', false);
});

it('can sit in the bottom-left corner', function (): void {
    config()->set('query-budget.ui.position', 'bottom-left');

    $this->get('/page-ok')->assertSee('data-position="bottom-left"', false);
});

it('highlights SQL safely', function (): void {
    $html = SqlHighlighter::highlight('select * from "users" where "name" = \'<b>\' and id in (?, 2)');

    expect($html)
        ->toContain('<span class="kw">select</span>')
        ->toContain('<span class="id">&quot;users&quot;</span>')
        ->toContain('<span class="str">&#039;&lt;b&gt;&#039;</span>')
        ->toContain('<span class="ph">?</span>')
        ->toContain('<span class="num">2</span>')
        ->not->toContain('<b>');
});
