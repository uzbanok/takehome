# Plan: order-get-one

Ordered checklist; each task is small and independently verifiable. Tests run with `bin/phpunit`; static analysis with `bin/sf cache:warmup` then `bin/composer lint:check`.

## Tasks

- [ ] 1. Controller: create `app/src/Api/Order/Controller/OrderGetController.php` following the `OrdersGroupedController` pattern (`#[AsController]`, attribute routing):
      `#[Route('/api/orders/{id}', name: 'api_orders_get', methods: ['GET'], requirements: ['id' => '\d+'])]`.
      Inject `OrdersRepository`, cast the digit-string id to int, call `findById()`.
      Found → `JsonResponse` with the raw row (flat, column names verbatim, DBAL natives encode as-is).
      Not found → `JsonResponse(['error' => 'Order {id} not found.'], 404)` matching the existing `{"error": ...}` contract.
      Verify: functional test step 3 returns 200 for a real id; `bin/composer lint:check` clean.
- [ ] 2. Functional test: create `app/tests/Functional/Api/Order/Controller/OrderGetControllerTest.php` (WebTestCase, read-only against the real DB like `OrdersGroupedControllerTest`):
      pick an existing id via a ground-truth `SELECT id FROM orders ... LIMIT 1`, fetch the full row on the same connection, assert 200 + `application/json` + exact JSON equality with the ground-truth row (asserts *all* fields, verbatim names/values).
      Verify: `bin/phpunit` passes.
- [ ] 3. Error-path tests in the same test class:
      - missing id (e.g. max-int + 1) → 404 with non-empty `error` JSON key;
      - non-integer id `/api/orders/abc` → 404;
      - huge digit id (overflows int) → 404;
      - `POST /api/orders/{existing id}` → 405.
      Verify: `bin/phpunit` passes.
- [ ] 4. Full validation: `bin/sf cache:warmup` then `bin/composer lint:check`, full `bin/phpunit` run, manual smoke check `curl http://127.0.0.1:8080/api/orders/{id}` if the dev stack is up.
      Verify: all green; feature complete for /kh-review.
