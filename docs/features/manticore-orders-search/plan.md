# Plan: manticore-orders-search

Ordered checklist; each task is small and independently verifiable. Tests run with `bin/phpunit`; static analysis with `bin/sf cache:warmup` then `bin/composer lint:check`.

## Tasks

- [x] 1. Docker service: add a `manticore` service to `.docker/compose.yaml` (official `manticoresearch/manticore` image, pinned tag, no host ports, named volume `manticore_data` for `/var/lib/manticore`). Publish `"${MANTICORE_HTTP_PORT:-9308}:9308"` in `.docker/compose.override.yaml` (dev) and `.docker/compose.prod.yaml` (prod) only. Add `MANTICORE_HTTP_PORT={{MANTICORE_HTTP_PORT}}` to `.docker/.env.template` and a prompt (default 9308) + sed line to the `setup` target in the Makefile.
      Verify: `docker compose config` renders the service with exactly one published port; `docker compose up -d` brings Manticore up; from the host `curl http://127.0.0.1:<port>/cli` (SQL-over-HTTP) answers, 9306/9312 are closed on the host.
- [x] 2. App env defaults: add `MANTICORE_HOST=manticore`, `MANTICORE_PORT=9308`, `MANTICORE_TABLE=orders` to `app/.env` (overridable, same pattern as `ORDERS_TABLE`).
      Verify: `bin/sf debug:container --env-vars` (or `debug:env`) shows the defaults inside the php container.
- [x] 3. Manticore client: create `app/src/Api/Order/Search/ManticoreClient.php` (`ManticoreClientInterface` + final class) using Symfony HttpClient: `ensureTable(string $table)` (CREATE TABLE with the 7 full-text fields, prefix indexing, only when `SHOW TABLES` lacks it), `tableStats(string $table)` (count + max id), `replace(string $table, array $rows)` (batched INSERT/REPLACE), `search(string $table, string $query, int $limit, int $offset)` (MATCH, returns ordered `id` + `weight` hits). Connection failures throw a dedicated `ManticoreUnavailable` exception. Config resolved via env vars from task 2.
      Verify: unit test with a mocked HttpClient (psr18/httplug mock or a fake client) covering ensure-if-missing, stats, batching, hit decoding, and failure → `ManticoreUnavailable`; `bin/composer lint:check` clean.
- [x] 4. Setup command: create `app/src/Api/Order/Search/Command/ManticoreSetupCommand.php` (`app:manticore:setup`) wired with `ManticoreClientInterface` + `OrdersRepository`'s connection: read `COUNT(*)`/`MAX(id)` from the orders table and the Manticore table stats; create table if missing; re-index (batched `replace`) only when missing/empty or count/max-id mismatch; print what it did; skip message otherwise.
      Verify: unit test with stubbed client/connection covering all decision branches (missing table, empty, mismatch, no-op); `bin/composer lint:check` clean.
- [x] 5. Live check of tasks 3–4: `make up`, then `bin/sf app:manticore:setup` twice against the real Manticore (create+index → skip), insert a row via the SOAP/DB path or SQL, re-run (re-index), confirm via `curl` on the published port that a raw query finds it.
      Verify: command output matches expectations on a real stack.
- [ ] 6. Search service: create `app/src/Api/Order/Search/OrdersSearcher.php`: takes hits from `ManticoreClientInterface::search()`, fetches full rows from the connection by id (`SELECT * ... WHERE id IN (...)` on the orders table), attaches `score`, keeps score-descending order, drops ids that vanished from the DB between index and query.
      Verify: unit test with a stubbed client + in-memory DBAL spy covering ordering, score attach, and vanished-id filtering.
- [ ] 7. Endpoint: create `app/src/Api/Order/Dto/OrdersSearchRequest.php` (DTO with validation: `q` required non-empty, `limit` 1..100 default 20, `offset` >= 0 default 0) and `app/src/Api/Order/Controller/OrdersSearchController.php` following `OrdersGroupedController`: `#[Route('/api/orders/search', name: 'api_orders_search', methods: ['GET'])]`; validation failure → 400 `{"error": ...}` (existing listener/contract); `ManticoreUnavailable` → 503 `{"error": ...}`; success → JSON hits.
      Verify: `bin/composer lint:check` clean.
- [ ] 8. Functional tests: `app/tests/Functional/Api/Order/Controller/OrdersSearchControllerTest.php` (WebTestCase) with a container-overridden `ManticoreClientInterface` stub:
      - valid `q` → 200, hits carry all ground-truth columns + `score`, score-descending order;
      - `limit`/`offset` pagination behavior;
      - missing/empty `q`, `limit=0`, `limit=101`, `offset=-1` → 400 with `error` key;
      - stub throwing `ManticoreUnavailable` → 503 with `error` key.
      Verify: `bin/phpunit` passes.
- [ ] 9. Full validation: re-render config check (`docker compose config`), `bin/sf cache:warmup` + `bin/composer lint:check`, full `bin/phpunit`, then end-to-end smoke on the dev stack: run `app:manticore:setup`, `curl "http://127.0.0.1:8080/api/orders/search?q=<value-from-a-real-row>"` and a direct `curl http://127.0.0.1:9308/cli` query.
      Verify: all green; feature complete for /kh-review.
