# Row abilities in list responses

**Status:** Approved 2026-12-14 (proposed from a comparison with other frameworks of 2026-12-11; not built)

**Date:** 2026-12-14

## Problem

A list says which rows exist, not which of them the caller may change. The write ACL is applied only when the write is attempted (`CrudService::aclFiltered()` with the `update` or `delete` permission), so a client shows an action on every row and learns about the refusal from the answer. A client with multiple selection (see the bulk operations spec) has the same problem on a larger scale: it cannot tell which selected rows would be refused.

## Decision

- **Opt-in.** `ListRequestData` gets an `abilities` option (a list of operation names, validated against `update`, `delete`). Without it the list does exactly what it does today: no extra query, no extra key. The response cache (`CrudResponseCache::buildKey()`) already keys a read on its input and on the caller (user, roles, token), so the option, being request input, never shares an answer between callers. Open point for the plan: whether a change of the `update` or `delete` ACL invalidates a cached list through the dependencies the cache already resolves for the read ACL; if it does not, the dependency set of a list that asks for abilities adds the permission's ACL.
- **One query per operation, on the keys of the page.** After the page is read, for each requested operation the service runs `model->newQuery()->whereKey($pageKeys)` through `aclFiltered()` with that operation's permission and returns the keys that survive. Two queries at most per page, bounded by the page size, never one per row.
- **Skipped when the answer is known.** No query when the caller lacks the table permission for the operation (every row is `false`), when the model refuses the operation through `RestrictsCrudWrites::deniedCrudWrites()` (every row is `false`), or when the ACL of the operation has no row-level filter at all (every row is `true`).
- **Shape.** Each row of the list carries `abilities: {update: bool, delete: bool}` for the requested operations only; the meta names the operations that were evaluated. A row whose operation was not requested has no key for it, so absence never reads as `false`.
- **Indicative, not a promise.** The value answers the permission and the row ACL, the two rules the write applies first. It does not claim that the write will succeed: a lock held by someone else, a pending approval, a stale `lock_version` or a domain rule can still refuse it. The documentation says so in the same words.
- **Locks and approvals are a second step, and not in this spec's v1.** Reading the lease and the pending modifications of a page in two batched queries would make the flag stronger; it is added only if the UI shows that the permission-only answer hides too many refusals. A per-row call of `wouldRequireApproval()` is not allowed: it reintroduces one query per row.
- **Facets and aggregates** ignore the option: they describe a set, not rows.

## Performance

Measured nowhere yet; the estimate from the code is two queries by primary key per page when the option is on and the ACL has a row filter, none when the option is off or the answer is known. The cost of a query is the cost of the operation's ACL predicate over one page of keys. Implementation starts with an A/B on a list of an entity with a row ACL (the repository's benchmark protocol), before and after, with the query counts; the option stays opt-in whatever the result.

## Tests

The option off adds no query and no key; on, a page with mixed ACL returns the right flag per row for each operation; a caller without the table permission gets `false` everywhere with no row query; a model that denies `delete` answers `false` for it; an operation that was not requested has no key; two callers with different ACL get different answers and do not share a cached response; a change of the operation's ACL is reflected by the next list (cache dependency); the query count of a page is at most two beyond the list's own, whatever the page size.

## Documentation

When built: the CRUD reference of Core (`CRUD_SYSTEM.md`) for the option and the shape, and `docs/rag/MODULE.md`.
