# Feature: orders-soap-create

## Problem statement

External integration systems need to create and update orders in the
application database. The `orders` table exists (owned outside the app) and
so far the application only reads from it (`orders-grouped-stats`).
Integrators commonly speak SOAP, so the app must expose a SOAP service that
accepts one order per request and either inserts it as a new row
(`CreateOrder`) or partially updates an existing row identified by `id`
(`UpdateOrder`), returning the resulting record.

## Confirmed requirements

### Endpoint and contract

- The SOAP contract is designed by us (no customer WSDL); the application
  serves its own WSDL document:
  - `GET /api/orders/soap?wsdl` — returns the WSDL XML (content type
    `text/xml`);
  - `POST /api/orders/soap` — SOAP service with two operations,
    `CreateOrder` and `UpdateOrder` (document/literal, one order per
    request, same WSDL/URL).
- The WSDL is hand-authored and committed to the repository; the SOAP server
  runs PHP `SoapServer` in WSDL mode (`ext-soap` added to the Docker image —
  image rebuild required).

### Order data and validation

- The set of order fields mirrors the **real `orders` table schema**, captured
  at implementation time from `DATABASE_URL` (`DESCRIBE orders` /
  `SHOW CREATE TABLE orders`) and fixed in
  `docs/features/orders-soap-create/schema.md` as the contract source of truth.
- `id` — DB auto-increment; on create never accepted from the client; on
  update it is the row identifier (mandatory).
- `create_date` — set by the server (current time at insert); never accepted
  from the client; returned in the response; **untouched by update**.
- If the captured schema contains a modification-timestamp column (e.g.
  `updated_at` / `modified`), the server sets it to the current time on
  every successful update; never accepted from the client.
- `CreateOrder` fields — every remaining column:
  - `NOT NULL` without default → **mandatory**;
  - `NOT NULL` with default → optional (omitted → DB default applies);
  - nullable → optional (omitted → stored as `NULL`).
- `UpdateOrder` fields — `id` mandatory; every remaining column optional
  (partial patch): an explicitly provided value overwrites the column
  (including an explicit null for nullable columns); omitted fields stay
  unchanged.
- Validation is based on the **actual MySQL column types** (same rules for
  both operations):
  - integer types (`TINYINT`…`BIGINT`) → integer within the signed range of
    the type;
  - `DECIMAL(m,d)` → numeric within precision/scale;
  - `VARCHAR(n)` / `CHAR(n)` → string with length ≤ `n`;
  - `DATE` → `YYYY-MM-DD`; `DATETIME`/`TIMESTAMP` → `YYYY-MM-DD HH:MM:SS`
    (mapped to `xsd:date` / `xsd:dateTime` in the WSDL);
  - `TEXT` → string; `JSON` type → string that must be valid JSON;
  - strict: garbage input is rejected, never silently coerced (follows the
    existing `OrdersGroupedRequest` DTO convention);
  - all violations are collected and reported together (no fail-fast).
- Unknown/extra fields in the request are ignored (WSDL-driven decoding).

### Persistence and response

- `CreateOrder` inserts a **new row** — no deduplication, no idempotency
  keys.
- `UpdateOrder` updates the single row with the given `id`; if no such row
  exists → SOAP Fault (`Client`, "order not found") and nothing changes.
- All queries go through Doctrine DBAL default connection (no ORM entities,
  no migrations for `orders`).
- Success response (both operations): SOAP XML envelope with the `id` **and**
  the resulting stored order data (including server-managed timestamps:
  `create_date` on create; `create_date` + refreshed modification timestamp,
  if present, on update).
- Validation errors → standard **SOAP Fault** (`Client` fault) carrying the
  list of all violations; no row inserted / no row modified.
- "Order not found" on update → SOAP Fault (`Client`).
- Infrastructure/DB errors → SOAP Fault (`Server` fault) and HTTP 500.

### Tests

- Functional tests never touch the real `orders` table: they run against a
  **separate test table with the same schema**, resolved via env (table name
  override, defaulting to `orders`); tests create it before and drop it after.
- Project global rules honored: idiomatic Symfony, attribute-based routing,
  DTO with validation.

## Out of scope

- Authentication/authorization of SOAP clients, WS-Security, SOAP headers,
  attachments.
- Delete/read SOAP operations — only `CreateOrder` and `UpdateOrder`.
- Bulk/batch operations (one order per request).
- Deduplication/idempotency of inserts.
- ORM entities and migrations for `orders` (DBAL only; the test table is
  created ad hoc by tests, not by migrations).
- Schema changes to `orders` — the table is external-owned and is never
  altered.
- Any other endpoints; JSON responses for this SOAP endpoint.
- Timezone handling — timestamps are stored as produced by the app's clock.

## Acceptance criteria

1. `GET /api/orders/soap?wsdl` returns HTTP 200 with an XML WSDL document
   (`text/xml`) describing the `CreateOrder` and `UpdateOrder` operations.
2. A valid `CreateOrder` SOAP request with all mandatory fields returns
   HTTP 200 with a SOAP XML response containing the new `id` and the stored
   data (incl. server-set `create_date`); the row exists in the table with
   the submitted values.
3. Omitted optional create fields are stored as `NULL` (nullable) or take
   the DB default (`NOT NULL` with default).
4. A create request missing a mandatory field returns a SOAP Fault
   (`Client`) naming the field; no row is inserted.
5. Type violations (letters in an integer column, string longer than the
   column length, malformed date/dateTime, decimal precision overflow) in
   either operation return a SOAP Fault listing **every** violation; no row
   is inserted or modified.
6. Sending the same `CreateOrder` request twice creates two independent rows.
7. A valid `UpdateOrder` request for an existing `id` changes **only** the
   provided fields; omitted fields keep their values; `create_date` is
   untouched; the response contains `id` + the resulting row; if the schema
   has a modification-timestamp column, the server refreshed it.
8. `UpdateOrder` with an unknown `id` returns a SOAP Fault (`Client`,
   "order not found"); nothing changes.
9. Functional tests run against a dedicated test table and never write to
   the real `orders` table.
10. `bin/sf cache:warmup`, `bin/composer lint:check` and `bin/phpunit` pass
    (in Docker).
