<?php

declare(strict_types=1);

/*
 * Table-scan detection against real MySQL / PostgreSQL servers.
 *
 * Skipped unless QB_LIVE_DB is "mysql" or "pgsql". CI starts both servers
 * (see .github/workflows/tests.yml). To run locally:
 *
 *     QB_LIVE_DB=pgsql DB_HOST=127.0.0.1 DB_PORT=5432 DB_DATABASE=testing \
 *     DB_USERNAME=postgres DB_PASSWORD=secret vendor/bin/pest --group=live-db
 */

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use QueryBudgetGuard\Facades\QueryBudget;
use QueryBudgetGuard\Recording\TableScanDetector;

beforeEach(function (): void {
    $driver = getenv('QB_LIVE_DB') ?: '';

    if (! in_array($driver, ['mysql', 'pgsql'], true)) {
        $this->markTestSkipped('Set QB_LIVE_DB=mysql or QB_LIVE_DB=pgsql to run against a live server.');
    }

    config()->set('database.connections.live', [
        'driver' => $driver,
        'host' => getenv('DB_HOST') ?: '127.0.0.1',
        'port' => getenv('DB_PORT') ?: ($driver === 'mysql' ? '3306' : '5432'),
        'database' => getenv('DB_DATABASE') ?: 'testing',
        'username' => getenv('DB_USERNAME') ?: ($driver === 'mysql' ? 'root' : 'postgres'),
        'password' => getenv('DB_PASSWORD') ?: '',
        'charset' => $driver === 'mysql' ? 'utf8mb4' : 'utf8',
        'prefix' => '',
    ]);

    $schema = Schema::connection('live');
    $schema->dropIfExists('qb_people');
    $schema->dropIfExists('qb_tiny');

    $schema->create('qb_people', function (Blueprint $table): void {
        $table->id();
        $table->string('email');            // no index: lookups must scan
        $table->string('name')->index();    // indexed
    });

    $schema->create('qb_tiny', function (Blueprint $table): void {
        $table->id();
        $table->string('code');             // no index, but only 5 rows
    });

    $db = DB::connection('live');

    foreach (array_chunk(range(1, 5000), 500) as $chunk) {
        $db->table('qb_people')->insert(array_map(
            static fn (int $i): array => ['email' => "person{$i}@example.com", 'name' => "Person {$i}"],
            $chunk,
        ));
    }

    $db->table('qb_tiny')->insert(array_map(static fn (int $i): array => ['code' => "c{$i}"], range(1, 5)));

    // Fresh statistics, as a real database would have.
    $driver === 'mysql'
        ? $db->select('ANALYZE TABLE qb_people, qb_tiny')
        : $db->statement('ANALYZE qb_people, qb_tiny');
});

afterEach(function (): void {
    if (in_array(getenv('QB_LIVE_DB') ?: '', ['mysql', 'pgsql'], true)) {
        Schema::connection('live')->dropIfExists('qb_people');
        Schema::connection('live')->dropIfExists('qb_tiny');
    }
});

function live(): Connection
{
    return DB::connection('live');
}

it('flags a lookup on a column without an index', function (): void {
    $report = QueryBudget::measure(
        fn () => live()->table('qb_people')->where('email', 'person42@example.com')->first(),
        detectTableScans: true,
    );

    expect($report->tableScans())->toHaveCount(1)
        ->and($report->tableScans()[0]->scannedTables())->toBe(['qb_people']);
})->group('live-db');

it('does not flag lookups that use an index or the primary key', function (): void {
    $report = QueryBudget::measure(function (): void {
        live()->table('qb_people')->where('name', 'Person 42')->first();
        live()->table('qb_people')->where('id', 42)->first();
    }, detectTableScans: true);

    expect($report->tableScans())->toBe([]);
})->group('live-db');

it('does not flag scans of tiny tables', function (): void {
    $report = QueryBudget::measure(
        fn () => live()->table('qb_tiny')->where('code', 'c3')->first(),
        detectTableScans: true,
    );

    expect($report->tableScans())->toBe([]);
})->group('live-db');

it('flags a scan inside a WITH query', function (): void {
    $report = QueryBudget::measure(
        fn () => live()->select('with p as (select * from qb_people) select * from p where email = ?', ['person7@example.com']),
        detectTableScans: true,
    );

    expect($report->tableScans())->toHaveCount(1);
})->group('live-db');

it('never runs extra queries through Laravel', function (): void {
    $report = QueryBudget::measure(
        fn () => live()->table('qb_people')->where('email', 'x')->first(),
        detectTableScans: true,
    );

    expect($report)->toHaveCount(1);
})->group('live-db');

it('leaves an open transaction usable when EXPLAIN fails', function (): void {
    live()->transaction(function (): void {
        live()->table('qb_tiny')->insert(['code' => 'in-transaction']);

        $tables = (new TableScanDetector)->detect(live(), 'select * from qb_missing_table where id = ?', [1]);

        // On PostgreSQL a failed statement would abort the transaction; the
        // savepoint must have prevented that.
        expect($tables)->toBe([])
            ->and(live()->table('qb_tiny')->where('code', 'in-transaction')->count())->toBe(1);
    });
})->group('live-db');
