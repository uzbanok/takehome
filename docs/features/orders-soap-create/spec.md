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
- Both SOAP versions are supported: **SOAP 1.1 and SOAP 1.2**. The WSDL
  advertises a binding and a port for each version (1.1 `text/xml`,
  1.2 `application/soap+xml`); the request's envelope namespace selects the
  server version, so responses — including faults — answer in the request's
  envelope version and with the matching HTTP content type.
- The WSDL is hand-authored and committed to the repository; the SOAP server
  runs PHP `SoapServer` in WSDL mode (`ext-soap` added to the Docker image —
  image rebuild required). Request DTOs are hydrated by the SoapServer via
  **classmap**.

### Order data and validation

- The set of order fields mirrors the **real `orders` table schema**, captured
  at implementation time from `DATABASE_URL` (`DESCRIBE orders` /
  `SHOW CREATE TABLE orders`) and fixed in
  `docs/features/orders-soap-create/schema.md` as the contract source of truth.
- The WSDL declares **native XSD types mirroring the MySQL columns**:
  `TINYINT`→`xsd:byte`, `SMALLINT`→`xsd:short`, `INT`→`xsd:int`,
  `DOUBLE`→`xsd:double`, `VARCHAR(n)`→`xsd:string` with an `xsd:maxLength`
  facet of `n`, `TEXT`/`LONGTEXT`→`xsd:string`, `DATE`→`xsd:date`,
  `DATETIME`→`xsd:dateTime`.
- Request DTO properties carry the **matching PHP types** (int/float/string;
  date/dateTime values are decoded to **`DateTimeImmutable`** by the
  SoapServer **typemap** (`OrderSoapTypes`): request elements arrive as raw
  XML markup, `xsi:nil` decodes to null, and response date values serialize
  back to the XSD lexical forms; writes normalize to the MySQL stored form,
  `Y-m-d` / `Y-m-d H:i:s`). **Mandatory fields are not
  nullable** (no `?` type, no default): the decoder assigns only elements
  present in the request, so an omitted mandatory field stays uninitialized
  and is reported as missing.
- `id` — DB auto-increment; on create never accepted from the client; on
  update it is the row identifier (mandatory).
- `create_date` — set by the server (current time at insert); never accepted
  from the client; returned in the response; **untouched by update**.
- If the captured schema contains a modification-timestamp column (e.g.
  `updated_at` / `modified`), the server sets it to the current time on
  every successful update; never accepted from the client.
- `CreateOrder` fields — every remaining column:
  - `NOT NULL` without default → **mandatory** (required element, not
    nillable);
  - `NOT NULL` with default → optional (omitted → DB default applies);
  - nullable → optional, `nillable` (omitted → stored as `NULL`; an explicit
    `xsi:nil` is allowed for nullable columns only).
- `UpdateOrder` fields — **full replacement, no partial patch**: the request
  must carry `id` and **every** contract column (`hash`, `token`, `pay_type`,
  `locale`, `name` and all remaining columns); a skipped field is a
  violation. An explicit `xsi:nil` is allowed for nullable columns only and
  clears the column; non-nullable columns (the mandatory set and NOT NULL
  columns with a default) must carry a value. The "omitted → DB default or
  NULL" semantics apply to create only.
- Validation runs in two stages, collecting **all** violations into a single
  Client fault:
  1. **XSD schema gate** — before the request is processed by the SOAP
     server, the request element inside the SOAP Body is validated against
     the schema **extracted from the WSDL file** (lexical form, integer
     ranges, `maxLength` facets, `nillable` rules, required elements,
     calendar-valid dates);
  2. **DTO constraint validation** — the classmap-hydrated DTOs carry
      per-property Symfony validator constraints mirroring the column
      contract (`NotNull` on required/non-nullable columns, `Length` for
      varchar limits, `Range` for integer column ranges; standard messages,
      faulted as "propertypath: message") as defense in depth on top of the
      gate. Non-finite `xsd:double` forms (`INF`/`-INF`/`NaN`) never reach
      validation: the typemap decodes them to null, like `xsi:nil`.
- Strict: garbage input is rejected, never silently coerced (follows the
  existing `OrdersGroupedRequest` DTO convention); the only normalization
  is the non-finite xsd:double forms above.
- Unknown/extra fields in the request are ignored (the request schema allows
  a trailing lax wildcard; WSDL-driven decoding ignores them).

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
   (`text/xml`) describing the `CreateOrder` and `UpdateOrder` operations,
   with a SOAP 1.1 and a SOAP 1.2 binding/port.
2. A valid `CreateOrder` SOAP request with all mandatory fields returns
   HTTP 200 with a SOAP XML response containing the new `id` and the stored
   data (incl. server-set `create_date`); the row exists in the table with
   the submitted values. A SOAP 1.2 request is answered with a SOAP 1.2
   envelope and `application/soap+xml`.
3. Omitted optional create fields are stored as `NULL` (nullable) or take
   the DB default (`NOT NULL` with default).
4. A create request missing a mandatory field returns a SOAP Fault
   (`Client`) naming the field; no row is inserted.
5. Schema or type violations (letters in an integer column, string longer
   than the `maxLength` facet, malformed date/dateTime, `xsi:nil` on a
   non-nillable element) in either operation return a SOAP Fault listing
   **every** violation; no row is inserted or modified. Requests never
   reach the SOAP server unvalidated.
6. Sending the same `CreateOrder` request twice creates two independent rows.
7. A valid `UpdateOrder` request for an existing `id` carries **every**
   field (`id` + all contract columns) and replaces the row's mutable
   columns with the submitted values (an explicit nil clears a nullable
   column); `create_date` is untouched; the response contains `id` + the
   resulting row; if the schema has a modification-timestamp column, the
   server refreshed it.
8. `UpdateOrder` with an unknown `id` returns a SOAP Fault (`Client`,
   "order not found"); nothing changes. An update that skips any field
   returns a `Client` fault naming it and writes nothing.
9. Functional tests run against a dedicated test table and never write to
   the real `orders` table.
10. `bin/sf cache:warmup`, `bin/composer lint:check` and `bin/phpunit` pass
    (in Docker).
