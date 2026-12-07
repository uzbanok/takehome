# Feature: soap-create-order-idempotency

## Problem statement

SOAP integrators retry `CreateOrder` when a response is lost (network
timeout, client crash). Today every identical request inserts a new row —
the original `orders-soap-create` spec even guarantees it (AC 6: "Sending
the same `CreateOrder` request twice creates two independent rows"). A
retry storm within a short window therefore creates duplicate orders, and
two truly concurrent identical requests can both insert. The create
operation needs short-window idempotency that is transparent to the SOAP
contract: duplicates within a small TTL must not insert a second row, and
the client must get the exact original response back.

## Confirmed requirements

### Scope

- Idempotency applies to the SOAP `CreateOrder` operation **only**.
  `UpdateOrder` keeps its current semantics (full replacement by `id`,
  naturally idempotent per row) and is not fingerprinted.
- The SOAP contract is unchanged: no new WSDL elements, no client-supplied
  idempotency key/header. Idempotency is derived server-side from the
  payload.

### Fingerprint (payload content hashing)

- The fingerprint is a **SHA-256 hash over the canonicalized
  `CreateOrder` request data** — the decoded request fields as a
  normalized field map (stable key order, normalized values, as the
  handler receives them after schema gate + DTO validation).
- Cosmetic transport differences map to the **same** fingerprint:
  leading/trailing whitespace, XML formatting/indentation, element
  attribute order, and SOAP 1.1 vs 1.2 envelope. Different order content
  (any field value differs) maps to a **different** fingerprint.
- Fingerprinting runs **after validation** (`assertValid`); invalid
  requests fault identically as before and never create state, so a
  duplicate of an invalid request faults the same way again.
- Cache keys are namespaced (e.g. `create_order_idempotency` prefix) +
  fingerprint, so they cannot collide with other cache users.

### Duplicate handling (symfony/cache)

- Backend: **filesystem** cache pool (namespaced `FilesystemAdapter`
  under the app cache dir, same pattern as `app.circuit_breaker.cache` /
  `app.tile_price.cache`). Nothing new to deploy.
- On a **successful** `CreateOrder`, the resulting response (full stored
  order incl. `id` and server-set `create_date`) is written to the pool
  under the fingerprint key.
- A duplicate arriving **within the TTL** is **replayed**: the cached
  original response is returned — same `id`, same stored data — and no
  second row is inserted, no second search-index sync runs.
- After the TTL expires the same payload is treated as a fresh create and
  inserts a new row (documented, intended short-window semantics).
- If the first attempt with a given fingerprint **failed** (SOAP fault, no
  row inserted), nothing is cached: a duplicate within the TTL proceeds as
  a **fresh attempt** (retry semantics).
- Cache backend failure degrades **gracefully** (best-effort idempotency,
  like the existing `OrderSearchIndexer`): the order is processed normally
  without dedup; the failure never affects the response.

### Concurrency (symfony/lock)

- Backend: **filesystem** lock store (`Symfony\Component\Lock\LockFactory`
  with filesystem storage — single-container semantics, nothing new to
  deploy).
- A lock keyed by the fingerprint serializes identical in-flight requests:
  - first request acquires the lock, processes, caches the response on
    success (and releases);
  - a concurrent duplicate **waits** for the lock (blocking acquire with a
    wait timeout), then: cached response exists → replay it; none exists
    (first attempt failed / cache empty) → process fresh.
- The lock wait timeout **reuses the TTL value** (5 s default). If the
  wait times out (first request still in flight), the duplicate gets a
  **`Server` SOAP fault** (retryable: "duplicate request in progress").
- Locks auto-release at request end and are released explicitly on
  completion/failure.

### TTL configuration

- `IDEMPOTENCY_TTL` env-bound parameter, **default 5** (seconds), the
  single knob for this feature: cache entry lifetime **and** lock wait
  timeout.

### Tests

- Functional tests keep using the dedicated test table (never the real
  `orders`); idempotency state lives in the test environment's cache dir.
- Project global rules honored: idiomatic Symfony, attribute-based
  routing (no route changes), DTO with validation, JSON/SOAP conventions
  untouched.

## Out of scope

- Idempotency for `UpdateOrder` or any REST endpoint.
- Client-facing idempotency keys or SOAP headers; any WSDL/contract
  change.
- Redis or other shared backends (filesystem only; multi-host dedup is
  out of scope).
- Replaying **fault** responses (only successful responses are cached).
- Longer-window/business-level dedup (hash-based dedup is scoped to the
  TTL; DB uniqueness is untouched).
- Editing the `orders-soap-create` feature artifacts — this spec notes
  that it supersedes its acceptance criterion 6 (same request twice → two
  rows) for requests within the TTL.
- Schema changes to `orders`; the table stays external-owned.

## Acceptance criteria

1. The **same** `CreateOrder` payload sent twice within the TTL returns
   the **identical** response both times (same `id` and stored data) and
   exactly **one** row is inserted.
2. The same payload sent again **after** the TTL expires inserts a new row
   with a new `id`.
3. Payloads differing in any order field produce different fingerprints
   and insert independent rows.
4. Cosmetic differences only (whitespace, XML formatting/attribute order,
   SOAP 1.1 vs 1.2 envelope) map to the same fingerprint and are replayed.
5. Two concurrent identical requests result in one insert; the second
   request waits, then replays the original response. If the lock wait
   exceeds the TTL, the waiting request fails with a `Server` SOAP fault
   and nothing is inserted by it.
6. A duplicate of a **failed** first attempt (fault, no row) within the TTL
   is processed as a fresh attempt.
7. A cache/lock backend failure does not fail the request: the order is
   created normally (degraded, no dedup).
8. `UpdateOrder` is unchanged: repeated identical updates behave exactly
   as before; no fingerprinting, no replay.
9. TTL resolves from `IDEMPOTENCY_TTL` (default 5 s) and governs both the
   cache entry lifetime and the lock wait timeout.
10. `bin/sf cache:warmup`, `bin/composer lint:check` and `bin/phpunit` pass
    (in Docker).
