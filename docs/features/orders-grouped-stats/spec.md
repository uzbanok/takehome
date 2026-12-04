# Feature: orders-grouped-stats

## Problem statement

Consumers of our REST API need to see how many orders were placed over time —
per year, per month within a year, or per day within a month — so they can spot
trends and drill down into periods of interest. The orders live in an existing
`orders` table in the application database (the app does not own order creation).
The API must expose a read-only, paginated JSON endpoint that returns order
counts grouped by the requested calendar granularity.

## Confirmed requirements

- Endpoint: `GET /api/orders/grouped` with query parameters `page`, `perPage`,
  `year`, `month`.
  - Example: `GET /api/orders/grouped?page=1&perPage=20`
  - Example: `GET /api/orders/grouped?year=2026`
  - Example: `GET /api/orders/grouped?year=2026&month=3`
- Query parameters:
  - `page` — optional positive integer, default `1`.
  - `perPage` — optional integer, default `20`, allowed range `1..100`.
  - `year` — optional 4-digit integer (`1000..9999`).
  - `month` — optional integer `1..12`; **requires `year`**: `month` without
    `year` is a validation error.
- Drill-down grouping on `orders.create_date`:
  - no `year` → group by year; each data item is `{"year": <int>, "count": <int>}`;
  - `year` set → filter orders to that year, group by month; item is
    `{"year": <int>, "month": <int>, "count": <int>}`;
  - `year` + `month` set → filter to that month, group by day; item is
    `{"year": <int>, "month": <int>, "day": <int>, "count": <int>}`.
- `count` is the number of orders (rows) whose `create_date` falls into the period.
- Success response — HTTP 200, JSON, exactly this shape:
  ```json
  {
      "meta": {
          "page": 1,
          "perPage": 20,
          "totalItems": 87,
          "totalPages": 5,
          "groupBy": "year"
      },
      "data": [
          {"year": 2026, "count": 1234}
      ]
  }
  ```
  - `meta.groupBy` is `"year"`, `"month"` or `"day"` per the drill-down level.
  - `meta.totalItems` is the number of groups (not orders);
    `meta.totalPages` = `ceil(totalItems / perPage)` (`0` when there is no data).
  - `data` holds only the groups of the requested page.
  - Data items contain only the numbers relevant to the granularity: `year`
    always; `month` for the month level; `day` for the day level.
- Sorting: groups are ordered by period descending (newest first: year DESC;
  month DESC within the filtered year; day DESC within the filtered month).
- Data access: read-only queries against the existing `orders` table via the
  Doctrine DBAL default connection (`id` + `create_date` are sufficient; the real
  table is `create_date datetime` and already carries `create_date`-based indexes,
  e.g. `IDX_3 (create_date)`). Target database is MySQL/MariaDB:
  - grouping uses `YEAR()`, `MONTH()`, `DAY()` on `create_date` — they return
    PHP integers directly (verified live), unlike `DATE_FORMAT()` which returns
    strings;
  - `year`/`month` filters must be sargable half-open range predicates on the
    column itself (`create_date >= <period start> AND create_date < <next period
    start>`), never `WHERE YEAR(create_date) = ...` — verified with EXPLAIN on
    the real table: the range form uses a covering index range scan and is
    ~3x faster on 100k rows; range bounds are computed in PHP
    (`DateTimeImmutable`) and passed as DBAL parameters;
  - `GROUP BY` repeats the `YEAR()`/`MONTH()`/`DAY()` expressions (the server
    runs with `ONLY_FULL_GROUP_BY`);
  - total group count uses `COUNT(DISTINCT YEAR(create_date))` (level-specific
    expression) with the same sargable `WHERE` — single index scan.
- Tests run against the real database from `DATABASE_URL` in **read-only** mode:
  the feature and its tests never write to the `orders` table (no seeding, no
  table creation). Functional tests verify the endpoint by comparing its output
  against ground-truth `SELECT` queries executed via the same DBAL connection
  in the test, and by asserting response shape, meta invariants and ordering.
- Error responses — JSON with an `error` message and a meaningful HTTP status:
  - `422` — invalid query parameters: `month` without `year`, non-integer or
    out-of-range `page`/`perPage`/`year`/`month`.
- Implementation follows the project global rules: idiomatic Symfony,
  attribute-based routing, DTO with validation, JSON responses.

## Out of scope

- Creating, updating or deleting orders; the `orders` table is owned outside
  the app (tests create their own minimal table).
- Doctrine ORM entities or migrations for orders (read-only DBAL access).
- Any endpoint other than `GET /api/orders/grouped`.
- Timezone handling — grouping uses `create_date` values as stored in the DB.
- Additional metrics (revenue, averages), CSV export, caching, authentication.
- Filters other than the `year`/`month` drill-down (no date ranges, statuses).
- Any write access to the `orders` table — the feature and its tests are
  strictly read-only (no seeding, no schema changes).

## Acceptance criteria

1. `GET /api/orders/grouped` returns HTTP 200 JSON with `meta.groupBy` `"year"`
   and `data` items `{"year", "count"}` sorted by `year` descending.
2. `GET /api/orders/grouped?year=2026` returns HTTP 200 JSON with
   `meta.groupBy` `"month"` and `data` items `{"year": 2026, "month", "count"}`
   covering only orders created in 2026, sorted by month descending.
3. `GET /api/orders/grouped?year=2026&month=3` returns HTTP 200 JSON with
   `meta.groupBy` `"day"` and `data` items `{"year": 2026, "month": 3, "day", "count"}`
   covering only orders created in March 2026, sorted by day descending.
4. `meta` always reports `page`, `perPage`, `totalItems` (group count),
   `totalPages` (`ceil(totalItems/perPage)`) and `groupBy`; `data` holds only
   the requested page slice; empty result yields `data: []`, `totalItems: 0`,
   `totalPages: 0`.
5. Defaults apply when omitted (`page=1`, `perPage=20`); `perPage` above 100 is
   rejected; each `count` equals the number of matching `orders` rows.
6. `month` without `year` and any out-of-range / non-integer parameter returns
   HTTP 422 with JSON `{"error": ...}`.
7. `bin/phpunit` passes (DTO unit tests + read-only functional tests against
   the real DB from `DATABASE_URL`: endpoint output matches ground-truth
   `SELECT` queries executed in the tests).
8. `bin/sf cache:warmup && bin/composer lint:check` passes (PHPStan + PHP-CS-Fixer).
