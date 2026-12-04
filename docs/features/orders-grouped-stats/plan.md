# Plan: orders-grouped-stats

Ordered checklist. Each task is independently verifiable (test/build).

- [x] 1. Create `App\Api\Order\Dto\OrdersGroupedRequest` query DTO with validation
      constraints: `page` (positive int, default 1), `perPage` (int 1..100, default 20),
      `year` (int 1000..9999), `month` (int 1..12, requires `year`);
      expose the resolved drill-down level (year/month/day).
      Verify: unit test — defaults, valid combinations pass; `month` without `year`,
      out-of-range and non-integer values raise validation errors (422 case).
- [x] 2. Create `App\Api\Order\Repository\OrderStatisticsRepository` on the Doctrine
      DBAL default connection: grouped order counts from `orders` by `YEAR()` /
      `MONTH()` / `DAY()` of `create_date`; year/month filters as sargable
      half-open range predicates on `create_date` (bounds computed in PHP with
      `DateTimeImmutable`, passed as DBAL parameters); period DESC ordering;
      LIMIT/OFFSET paging; total group count via `COUNT(DISTINCT <level expr>)`
      with the same `WHERE`.
      Verify: functional test against the real DB from `DATABASE_URL`, read-only —
      compare repository results with ground-truth `SELECT` queries executed in
      the test; assert grouped counts, filters, ordering and paging per level.
- [x] 3. Create `App\Api\Order\Controller\OrdersGroupedController` with attribute
      route `GET /api/orders/grouped` (`MapQueryString`, validation failed status 422)
      returning the JSON envelope `{"meta": {page, perPage, totalItems, totalPages,
      groupBy}, "data": [...]}`.
      Verify: functional tests (read-only, real DB) — 200 happy paths for
      year/month/day levels compared with ground-truth `SELECT` queries,
      pagination meta (defaults, totalItems as group count), DESC ordering,
      page slicing; 422 with JSON `{"error": ...}` for `month` without `year`
      and invalid parameters.
- [ ] 4. Full verification: `bin/phpunit` (all tests green),
      `bin/sf cache:warmup` + `bin/composer lint:check` (PHPStan + PHP-CS-Fixer clean).
      Commit: `feat(orders-grouped-stats): add paginated grouped order statistics endpoint`.
