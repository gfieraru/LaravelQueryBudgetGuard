# Laravel Query Budget Guard

Give every route and every test a **query budget**. Find N+1 queries,
duplicate queries, slow queries and missing indexes while you develop, and
make your test suite fail the moment someone adds one.

```text
Query budget exceeded for [GET posts]:
  - Possible N+1: 1 place ran the same query once per item (threshold is 5).
      20× select * from "comments" where "comments"."post_id" = ?  (app/Http/Controllers/PostController.php:24)
         values: (1), (2), (3) +17 more
      Fix: Eager load the relationship before the loop with `->with('relation')` or `->load('relation')`.
  - Full table scans: 1 query read a whole table instead of using an index.
      1× select * from "users" where "email" = ? limit 1  (app/Http/Middleware/Team.php:18)
         scanned: users
      Fix: Add an index on the column used in the WHERE clause, e.g. `$table->index('email')` in a migration.
```

It points at **the line in your code** that caused the problem, shows the
values used, and tells you how to fix it.

**What it checks:** too many queries, duplicate queries, N+1 loading, slow
queries, full table scans (missing indexes).

**Where it checks:**

- 🖥️ **In the browser:** a floating badge on every page, which opens a full report.
- 🧪 **In tests:** PHPUnit assertions and Pest expectations.
- 🛣️ **On routes:** middleware that fails, logs or reports a request.

Requires PHP 8.2+ and Laravel 11, 12 or 13.

> **Built for local development and CI.** It is on only when `APP_ENV` is
> `local` or `testing`. On staging, production or any other environment it is
> off unless you turn it on, and even then it only logs (no UI, no errors for
> users, values hidden). See [Production](#production).

---

## Contents

1. [Install](#install)
2. [The developer UI](#the-developer-ui)
3. [Protect a route](#protect-a-route)
4. [Use it in tests](#use-it-in-tests)
5. [Use it anywhere in code](#use-it-anywhere-in-code)
6. [Seeing the values in queries](#seeing-the-values-in-queries)
7. [Configuration](#configuration)
8. [How detection works](#how-detection-works)
9. [Production](#production)
10. [Security](#security)
11. [How it compares](#how-it-compares)
12. [Testing this package](#testing-this-package)

---

## Install

```bash
composer require querybudget/laravel-query-budget-guard --dev
```

The service provider is discovered automatically. Optionally publish the config:

```bash
php artisan vendor:publish --tag=query-budget-config
```

Then add the middleware to the routes you want to watch, or to all of them
(see below). Until you do, the only thing running is one `DB::listen()`
listener, which returns immediately when nothing is being measured.

---

## The developer UI

With `APP_ENV=local` and `APP_DEBUG=true`, every HTML page that uses the
middleware gets a small badge in the bottom-right corner:

- 🟢 **green** `12 / 50 queries ✓`: within budget
- 🟠 **orange**: over 80% of the budget
- 🔴 **red, pulsing** `58 / 50 queries · 3 issues`: something to fix

Click it to open the report:

| Part           | What you see                                                                 |
|----------------|------------------------------------------------------------------------------|
| Header         | "3 problems found", the route, total queries and DB time, a budget meter    |
| Six tiles      | Queries, Duplicates, N+1, Slow, Table scans, DB time, each marked ✓ or ✕    |
| What to fix    | One colour-coded card per problem, most important first: the SQL (highlighted), how many times it ran, the **file and line** (click to copy), the **values** used and a **How to fix** tip |
| All queries    | Every query in order, with timing bars and DUP / N+1 / SLOW / SCAN tags     |

When the budget is broken and the action is `exception`, you get the same
report as a **full error page** instead of Laravel's stack trace.

The panel opens by itself when there are problems, and remembers if you close
it. `Esc` closes it. It lives in a Shadow DOM, so your CSS can't break it and
it can't break your page. It works with a strict Content-Security-Policy if you
use `Vite::useCspNonce()`.

It is **never** shown in production, on JSON/AJAX responses, or when
`APP_DEBUG=false`. Turn it off with `QUERY_BUDGET_UI=false`.

Want to see it without an app? Run `composer preview` in this package and open
the files in `build/ui-preview/`.

---

## Protect a route

Add the `query.budget` middleware. With no arguments it uses the defaults from
`config/query-budget.php`:

```php
Route::get('/posts', [PostController::class, 'index'])->middleware('query.budget');
```

Watch every route (recommended for local development):

```php
// bootstrap/app.php
->withMiddleware(function (Middleware $middleware) {
    $middleware->prepend(\QueryBudgetGuard\Http\Middleware\EnforceQueryBudget::class);
})
```

The middleware counts the queries that run *inside* it. Prepend it (as
above) so session and auth queries from later middleware are included.
Queries run while a streamed response is sent, or in `terminate()`, happen
after it finishes and are not counted.

Set your own limits per route:

```php
->middleware('query.budget:20')                    // at most 20 queries
->middleware('query.budget:max=20,n_plus_one=3,slow=50,scans=on,duplicates=off')
```

| Option       | Meaning                                                | Example          |
|--------------|--------------------------------------------------------|------------------|
| `max`        | most queries allowed                                   | `max=20`         |
| `duplicates` | identical repeated queries allowed                     | `duplicates=0`   |
| `n_plus_one` | repeats from one line that count as N+1 (2 or more)    | `n_plus_one=3`   |
| `slow`       | flag any query taking this many ms or more             | `slow=50`        |
| `scans`      | look for full table scans with EXPLAIN                 | `scans=on`       |

Use `off` to switch a check off. Prefer typed code? Use the route macro or
`using()`:

```php
use QueryBudgetGuard\Http\Middleware\EnforceQueryBudget;

Route::get('/posts', PostIndex::class)->queryBudget(max: 20, nPlusOne: 3, slow: 50, scans: true);
Route::get('/posts', PostIndex::class)->middleware(EnforceQueryBudget::using(max: 20, duplicates: false));
```

### What happens when a budget is broken

Set `QUERY_BUDGET_ACTION` (or `action` in the config):

| Action      | What it does                                                                     | Default in            |
|-------------|----------------------------------------------------------------------------------|-----------------------|
| `exception` | Stops the request: the report page in debug mode, a normal 500 otherwise.        | `local`, `testing`    |
| `log`       | Writes a warning with all the details to your log; the request goes on.          | every other `APP_ENV` |
| `report`    | Sends the exception to your error tracker (Sentry, Flare...); the request goes on. | -                   |

Tip: if `exception` gets in your way while you work, use `log`. The badge still
turns red and shows everything.

A `QueryBudgetViolated` event is fired in every case:

```php
Event::listen(function (\QueryBudgetGuard\Events\QueryBudgetViolated $event) {
    Metrics::increment('query_budget.violations', tags: ['route' => $event->request->route()?->uri()]);
});
```

---

## Use it in tests

This is where the package pays for itself: CI fails the moment someone adds an
N+1 query or forgets an index.

### PHPUnit

Add the trait to your base `TestCase`:

```php
use QueryBudgetGuard\Testing\InteractsWithQueryBudget;

abstract class TestCase extends BaseTestCase
{
    use InteractsWithQueryBudget;
}
```

```php
public function test_the_posts_page_is_efficient(): void
{
    Post::factory()->count(5)->hasComments(3)->create();

    $this->assertNoNPlusOneQueries(fn () => $this->get('/posts')->assertOk());
}
```

`assertWithinQueryBudget()`, `expectQueryBudget()` and Pest's
`toStayWithinQueryBudget()` follow **the same rules as the middleware**: a limit
you leave out comes from `config/query-budget.php`, and `false` switches that
check off. So a test gives the same verdict as the route it covers:

```php
// Checks max 10 *and* the config's duplicate, N+1, slow and table-scan limits,
// just like ->middleware('query.budget:10') would.
$this->assertWithinQueryBudget(fn () => $this->get('/posts'), max: 10);

// Same, but without the duplicate check.
$this->assertWithinQueryBudget(fn () => $this->get('/posts'), max: 10, duplicates: false);
```

The single-purpose helpers (`assertMaxQueries()`, `assertNoNPlusOneQueries()`...)
check only their one thing.

| Assertion                                                  | Passes when                                   |
|------------------------------------------------------------|-----------------------------------------------|
| `assertWithinQueryBudget($cb, max:, duplicates:, nPlusOne:, slowMs:, tableScans:)` | every limit holds (left out: config default; `false`: off) |
| `assertWithinBudget(Budget $budget, $cb)`                  | the `Budget` object holds                     |
| `assertQueryCount(3, $cb)`                                 | exactly 3 queries ran                         |
| `assertMaxQueries(5, $cb)`                                 | 5 or fewer queries ran                        |
| `assertNoDuplicateQueries($cb)`                            | no identical query ran twice                  |
| `assertNoNPlusOneQueries($cb, threshold: 2)`               | no query was repeated per row                 |
| `assertNoSlowQueries($cb, thresholdMs: 100)`               | no query took 100 ms or more                  |
| `assertNoTableScans($cb)`                                  | no filtered query read a whole table          |
| `expectQueryBudget(max: 10, ...)`                          | the rest of the test stays within budget      |
| `measureQueries($cb)`                                      | always; returns the report to inspect         |

Every assertion returns a `QueryReport`:

```php
$report = $this->assertMaxQueries(5, fn () => $this->get('/posts'));

$report->count();            // 4
$report->duplicates();       // groups of identical queries
$report->nPlusOne(2);        // groups that look like N+1
$report->slowQueries(100);   // groups that took 100 ms or more
$report->totalTimeMs();      // time spent in the database
```

### Pest

The expectations are registered automatically when Pest is installed:

```php
it('lists posts efficiently', function () {
    Post::factory()->count(5)->hasComments(3)->create();

    expect(fn () => $this->get('/posts')->assertOk())
        ->toStayWithinQueryBudget(max: 3)
        ->toHaveNoNPlusOneQueries()
        ->toHaveNoTableScans();
});
```

| Expectation                                         | Passes when                          |
|-----------------------------------------------------|--------------------------------------|
| `toStayWithinQueryBudget(max:, duplicates:, nPlusOne:, slowMs:, tableScans:)` | every limit holds (left out: config default; `false`: off) |
| `toStayWithinBudget(Budget $budget)`                | the `Budget` object holds            |
| `toExecuteQueries(3)`                               | exactly 3 queries ran                |
| `toExecuteAtMostQueries(5)`                         | 5 or fewer queries ran               |
| `toHaveNoDuplicateQueries()`                        | no identical query ran twice         |
| `toHaveNoNPlusOneQueries(threshold: 2)`             | no query was repeated per row        |
| `toHaveNoSlowQueries(thresholdMs: 100)`             | no query took 100 ms or more         |
| `toHaveNoTableScans()`                              | no filtered query read a whole table |

All of them support `->not`. Each expectation runs the callback again, so chain
them only when that's safe (a GET request, a read).

> **Why is the N+1 threshold 2 in tests?** Test databases are small. If a
> query repeats for two rows, it will repeat for two thousand in production.

> **Table scans in tests:** SQLite (the usual test database) gives no row
> estimates, so any filtered query on a column without an index is flagged.
> That's what you want: it's the index you'll need in production.

---

## Use it anywhere in code

```php
use QueryBudgetGuard\Budget;
use QueryBudgetGuard\Facades\QueryBudget;
use Illuminate\Support\Facades\DB;

// Measure without failing
$report = QueryBudget::measure(fn () => $exporter->run());
$report = DB::measureQueries(fn () => $exporter->run());     // same, as a DB macro

// Enforce a budget (throws QueryBudgetExceededException) and get the result back
$posts = QueryBudget::enforce(
    Budget::make()->maxQueries(3)->maxDuplicates(0)->detectNPlusOne(2)->slowQueries(50)->detectTableScans(),
    fn () => Post::with('comments')->get(),
);

$posts = DB::withQueryBudget(['max_queries' => 3], fn () => Post::all());
```

Handy for jobs and commands that should stay cheap.

---

## Seeing the values in queries

When the same query runs 20 times with different values, you want to see
which values. That's controlled by one setting:

```dotenv
QUERY_BUDGET_REDACT_BINDINGS=false   # show values (default for local and testing)
QUERY_BUDGET_REDACT_BINDINGS=true    # hide values (default everywhere else)
```

| Shown (`false`)                                            | Hidden (`true`)                                               |
|------------------------------------------------------------|---------------------------------------------------------------|
| `values: (1), (2), (3) +17 more`                           | `20 different values (hidden; set QUERY_BUDGET_REDACT_BINDINGS=false to show them)` |
| `where email = 'ada@example.com'` (from `whereRaw`)        | `where email = ?`                                             |

When values are hidden, **both** kinds are removed: bound values (`?`) keep
only a hash, and values written straight into the SQL (`whereRaw`,
`whereIntegerInRaw`, string interpolation, comments) are replaced by `?`, so
only the query's shape is kept. Hashes of the original SQL and values are kept,
which is all duplicate and N+1 detection need.

This applies everywhere: exception messages, logs and the UI. Shown values are
shortened to 60 characters and binary data is never printed.

One known gap: in MySQL's default mode `"double quotes"` can be a string, but
the package treats them as identifiers (as Laravel does), so a value written
inside double quotes in raw SQL is not removed. Use bindings or single quotes.

---

## Configuration

Everything lives in `config/query-budget.php`:

| Key                              | Default                          | Meaning                                                        |
|----------------------------------|----------------------------------|----------------------------------------------------------------|
| `enabled`                        | `true` for `local`/`testing` only | Turns the middleware on or off (test helpers always work).   |
| `defaults.max_queries`           | `50`                             | Queries allowed per request.                                   |
| `defaults.max_duplicates`        | `0`                              | Identical repeated queries allowed.                            |
| `defaults.n_plus_one_threshold`  | `5`                              | Repeats from one line (different values) that count as N+1.   |
| `defaults.slow_query_ms`         | `100`                            | A single query this slow or slower is flagged.                 |
| `defaults.table_scans`           | `true`                           | EXPLAIN filtered SELECTs to find missing indexes.              |
| `table_scan_min_rows`            | `100`                            | MySQL/PostgreSQL only flag scans expected to read this many rows. |
| `action`                         | `exception` for `local`/`testing`, else `log` | `exception`, `log` or `report`.                   |
| `log_channel`                    | default channel                  | Where `log` writes.                                            |
| `ui.enabled`                     | `local`/`testing` + `APP_DEBUG`  | The badge and report page (never in production).               |
| `ui.position`                    | `bottom-right`                   | Or `bottom-left`.                                              |
| `except`                         | telescope, horizon, pulse...     | Paths the middleware skips.                                    |
| `ignore`                         | telescope/pulse tables           | SQL never counted (`*` wildcards, case-insensitive).           |
| `connections`                    | all                              | Only count these connections.                                  |
| `redact_bindings`                | `false` for `local`/`testing`, else `true` | Hide the values used in queries.                     |
| `track_origin`                   | `true`                           | Find the file:line that ran each query.                        |
| `max_recorded_queries`           | `1000`                           | Queries kept for the "all queries" list. Detection still sees every query. |
| `expose_headers`                 | `false`                          | `X-Query-Budget-*` headers (never in production).              |

Any limit can be `null` to switch it off; in `.env` that is, for example,
`QUERY_BUDGET_MAX_QUERIES=null`. Environment variables:
`QUERY_BUDGET_ENABLED`, `QUERY_BUDGET_ACTION`, `QUERY_BUDGET_MAX_QUERIES`,
`QUERY_BUDGET_SLOW_MS`, `QUERY_BUDGET_TABLE_SCANS`, `QUERY_BUDGET_REDACT_BINDINGS`,
`QUERY_BUDGET_UI`, `QUERY_BUDGET_UI_POSITION`, `QUERY_BUDGET_LOG_CHANNEL`,
`QUERY_BUDGET_HEADERS`.

To restyle the UI: `php artisan vendor:publish --tag=query-budget-views`.

---

## How detection works

One `DB::listen()` listener is always registered. It returns immediately
unless a recording is active (a watched request or a test helper), so it
costs almost nothing the rest of the time.

Queries are grouped as they arrive, with running totals per group, so
detection covers **every** query, however many run. Memory stays bounded: the
"all queries" list keeps the first `max_recorded_queries` (1,000), and each
group keeps only a few example queries. Only if more than 10 × that many
*different* statements run in one request does grouping stop for the extra
ones; the report then says its analysis is incomplete.

- **Too many queries:** a count.
- **Duplicates:** same connection, SQL and values. A query that ran 3 times
  is 2 duplicates.
- **N+1:** the SQL is reduced to its *shape* (values become `?`, `IN (...)`
  lists collapse) and grouped by the line of *your* code that ran it (vendor
  and framework frames are skipped). One line running the same read query
  (`SELECT`, or `WITH … SELECT`) with enough different values is the N+1
  signature. "Values" means bound values *and* values written into the SQL,
  so `DB::select("… where id = {$id}")` in a loop is caught too, as is
  `Post::find($id)` in a loop, which Laravel's `preventLazyLoading()` doesn't
  catch.
  Pagination loops are not N+1 and are not flagged: for offset pagination
  (`chunk()`, `forPage()`, `lazy()`) the OFFSET is ignored when values are
  compared, so pages that differ only by their offset look identical; keyset
  pagination (`chunkById()`, `eachById()`, `lazyById()`) is recognised by its
  `where id > ? order by id limit ?` shape. A real N+1 *inside* a chunk loop is
  still flagged, and so is a per-item `skip()/take()` that also filters by the
  item. Loops of inserts or updates are not N+1. A query run from a Blade
  view is reported at the compiled view in `storage/framework/views`.
- **Slow queries:** the time Laravel measured for each query. The count is
  exact at the threshold the recording was started with (the budget's, or the
  config default). If you later ask a report for a *higher* threshold with
  `$report->slowQueries($ms)`, it checks the first 1,000 runs of each
  statement.
- **Full table scans:** for read queries with a `WHERE`, the package asks
  the database for its plan (`EXPLAIN`, never `EXPLAIN ANALYZE`) once per
  distinct query and flags tables read in full:
  - MySQL/MariaDB: `type = ALL`, with the planner's estimate of rows read;
  - PostgreSQL: `Seq Scan`, with the table's size from `pg_class` (the plan's
    own row count is what the scan *returns*, not what it reads);
  - SQLite: `SCAN table` (no estimates, so every filtered full scan counts).

  MySQL and PostgreSQL ignore tables under `table_scan_min_rows` (100). It
  talks to PDO directly, so these lookups never show up in your query counts,
  Telescope or Debugbar. Data-modifying `WITH` queries and other databases are
  skipped.

---

## Production

This is a development and CI tool, and that's how it's configured out of the
box: on only for `APP_ENV=local` and `testing`. Staging, production, `qa` or
any other environment gets the safe defaults: middleware off, `log` instead of
exceptions, values hidden, no UI.

If you want production *monitoring* anyway, opt in:

```dotenv
QUERY_BUDGET_ENABLED=true
QUERY_BUDGET_ACTION=log          # already the production default
QUERY_BUDGET_TABLE_SCANS=false   # skip the extra EXPLAIN queries
```

What is **guaranteed** in production, whatever the config says: the UI (badge
and report page) and the `X-Query-Budget-*` headers are never sent.

What are **defaults** you can override: the `log` action and hidden values.
If you set `QUERY_BUDGET_ACTION=exception` or
`QUERY_BUDGET_REDACT_BINDINGS=false` in production, the package does what you
asked: requests over budget fail with a 500, and values appear in logs. Don't.

Each watched request pays for the recording, and for a backtrace per query if
`track_origin` is on, so start with a few routes rather than the whole app.

---

## Security

- **Off outside `local`/`testing`** unless enabled, and then log-only.
- **Values hidden outside `local`/`testing`.** Bound values keep only a hash,
  and values written into the SQL itself are replaced by `?`, so emails, ids,
  tokens or passwords in `WHERE` clauses don't reach logs or error reports.
  (Exception: values inside `"double quotes"` in raw MySQL SQL; see
  [Seeing the values](#seeing-the-values-in-queries).)
- **The UI can't leak:** it is never rendered in production, on JSON
  responses, or with `APP_DEBUG=false`. All SQL and values are HTML-escaped,
  including the highlighted SQL (escaped first, then coloured).
- **No user input in logs:** messages name the route pattern (`posts/{post}`),
  not the raw URL; file paths are relative to your project.
- **EXPLAIN is safe:** only single `SELECT` statements are explained, never
  with `ANALYZE` (nothing is executed), inside a savepoint on PostgreSQL
  transactions, and any error is ignored.
- **Bounded work:** memory is bounded per request, very long SQL skips the
  regex work, and ignore rules use wildcards rather than regexes.
- **Octane and queues:** recordings stop in a `finally` block, and under
  Octane every request starts with a clean recorder, so a request that died
  half-way (timeout, fatal error) can't leak into the next one. This assumes
  one request at a time per worker, which is how Octane runs (Swoole and
  RoadRunner). A custom server that runs several requests at once in one
  process (e.g. Swoole coroutines) would share the recorder; don't use the
  middleware there.
- No network calls, no stored files, no routes added.

Found a vulnerability? See [SECURITY.md](SECURITY.md).

---

## How it compares

| | This package | [phpunit-query-count-assertions](https://github.com/mattiasgeniar/phpunit-query-count-assertions) | [laravel-query-detector](https://github.com/beyondcode/laravel-query-detector) | Debugbar / Telescope |
|---|:---:|:---:|:---:|:---:|
| Test assertions (PHPUnit) | ✓ | ✓ | – | – |
| Pest expectations | ✓ | – | – | – |
| Route middleware with budgets | ✓ | – | – | – |
| N+1 without lazy-loading hooks | ✓ | – | – | – |
| Duplicate queries | ✓ | ✓ | – | shown, not enforced |
| Full table scans (missing indexes) | ✓ | ✓ | – | – |
| Slow queries | ✓ | – | – | shown, not enforced |
| In-browser UI | badge + report | – | alert | full UI |
| Fails CI | ✓ | ✓ | – | – |

Use Debugbar or Telescope to *explore* queries; use this to *enforce* limits
and get told exactly what to fix.

---

## Testing this package

```bash
composer install

composer test            # Pest test suite
composer test:coverage   # with coverage (needs Xdebug or PCOV), fails under 90%
composer analyse         # PHPStan / Larastan at level max
composer format          # fix code style with Pint
composer check           # style + static analysis + tests, like CI
composer preview         # render the UI to build/ui-preview/*.html
```

```bash
vendor/bin/pest tests/Feature/MiddlewareTest.php   # one file
vendor/bin/pest --filter="N+1"                     # by name
```

GitHub Actions runs the suite on PHP 8.2 to 8.5 against Laravel 11, 12 and 13,
with the lowest and the latest dependency versions.

Table-scan detection runs end to end against SQLite in the main suite. A
separate CI job starts MySQL 8.4 and PostgreSQL 17 and runs
`tests/Integration` against both (the tests are skipped locally unless you
point them at a server, see the file header):

```bash
QB_LIVE_DB=pgsql DB_PASSWORD=secret vendor/bin/pest --group=live-db
```

### Try it in your own app before publishing

```json
// your-app/composer.json
"repositories": [{ "type": "path", "url": "../QueryBudgetGuard" }]
```

```bash
composer require querybudget/laravel-query-budget-guard:@dev --dev
```

Add the middleware globally (see above), open a page that lists models with a
relationship, remove its `->with()` call, and reload. The badge turns red;
click it.

---

## Contributing

Pull requests are welcome. Please run `composer check` before opening one and
add a test for any behaviour change. See [CHANGELOG.md](CHANGELOG.md).

## License

MIT. See [LICENSE.md](LICENSE.md).
