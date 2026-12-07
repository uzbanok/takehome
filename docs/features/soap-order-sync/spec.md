# Spec: soap-order-sync

## Problem statement

The SOAP endpoint (`OrderSoapHandler::CreateOrder`/`UpdateOrder`) persists orders to the external `orders` table, but Manticore Search is never told about these writes: the search index is only refreshed by the manual `app:manticore:setup` full re-index, so newly created or updated orders are invisible to `GET /api/orders/search` until someone re-indexes by hand. Additionally, Manticore is a separate service that can be down; the API service must not fail, hang, or slow down noticeably because of it.

## Confirmed requirements

### Sync on SOAP writes

- After a successful DB insert (`CreateOrder`) or update (`UpdateOrder`), the handler pushes the stored row (the row returned by `OrdersRepository`) into the Manticore `orders` table (`MANTICORE_TABLE` env), using the existing `ManticoreClientInterface::replace()` single-row path.
- Sync is inline and best-effort: it happens synchronously within the SOAP call, after the DB write has succeeded.
- Silent best-effort contract: any sync failure (Manticore unreachable, timeout, non-2xx, malformed payload, bulk error) never changes the SOAP response — `CreateOrder`/`UpdateOrder` still return their normal success payload. Failures are logged, nothing is surfaced to the SOAP client.
- The WSDL and SOAP request/response DTOs stay untouched.

### Circuit Breaker (sync path only)

- A Circuit Breaker wraps **only** the new SOAP write-sync call. The search endpoint and `app:manticore:setup` keep their current behavior (fail fast with `ManticoreUnavailable` → 503 / command error).
- State machine: **closed** (sync attempts go through), **open** (sync attempts are skipped immediately without any network call), **half-open** (after the cooldown, exactly one trial sync is allowed).
- Transition rules:
  - A sync failure (any `ManticoreUnavailable` or write error) counts as a consecutive failure; on success the failure counter resets.
  - After 3 consecutive failures the circuit opens.
  - While open, 30 seconds must elapse before the next sync attempt is allowed (half-open trial).
  - A successful trial closes the circuit; a failed trial re-opens it for another full cooldown.
- State is **persistent across requests/processes** (Symfony cache, file-based), so the breaker genuinely protects all workers while Manticore is down.
- Defaults `3` failures / `30` s cooldown are overridable via env vars (`CIRCUIT_BREAKER_FAILURE_THRESHOLD`, `CIRCUIT_BREAKER_COOLDOWN_SECONDS`), wired like the existing `MANTICORE_*` env defaults in `app/.env`.
- With the circuit open, SOAP writes complete as fast as the DB write alone — no added latency, no failed responses.

### Missed updates while Manticore is down

- Updates that cannot be synced are accepted as lost for the index; no pending queue, no replay. Consistency is restored manually by re-running `app:manticore:setup` (full re-index), which is already documented as the ops procedure.

## Out of scope

- No pending/outbox queue, deferred flushing, Symfony Messenger, background workers, or retry scheduling for missed updates.
- No circuit breaker around the search endpoint or `app:manticore:setup` — their observable behavior is unchanged.
- No changes to the SOAP WSDL, request/response DTOs, fault codes, or HTTP status mapping.
- No changes to the `orders` table schema, `OrdersRepository` behavior, or the REST endpoints.
- No metrics, dashboards, or endpoints exposing breaker state.
- No DB/ORM changes; Manticore still never connects to the database (php pushes).
- No auto-start indexing on container boot or deploy hooks; `app:manticore:setup` stays manual.

## Acceptance criteria

1. A SOAP `CreateOrder` or `UpdateOrder` on a running stack makes the written row searchable in Manticore immediately (row pushed via `replace` into the `MANTICORE_TABLE` table) without re-running `app:manticore:setup`.
2. With Manticore down, `CreateOrder`/`UpdateOrder` still return their normal success envelopes (no fault, no delay beyond the first attempt's timeout) — verified by functional tests with an unavailable client.
3. After 3 consecutive sync failures, subsequent SOAP writes skip the Manticore call entirely (no network attempt, no timeout) until the cooldown elapses; state survives across separate requests (persistent cache).
4. After the 30 s cooldown exactly one trial sync is attempted: success closes the circuit and syncing resumes; failure re-opens it for another 30 s. Threshold and cooldown follow the env overrides.
5. Search endpoint and setup command behave exactly as before (search still returns 503 with `ManticoreUnavailable`; setup still indexes fully).
6. `bin/phpunit` passes; `bin/sf cache:warmup` + `bin/composer lint:check` pass.
