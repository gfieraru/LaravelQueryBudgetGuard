<?php

declare(strict_types=1);

namespace QueryBudgetGuard\Tests\Preview;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use QueryBudgetGuard\Tests\Fixtures\Author;
use QueryBudgetGuard\Tests\Fixtures\Post;
use QueryBudgetGuard\Tests\TestCase;

/**
 * Not part of the normal test run. Renders the UI with realistic problems
 * and saves it to build/ui-preview/ so you can open it in a browser:
 *
 *     composer preview
 */
final class UiPreviewTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('query-budget.ui.enabled', true);
        config()->set('query-budget.redact_bindings', false);
        config()->set('app.debug', true);

        $this->seedPosts(12, 3);

        $layout = fn (string $content): string => <<<HTML
            <!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
            <title>Demo app</title>
            <style>body{margin:0;font-family:Georgia,serif;background:#f6f3ee;color:#222}header{padding:24px 40px;background:#fff;border-bottom:1px solid #e5e0d8}
            main{max-width:760px;margin:40px auto;padding:0 20px}article{background:#fff;margin:0 0 14px;padding:16px 20px;border-radius:8px;border:1px solid #eee}
            h1{margin:0;font-size:22px} h2{margin:0 0 6px;font-size:18px} p{margin:0;color:#666}</style></head>
            <body><header><h1>My Blog</h1></header><main>{$content}</main></body></html>
            HTML;

        $listing = function () use ($layout): string {
            $html = '';

            Author::query()->where('email', 'author1@example.com')->first();        // table scan (no index on email)
            Author::query()->where('email', 'author1@example.com')->first();        // ...and a duplicate

            foreach (Post::all() as $post) {
                $html .= '<article><h2>'.e($post->title).'</h2><p>by '.e($post->author->name)  // N+1
                    .' · '.$post->comments->count().' comments</p></article>';               // N+1
            }

            event(new QueryExecuted('select count(*) as aggregate from "page_views" where "created_at" >= ?', ['2026-11-01 00:00:00'], 284.6, DB::connection()));

            return $layout($html);
        };

        Route::get('/blog', $listing)->middleware('query.budget:max=20,n_plus_one=3,slow=100,scans=on');
        Route::get('/blog-error', $listing)->middleware('query.budget:max=20,n_plus_one=3,slow=100,scans=on');
        Route::get('/blog-fast', fn () => $layout(Post::with('author', 'comments')->get()->map(
            fn (Post $post): string => '<article><h2>'.e($post->title).'</h2><p>by '.e($post->author->name).'</p></article>',
        )->implode('')))->middleware('query.budget:max=20,n_plus_one=3,slow=100,scans=on');
    }

    #[Test]
    public function it_renders_the_previews(): void
    {
        $dir = dirname(__DIR__, 2).'/build/ui-preview';
        @mkdir($dir, 0777, true);

        config()->set('query-budget.action', 'log');
        file_put_contents("{$dir}/overlay-problems.html", (string) $this->get('/blog')->getContent());
        file_put_contents("{$dir}/overlay-ok.html", (string) $this->get('/blog-fast')->getContent());

        config()->set('query-budget.action', 'exception');
        file_put_contents("{$dir}/error-page.html", (string) $this->get('/blog-error')->getContent());

        $this->assertFileExists("{$dir}/error-page.html");
    }
}
