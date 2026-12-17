# CRUD write routes take many records

**Status:** Proposed 2026-12-17; replaces phase 2 of `2026-12-14-bulk-operations-with-per-record-outcome-design.md` (phase 1, the Filament bulk actions, stands).

**Date:** 2026-12-17

## Problem

The CRUD write routes name one record: `ModifyRequest` requires one primary key and `CrudBulkModifyPagingTest` pins that a list of keys is refused. Phase 2 of the 2026-12-14 spec answered with a second vocabulary, `POST /crud/bulk/{module}/{entity}` with `{operation, ids, changes}`. That is a parallel API for what the routes already do, and a client has to learn two contracts for the same verb.

## Decision

The existing write routes accept many records. There is no `bulk` route, no `operation` field and no `changes` envelope: the body of a record is the body it already is.

### Two forms, told apart by the shape of the body

- **A list of records** (the body is a JSON array): each element is exactly the body of a single request for that route, so each record carries its own key and its own fields.
  `[{"id": 3, "name": "A"}, {"id": 7, "status": "draft"}]`
- **One patch on many keys** (the body is an object whose key is a list): the key field holds several keys and the remaining fields are the patch applied to each.
  `{"id": [3, 7, 9], "status": "archived"}`

An object whose key is a scalar, and an empty array (what a client with no field to send writes for an empty body), are the single request of today and answer as today. Nothing existing changes.

Rules, each a `422` with nothing written:

- an array of scalars (`[3, 7, 9]`: keys go in the object form) or an array holding a non-object;
- the same key twice, in either form (two patches on one record would depend on their order);
- more records than `core.crud.bulk_max_ids` (default 200);
- the object form on `insert` (a list of keys names nothing to create: use the array form);
- the object form on an entity with a composite key (its key is not one field a list can fill): such an entity takes the array form, where each record names every key column.

### Routes

Every write route that names records takes both forms: `insert` (array form only), `update`, `delete`, and the domain actions that share `ModifyRequest` (`activate`, `inactivate`, `lock`, `unlock`). They keep the surfaces they have: `insert`, `update` and `delete` on `/app` and `/api/v1`, the domain actions on `/app` only. `approve`, `disapprove`, `withdraw` and `revert` already name the requests they act on and are out of scope. `delete` also answers to `POST` today, and a list of records goes through it, because a `DELETE` body is fragile in clients and proxies.

### Execution

The request is split before validation: each record becomes a single-record request, the one `BulkRequestData::forRecord()` already builds, and goes through the existing single write of `CrudService`. So permission, row ACL, lock, approval capture and the model's own rules are the single-record ones, and each record runs in its own transaction. A refusal or a fault on one record never stops the others. There is no all-or-nothing mode.

Table permission and `RestrictsCrudWrites` are checked once for the whole request (a `403` for all). In the object form the patch is refused as a whole, with one `422` and nothing written, only when no key accepts it; a rule that reads the record (a `unique` rule excludes the record from its own check, a value rule reads the type of the record) is evaluated per key and refuses only that key, so the answer does not depend on the order of the keys.

`ModifyRequest` never sees a list: the modify routes keep the invariant `CrudBulkModifyPagingTest` pins, that every write iterates the matches of one whole primary key, because each record is written alone. That test changes from "a list is refused" to "a list is accepted and each key is written by its own single write".

### Answer

A single request answers as it does today. A request with several records answers `200` with one outcome per record, in the order received:

`[{index, id, status, error?}]`, `status` being `applied | captured | refused | not_found`.

`index` is the position in the request and `id` the record's key, which for an `insert` is the key it was given on creation (`null` when nothing was created). `captured` is the single request's `202` for that record, as for the single write.

### What goes

`POST /crud/bulk/{module}/{entity}`, its route names (`core.crud.bulk`, `core.api.bulk`), `BulkRequest` and the `operation` and `changes` fields. `BulkOutcome`, `BulkOutcomeStatus`, `BulkRefusal`, the per-record loop of `CrudService::bulk()` and the Filament bulk actions are kept; the loop is what the existing routes now call.

## Tests

- Both forms on `update`, `delete`, `activate`, `inactivate`, `lock`, `unlock`, and the array form on `insert`: one outcome per record, in order, writing only the allowed.
- A mixed batch (allowed, captured, forbidden, missing key, failing a rule) leaves the rest applied.
- Each `422` of the rules above, the cap, and the `403` for all.
- The object form: an invalid patch is one `422`; a `unique` field on a patch over several keys refuses all but at most one, each with its reason.
- A single request answers byte for byte as before.
- `CrudBulkModifyPagingTest` rewritten as above.
- Both surfaces (`/app`, `/api/v1`) for `insert`, `update`, `delete`, and the `expose_api` switch.
