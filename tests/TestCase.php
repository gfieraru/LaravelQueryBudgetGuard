<?php

declare(strict_types=1);

namespace QueryBudgetGuard\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as Orchestra;
use QueryBudgetGuard\QueryBudgetServiceProvider;
use QueryBudgetGuard\Testing\InteractsWithQueryBudget;
use QueryBudgetGuard\Tests\Fixtures\Author;
use QueryBudgetGuard\Tests\Fixtures\Comment;
use QueryBudgetGuard\Tests\Fixtures\Post;

abstract class TestCase extends Orchestra
{
    use InteractsWithQueryBudget;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('authors', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email');
        });

        Schema::create('posts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('author_id')->index();
            $table->string('title');
        });

        Schema::create('comments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('post_id')->index();
            $table->string('body');
        });
    }

    /**
     * @return list<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [QueryBudgetServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('query-budget.enabled', true);
        $app['config']->set('query-budget.action', 'exception');
        $app['config']->set('query-budget.ui.enabled', false);
    }

    /**
     * Create posts, each with its own author and some comments.
     */
    protected function seedPosts(int $posts = 3, int $commentsEach = 2): void
    {
        for ($i = 1; $i <= $posts; $i++) {
            $author = Author::query()->create(['name' => "Author {$i}", 'email' => "author{$i}@example.com"]);
            $post = Post::query()->create(['author_id' => $author->id, 'title' => "Post {$i}"]);

            for ($c = 1; $c <= $commentsEach; $c++) {
                Comment::query()->create(['post_id' => $post->id, 'body' => "Comment {$c}"]);
            }
        }
    }
}
