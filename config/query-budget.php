<?php

declare(strict_types=1);

// The package is built for local development and CI. Every default below is
// "on" only for these environments; staging, production and anything else
// stay off (or quiet) unless you opt in with the env variables.
$devEnvironment = in_array(env('APP_ENV', 'production'), ['local', 'testing'], true);

return [

    /*
    |--------------------------------------------------------------------------
    | Enable the middleware
    |--------------------------------------------------------------------------
    |
    | Turns the `query.budget` middleware on or off. On for APP_ENV=local and
    | testing, off everywhere else (staging, production...) unless you set
    | QUERY_BUDGET_ENABLED=true. The testing helpers always work, whatever
    | this value is.
    |
    */

    'enabled' => (bool) env('QUERY_BUDGET_ENABLED', $devEnvironment),

    /*
    |--------------------------------------------------------------------------
    | Default budget
    |--------------------------------------------------------------------------
    |
    | Used when the middleware is attached without arguments, and as the
    | fallback for any argument you leave out, in the middleware and in the
    | test helpers alike. Set a value to null to turn that check off; in .env
    | that is QUERY_BUDGET_MAX_QUERIES=null.
    |
    | max_queries:           most queries a single request may run.
    | max_duplicates:        how many times an identical query (same SQL and
    |                        same bindings) may be repeated.
    | n_plus_one_threshold:  how many times the same query shape, from the same
    |                        line of your code, with different bindings, counts
    |                        as N+1 loading. Must be at least 2.
    | slow_query_ms:         any single query taking this long or longer is
    |                        flagged as slow.
    | table_scans:           run EXPLAIN on SELECT queries that have a WHERE
    |                        clause and flag those that read a whole table
    |                        because no index could be used (MySQL, MariaDB,
    |                        PostgreSQL, SQLite). Costs one EXPLAIN per
    |                        distinct query per request.
    |
    */

    'defaults' => [
        'max_queries' => env('QUERY_BUDGET_MAX_QUERIES', 50),
        'max_duplicates' => 0,
        'n_plus_one_threshold' => 5,
        'slow_query_ms' => env('QUERY_BUDGET_SLOW_MS', 100),
        'table_scans' => env('QUERY_BUDGET_TABLE_SCANS', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Table scan sensitivity
    |--------------------------------------------------------------------------
    |
    | MySQL and PostgreSQL only flag a full scan when the planner expects to
    | read at least this many rows, so tiny tables (where a scan is the fastest
    | plan) do not raise false alarms. SQLite reports no estimates, so every
    | full scan of a filtered query is flagged there.
    |
    */

    'table_scan_min_rows' => 100,

    /*
    |--------------------------------------------------------------------------
    | Developer UI
    |--------------------------------------------------------------------------
    |
    | enabled:  show a floating "query budget" badge on HTML pages that use the
    |           middleware, which opens a full report; and show a report page
    |           instead of Laravel's error page when a budget is exceeded.
    |           On for APP_ENV=local/testing with APP_DEBUG=true. Even when
    |           switched on here, it needs APP_DEBUG=true and is never shown in
    |           production, whatever
    |           this value is, and never added to JSON/AJAX responses.
    | position: bottom-right or bottom-left.
    | max_queries_listed: how many queries the "All queries" list shows.
    |
    */

    'ui' => [
        'enabled' => (bool) env('QUERY_BUDGET_UI', $devEnvironment && env('APP_DEBUG', false)),
        'position' => env('QUERY_BUDGET_UI_POSITION', 'bottom-right'),
        'max_queries_listed' => 200,
    ],

    /*
    |--------------------------------------------------------------------------
    | What to do when a budget is exceeded
    |--------------------------------------------------------------------------
    |
    | "exception": throw QueryBudgetExceededException (fails the request/test).
    | "log":       write a warning to the log channel below and carry on.
    | "report":    send the exception to your exception handler (Sentry, Flare,
    |              Bugsnag, ...) and carry on.
    |
    | Default: "exception" for APP_ENV=local/testing, "log" everywhere else,
    | so a staging or production server never shows users an error for this.
    | A QueryBudgetViolated event is dispatched in every case.
    |
    */

    'action' => env('QUERY_BUDGET_ACTION', $devEnvironment ? 'exception' : 'log'),

    'log_channel' => env('QUERY_BUDGET_LOG_CHANNEL'),

    /*
    |--------------------------------------------------------------------------
    | Paths to skip
    |--------------------------------------------------------------------------
    |
    | Request paths the middleware never checks. Wildcards are allowed, the
    | same way as `$request->is()`.
    |
    */

    'except' => [
        'telescope*',
        'horizon*',
        'pulse*',
        '_debugbar*',
    ],

    /*
    |--------------------------------------------------------------------------
    | Queries to ignore
    |--------------------------------------------------------------------------
    |
    | SQL that is never counted. Matching is case-insensitive and supports "*"
    | wildcards (Str::is). Plain wildcards are used instead of regular
    | expressions so a bad pattern can never hang a request.
    |
    */

    'ignore' => [
        '*telescope_entries*',
        '*telescope_monitoring*',
        '*pulse_*',
    ],

    /*
    |--------------------------------------------------------------------------
    | Connections
    |--------------------------------------------------------------------------
    |
    | Only count queries on these connection names. Leave empty for all.
    |
    */

    'connections' => [],

    /*
    |--------------------------------------------------------------------------
    | Privacy and safety
    |--------------------------------------------------------------------------
    |
    | redact_bindings:      hide the values used in queries (emails, ids,
    |                       tokens, ...). When true only a hash is kept, which
    |                       is enough to find duplicates; messages then say
    |                       "20 different values" instead of listing them.
    |                       When false, the values are shown in messages, logs
    |                       and the UI so you can tell the queries apart.
    |                       Default: shown for APP_ENV=local/testing, hidden
    |                       everywhere else. With redaction on, values written
    |                       straight into the SQL (whereRaw, interpolation)
    |                       are replaced by ? as well.
    | track_origin:         find the file and line in your code that ran each
    |                       query. N+1 detection is more precise with it on.
    | max_recorded_queries: hard cap on queries kept in memory per recording,
    |                       so a runaway request cannot exhaust memory. Queries
    |                       past the cap are still counted.
    | max_sql_length:       SQL longer than this is shortened in messages.
    | expose_headers:       add X-Query-Budget-* headers to responses. Never
    |                       sent in production, whatever this value is.
    |
    */

    'redact_bindings' => (bool) env('QUERY_BUDGET_REDACT_BINDINGS', ! $devEnvironment),

    'track_origin' => true,

    'max_recorded_queries' => 1000,

    'max_sql_length' => 500,

    'expose_headers' => (bool) env('QUERY_BUDGET_HEADERS', false),

];
