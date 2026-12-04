# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

## [Unreleased]

### Added

- `query.budget` middleware with positional (`query.budget:20`) and named
  (`max=20,duplicates=off,n_plus_one=3,slow=50,scans=on`) options,
  `EnforceQueryBudget::using()` and the `Route::queryBudget()` macro.
- Detection of too many queries, duplicate queries, N+1 loading (with the
  originating file and line), slow queries and full table scans (EXPLAIN on
  MySQL, MariaDB, PostgreSQL and SQLite).
- Developer UI: a floating badge on HTML pages that opens a full report, and a
  report page instead of the error page in debug mode. Never shown in production.
- Query values in messages, logs and the UI when `redact_bindings` is off
  (the default outside production); a "N different values" count when hidden.
- `exception`, `log` and `report` actions, plus the `QueryBudgetViolated` event.
- `QueryBudget` facade, `DB::measureQueries()` and `DB::withQueryBudget()` macros.
- PHPUnit trait `InteractsWithQueryBudget` and Pest expectations, including
  `assertNoSlowQueries()`, `assertNoTableScans()`, `toHaveNoSlowQueries()` and
  `toHaveNoTableScans()`.
- `composer preview` to render the UI to static HTML files.

### Changed (from review, before the first release)

- Test helpers (`assertWithinQueryBudget()`, `expectQueryBudget()`,
  `toStayWithinQueryBudget()`) now take config defaults for limits you leave
  out, like the middleware; pass `false` to switch one check off.
- With redaction on, values written into the SQL text are replaced by `?` too,
  not only bound values.
- Detection groups queries as they arrive, so duplicates and N+1 are found
  past `max_recorded_queries`; that setting now only limits the query list.
- Defaults are keyed to `APP_ENV=local`/`testing`: other environments
  (staging included) get the middleware off, `log`, hidden values and no UI.
- `QUERY_BUDGET_MAX_QUERIES=null` (and `QUERY_BUDGET_SLOW_MS=null`) now
  switch the check off instead of becoming 0.
- Pagination loops (`chunk()`, `chunkById()`, `eachById()`, `lazyById()`) and
  insert/update loops are no longer reported as N+1.
- Under Octane the recorder is reset when each request starts.
- The badge, like the report page, needs APP_DEBUG=true even when the UI is
  switched on in config.
- Array values are compared by content and shown as `[1, 2, 3]`.
- Slow-query counts are exact at the recording threshold, past 1,000 runs.
- N+1 compares values written into the SQL as well as bound values, and
  ignores OFFSET, so `forPage()` loops are not flagged but a per-item
  `skip()/take()` or an interpolated query in a loop is.
- `WITH ... SELECT` queries are checked for N+1 and table scans.
- PostgreSQL table scans are sized from `pg_class`. Previously the plan's
  returned-row estimate was used, so a scan of a large table for one row was
  never flagged.
- CI job running table-scan detection against live MySQL and PostgreSQL.
- Requires Laravel 12 or 13. Laravel 11 is end of life and every 11.x release
  has open security advisories, so current Composer refuses to install it
  (the code itself still passed the full suite on Laravel 11.57.2).
