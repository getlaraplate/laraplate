# Bulk operations with the outcome of each record

**Status:** Approved 2026-12-14 (proposed from a comparison with other frameworks of 2026-12-11; not built). Phase 2 (the `POST /crud/bulk` route) superseded on 2026-12-17 by `2026-12-17-crud-write-routes-take-many-records-design.md`: the existing write routes take many records. Phase 1 stands.

**Date:** 2026-12-14

## Problem

The CRUD write routes take one primary key (`ModifyRequest` requires an integer id) and a test pins that lists are refused. A client that acts on many rows loops over requests and builds its own report of what happened.

## Decision

- **Phase 1, Filament:** table bulk actions for the verbs that exist (`approve`, `lock`, `inactivate`, `restore`, `publish`/`unpublish` where permitted) run each record through the same authorization and approval path as the single action, and end with a notification that lists successes, captured-for-approval and refusals with the reason per record.
- **Phase 2, API:** `POST /crud/bulk/{module}/{entity}` (served under `/app` and `/api/v1` like every CRUD verb, registered in `Modules/Core/routes/crud.php`) with `{operation, ids: [...], changes?}`, `operation` being one of `update` (needs `changes`), `activate`, `inactivate`, `delete`. Each id runs as its own unit with its own transaction, permission check and approval capture; the answer is `207`-style data: `[{id, status: applied|captured|refused|not_found, error?}]`. A refused or failing record never aborts the others. A cap on ids per request (config, default 200) answers `422` beyond it.
- No all-or-nothing mode in v1: an atomic bulk is a different contract (one failure rolls everything back) and is added only on request.
- The per-record outcome reuses the capture result of `CrudService` (`capturedResult`) so a bulk edit of live content behaves like the single one (`202` equivalent per record).

## Tests

Mixed batch (allowed, captured, forbidden, missing id) returns one outcome per id and writes only the allowed; a failure in one id leaves the rest applied; the cap refuses an oversized request; Filament bulk action notification lists the three kinds.
