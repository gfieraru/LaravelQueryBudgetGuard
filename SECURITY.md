# Security Policy

## Supported versions

Security fixes are released for the latest minor version.

## Reporting a vulnerability

Please **do not** open a public issue for security problems.

Use GitHub's private vulnerability reporting instead: open the repository's
**Security** tab and click **Report a vulnerability**. Include:

- what the problem is and what an attacker could do with it,
- the steps or code needed to reproduce it,
- the package, PHP and Laravel versions you tested.

You will get a reply within 7 days. Once a fix is released, the report is
published with credit to you, unless you prefer to stay anonymous.

## Design notes

This package records SQL to analyse it. Its defaults are chosen to keep
that data out of logs and responses:

- everything is on only for `APP_ENV=local` and `testing`; any other
  environment (staging, production, ...) gets the middleware off, the `log`
  action, hidden values and no UI unless you opt in;
- with `redact_bindings` on (the default outside local/testing), bound values
  keep only a hash and values written into the SQL text (`whereRaw`,
  interpolation, comments) are replaced by `?`. Known gap: values inside
  `"double quotes"` in raw MySQL SQL are treated as identifiers and kept.
  Set `QUERY_BUDGET_REDACT_BINDINGS=true` locally if your local data is
  sensitive;
- response headers are opt-in and never sent in production;
- messages use route patterns and project-relative paths, not raw URLs or
  absolute paths;
- memory per request is bounded: a capped query list and a capped number of
  groups (`max_recorded_queries`);
- under Octane the recorder is reset at the start of every request;
- the developer UI (badge and report page) needs `APP_DEBUG=true`, is never
  rendered in production or on JSON responses, and HTML-escapes all SQL and
  values;
- the `log` action and hidden values are defaults, not locks: if you set
  `QUERY_BUDGET_ACTION=exception` or `QUERY_BUDGET_REDACT_BINDINGS=false` in
  production, the package honours it;
- table-scan detection only runs plain `EXPLAIN` (never `ANALYZE`) on single
  read statements (`SELECT`, or `WITH … SELECT` without INSERT/UPDATE/DELETE),
  plus one `pg_class` lookup on PostgreSQL, inside a savepoint on PostgreSQL
  transactions.

If you change these defaults, review where your logs and error reports go.
