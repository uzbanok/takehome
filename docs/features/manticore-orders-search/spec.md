# Spec: manticore-orders-search

## Problem statement

The only ways to find orders today are the external database itself (no full-text search at all) and single-order REST/SOAP lookups by exact id. Orders carry free-text-ish columns (names, company, hash, number, create date) that users want to search with one query. Manticore Search will provide fast relevance-ranked full-text search over the `orders` table, exposed both through a REST endpoint and directly to the host machine for external consumers.

## Confirmed requirements

### Search domain

- Search runs against the externally-owned `orders` table (DBAL via `OrdersRepository` patterns, `ORDERS_TABLE` env var, no ORM).
- Searchable fields (Manticore full-text, all matched by a single query): `hash`, `number`, `client_name`, `client_surname`, `company_name`, `manager_name`, `create_date`.
- Search semantics: one query string `q` matched against all seven fields with prefix matching and relevance-ranked results (Manticore `MATCH` with prefix indexing).
- `create_date` is searchable as text (prefix search on the stored string, e.g. `2026-01` matches `2026-01-05 14:30:00`).

### Docker / ports

- A `manticore` service (official `manticoresearch/manticore` image, pinned tag) is added to the base `.docker/compose.yaml`, so both the dev stack (`make up`) and prod stack (`make prod-up`) include it.
- Index data survives container restarts via a named volume.
- **Only the Manticore HTTP search port (container 9308) is published to the host.** The SQL port (9306) and binary port (9312) stay internal — reachable from the `php` service only, never from the host.
- The host port mapping is configured through the Makefile: `make setup` asks for it (default `9308`, pre-seedable with `make setup MANTICORE_HTTP_PORT=...`) and renders it into `.docker/.env` like `WEB_PORT`; the dev and prod compose overrides publish `"${MANTICORE_HTTP_PORT:-9308}:9308"`.

### Idempotent setup command

- Symfony console command `app:manticore:setup` (run manually via `bin/sf`, explicitly NOT part of any deploy flow).
- Safe to run repeatedly on every deploy:
  - Creates the Manticore table (`orders`) **only if missing**.
  - Re-indexes **only when needed**: the table is missing/empty, or its document count / max document id differs from the orders table's `COUNT(*)` / `MAX(id)`. When counts and max id match, it is a no-op.
  - Re-indexing reads rows from the orders table via DBAL (works with any `DATABASE_URL` driver — MySQL, SQLite, ...) and pushes them into Manticore over its HTTP API in batches; Manticore does not pull from the DB itself.
  - Reports what it did (created / re-indexed N rows / skipped).

### REST endpoint

- New endpoint: `GET /api/orders/search?q=<query>&limit=<n>&offset=<n>`, idiomatic Symfony, attribute routing, JSON responses, DTO with validation (project rules).
- Response: HTTP 200 JSON — a list of hits, each hit contains the **full order row** (every column of the stored row, verbatim column names, like `GET /api/orders/{id}`) plus a `score` field; full rows are fetched from the orders table by the matched ids, ordered by score descending.
- Pagination: optional `limit` (default 20, max 100) and `offset` (default 0); violations are validation errors.
- Missing or empty `q` → HTTP 400 with a JSON error body matching the existing `{"error": "..."}` contract.
- Manticore unreachable → HTTP 503 with a JSON error body.
- No authentication (same as the other order endpoints).
- App connects to Manticore internally via `MANTICORE_HOST`/`MANTICORE_PORT` env defaults (`manticore`, `9308`) defined in `app/.env`, overridable through `.docker/.env` (env_file).

## Out of scope

- No incremental/CDC indexing: only count + max-id change detection; in-place row updates (changed `update_date` with same id/count) do not trigger re-index.
- No per-field filters, date-range filters, field selection, or field renaming on the endpoint.
- No writes from Manticore back to the DB; Manticore never connects to the database (php pushes).
- No authentication, authorization, rate limiting, or caching on the endpoint.
- No changes to the existing `orders` table schema, `OrdersRepository` behavior, SOAP API, or other endpoints.
- No auto-start indexing on container boot and no deploy hook — `app:manticore:setup` is manual only.
- No Manticore config tuning beyond what the default image provides (except the table schema and port/volume wiring).

## Acceptance criteria

1. `make up` (dev) and `make prod-up` start a `manticore` service; its host exposure is only the one HTTP port from `.docker/.env` (`MANTICORE_HTTP_PORT`), while 9306/9312 are not reachable from the host.
2. Running `bin/sf app:manticore:setup` on an empty Manticore creates the `orders` table and indexes all rows; a second immediate run does nothing (reports skip); after inserting rows into `orders`, a third run re-indexes only then. Deleting the Manticore table and re-running recreates and re-indexes it.
3. `GET /api/orders/search?q=<existing-value>` returns 200 JSON with hits ordered by score descending; every hit contains all stored columns of its row (verified against a ground-truth `SELECT`) plus `score`; `limit`/`offset` page correctly (default 20, max 100).
4. `GET /api/orders/search` without `q` (or empty `q`), a `limit` over 100 or below 1, or a negative `offset` returns 400 with a JSON `error` body.
5. With Manticore stopped/unreachable, `GET /api/orders/search?q=...` returns 503 with a JSON `error` body.
6. `bin/phpunit` passes; `bin/sf cache:warmup` + `bin/composer lint:check` pass.
