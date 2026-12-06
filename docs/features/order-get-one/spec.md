# Spec: order-get-one

## Problem statement

The API exposes aggregate order statistics (`GET /api/orders/grouped`) and an order write API over SOAP, but there is no REST way to fetch a single order. Clients that need one order's full data currently cannot do it over REST.

## Confirmed requirements

- New REST endpoint: `GET /api/orders/{id}` (consistent with the existing `/api/orders/grouped` prefix).
- `{id}` is constrained to digits at the route level; a non-integer id (e.g. `/api/orders/abc`, `/api/orders/1.5`) does not match the route and yields 404.
- Success response: HTTP 200, `Content-Type: application/json`, body is a **flat JSON object** where each key is the `orders` table column name verbatim (snake_case) and each value is the stored value as returned by the database (int/float/string/null natives; date/time values as stored, e.g. `2026-01-05 14:30:00`).
- All fields are returned — every column of the row, including server-managed `id`, `create_date`, `update_date`.
- Order not found: HTTP 404 with JSON error body `{"error": "..."}` matching the existing API error contract.
- No authentication (same as `GET /api/orders/grouped`).
- Implementation follows project rules: idiomatic Symfony, attribute-based routing, JSON responses, reuses `App\Api\Order\Repository\OrdersRepository::findById()` (DBAL, externally-owned table, no ORM).

## Out of scope

- No create/update/delete REST endpoints; no partial field selection, filtering, or field renaming.
- No pagination or envelope (`meta`/`data` wrapper) — flat object only.
- No authentication, authorization, rate limiting, or caching.
- No changes to the SOAP API, the `orders` table schema, or `OrdersRepository` behavior.
- No date format normalization — values are returned exactly as stored in the DB.

## Acceptance criteria

1. `GET /api/orders/{existing-id}` returns 200 with `Content-Type: application/json` and a JSON object containing **every** column of the stored row with verbatim column names and stored values (verified against a ground-truth `SELECT`).
2. `GET /api/orders/{missing-id}` returns 404 with a JSON body containing an `error` key.
3. `GET /api/orders/abc` (non-integer id) returns 404 via routing.
4. Other methods on `/api/orders/{id}` (e.g. `POST`) return 405.
5. `bin/phpunit` passes; `bin/sf cache:warmup` + `bin/composer lint:check` pass.
