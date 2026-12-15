# Slow query log

**Status:** Approved 2026-12-14 (proposed from a comparison with other frameworks of 2026-12-11; not built)

**Date:** 2026-12-14

## Problem

Nothing in the application reports a query that is slow in production: the only timing tools are the benchmark runner. A report of "the list is slow" has no per-request evidence.

## Decision

- Core registers a listener on the database connection's query events when `core.slow_query_log.enabled` is true. A query slower than `core.slow_query_log.threshold_ms` (default 500) is logged to the `slow_queries` log channel with: the connection, the elapsed milliseconds, the SQL with placeholders, the route name or command, and the model that issued it when known.
- **A fingerprint on every entry.** The SQL is kept as the connection reports it, and the entry also carries `fingerprint`, a short hash of the query shape: whitespace collapsed, case folded, `in (?, ?, ?)` lists reduced to `in (?)`, quoted strings and bare numbers replaced by `?`. The same query with other values or a different number of ids gets the same fingerprint, so repeated slow queries group in any log reader without a counter, a table or a dashboard.
- **No bindings, ever.** Bindings carry personal data and secrets. The SQL keeps its `?` placeholders; the binding count is logged instead.
- The listener does no work when disabled, and costs one comparison per query when enabled. It never throws: a failing log write is swallowed and reported once per process.
- Configuration is in `Modules/Core/config/config.php` (key `core`) with `.env` variables documented in the Core README; the log channel is a daily file by default.
- Not a replacement for an APM. No storage in the database, no dashboard, no sampling in v1.

## Tests

A query over the threshold is logged without its bindings; two runs of one query shape (other values, a longer `in` list) share a fingerprint and another shape does not; one under it is not; disabled means no listener; a failing channel does not break the request; the route name is present for an HTTP request and the command for a console one.
