<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use QueryBudgetGuard\Analysis\ViolationType;
use QueryBudgetGuard\Budget;
use QueryBudgetGuard\Facades\QueryBudget;
use QueryBudgetGuard\Recording\TableScanDetector;
use QueryBudgetGuard\Tests\Fixtures\Author;
use QueryBudgetGuard\Tests\Fixtures\Post;

beforeEach(fn () => $this->seedPosts(3, 1));

it('only explains single SELECT statements that filter rows', function (string $sql, bool $expected): void {
    expect(TableScanDetector::isExplainable($sql))->toBe($expected);
})->with([
    ['select * from "posts" where "id" = ?', true],
    ['  SELECT * FROM posts WHERE title = ?', true],
    ['(select * from a where x = 1) union (select * from b where y = 2)', true],
    ['select * from "posts"', false],
    ['update "posts" set "title" = ? where "id" = ?', false],
    ['delete from "posts" where "id" = ?', false],
    ['select * from posts where id = 1; drop table posts', false],
]);

it('detects a full table scan on SQLite', function (): void {
    $report = QueryBudget::measure(fn () => Author::query()->where('email', 'author1@example.com')->first(), detectTableScans: true);

    expect($report->tableScans())->toHaveCount(1)
        ->and($report->tableScans()[0]->scannedTables())->toBe(['authors']);
});

it('does not flag queries that use an index', function (): void {
    $report = QueryBudget::measure(function (): void {
        Post::query()->find(1);                       // primary key
        Post::query()->where('author_id', 1)->get();  // indexed column
        Post::all();                                  // no WHERE: reading everything is intended
    }, detectTableScans: true);

    expect($report->tableScans())->toBe([]);
});

it('does not run EXPLAIN unless asked to', function (): void {
    $report = QueryBudget::measure(fn () => Author::query()->where('email', 'x')->first());

    expect($report->queries()[0]->scannedTables)->toBe([]);
});

it('explains each distinct query once and never fires extra query events', function (): void {
    $events = 0;
    Event::listen(QueryExecuted::class, function () use (&$events): void {
        $events++;
    });

    $report = QueryBudget::measure(function (): void {
        foreach ([1, 2, 3] as $i) {
            Author::query()->where('email', "author{$i}@example.com")->first();
        }
    }, detectTableScans: true);

    expect($events)->toBe(3)
        ->and($report)->toHaveCount(3)
        ->and($report->tableScans()[0]->count())->toBe(3);
});

it('reports table scans as a budget violation', function (): void {
    $report = QueryBudget::measure(fn () => Author::query()->where('name', 'Author 1')->get(), detectTableScans: true);

    [$violation] = Budget::make()->detectTableScans()->evaluate($report);

    expect($violation->type)->toBe(ViolationType::TableScans)
        ->and($violation->headline())->toBe('Full table scans: 1 query read a whole table instead of using an index.')
        ->and($violation->details())->toContain('   scanned: authors');
});

it('swallows EXPLAIN errors instead of breaking the request', function (): void {
    $detector = new TableScanDetector;

    expect($detector->detect(DB::connection(), 'select * from missing_table where id = ?', [1]))->toBe([]);
});

it('parses MySQL / MariaDB plans', function (): void {
    $rows = [
        ['id' => 1, 'table' => 'users', 'type' => 'ALL', 'rows' => 5000, 'key' => null],
        ['id' => 1, 'table' => 'tiny', 'type' => 'ALL', 'rows' => 12, 'key' => null],
        ['id' => 1, 'table' => 'posts', 'type' => 'ref', 'rows' => 3, 'key' => 'posts_user_id_index'],
    ];

    expect(TableScanDetector::parseMysql($rows, 100))->toBe(['users']);
});

it('parses PostgreSQL plans, including nested nodes', function (): void {
    $plan = json_encode([[
        'Plan' => [
            'Node Type' => 'Hash Join',
            'Plan Rows' => 900,
            'Plans' => [
                ['Node Type' => 'Seq Scan', 'Relation Name' => 'orders', 'Plan Rows' => 900],
                ['Node Type' => 'Seq Scan', 'Relation Name' => 'countries', 'Plan Rows' => 10],
                ['Node Type' => 'Index Scan', 'Relation Name' => 'users', 'Plan Rows' => 1],
            ],
        ],
    ]]);

    expect(TableScanDetector::parsePgsql([['QUERY PLAN' => $plan]]))->toBe(['orders', 'countries'])
        ->and(TableScanDetector::parsePgsql([]))->toBe([]);
});

it('sizes PostgreSQL tables from the catalog, not from the rows a scan returns', function (): void {
    // A lookup by email returns ~1 row ("Plan Rows": 1) but reads the whole
    // 2-million-row table: that must be flagged.
    $sizes = [
        ['relname' => 'users', 'reltuples' => 2000000, 'bytes' => 300000000],
        ['relname' => 'countries', 'reltuples' => 40, 'bytes' => 8192],
        ['relname' => 'fresh', 'reltuples' => -1, 'bytes' => 819200],    // never analysed: ~5,000 rows
        ['relname' => 'tiny_fresh', 'reltuples' => -1, 'bytes' => 8192],  // never analysed: ~50 rows
    ];

    expect(TableScanDetector::filterPgsqlBySize(['users', 'countries', 'fresh', 'tiny_fresh', 'unknown'], $sizes, 100))
        ->toBe(['users', 'fresh', 'unknown']);
});

it('explains WITH queries that only read, and skips data-modifying ones', function (string $sql, bool $expected): void {
    expect(TableScanDetector::isExplainable($sql))->toBe($expected);
})->with([
    ['with recent as (select * from posts) select * from recent where title = ?', true],
    ['with gone as (delete from posts where id = ? returning *) select * from gone where id = ?', false],
]);

it('detects a full table scan inside a WITH query on SQLite', function (): void {
    $report = QueryBudget::measure(
        fn () => DB::select('with a as (select * from authors) select * from a where email = ?', ['author1@example.com']),
        detectTableScans: true,
    );

    expect($report->tableScans())->toHaveCount(1);
});

it('parses SQLite plans from old and new versions', function (): void {
    $rows = [
        ['detail' => 'SCAN users'],
        ['detail' => 'SCAN TABLE legacy'],
        ['detail' => 'SCAN posts USING COVERING INDEX posts_author_id_index'],
        ['detail' => 'SEARCH comments USING INDEX comments_post_id_index (post_id=?)'],
        ['detail' => 'SCAN CONSTANT ROW'],
    ];

    expect(TableScanDetector::parseSqlite($rows))->toBe(['users', 'legacy']);
});
