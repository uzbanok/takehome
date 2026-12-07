# Plan: soap-order-sync

Ordered checklist; each task is small and independently verifiable. Tests run with `bin/phpunit`; static analysis with `bin/sf cache:warmup` then `bin/composer lint:check`.

## Tasks

- [x] 1. Env defaults: add `CIRCUIT_BREAKER_FAILURE_THRESHOLD=3` and `CIRCUIT_BREAKER_COOLDOWN_SECONDS=30` to `app/.env` (overridable via `.docker/.env`, same pattern as the `MANTICORE_*` vars).
      Verify: `bin/sf debug:container --env-vars` (inside the php container) shows the defaults.
- [x] 2. Circuit breaker component: create `app/src/Api/Order/Search/CircuitBreaker/CircuitBreaker.php` — persistent state (closed/open/half-open, consecutive-failure count, opened-at timestamp) stored in a Symfony cache pool, constructor-injected threshold/cooldown (env-wired). API: `allowAttempt(): bool` (closed → true; open → true only after cooldown, then flips to half-open; half-open → true for the single trial) and `recordSuccess()` / `recordFailure()` implementing the transitions from the spec (success resets count and closes; N-th consecutive failure opens with `opened_at = now`; failed half-open trial re-opens for a full new cooldown).
      Verify: unit test covering the full state machine (failure count reset on success, threshold opens, open skips without cooldown elapsed, half-open trial success/failure paths, state persistence across instances sharing the cache pool); `bin/composer lint:check` clean.
- [x] 3. Sync service: create `app/src/Api/Order/Search/OrderSearchIndexer.php` — takes a stored order row, pushes it via `ManticoreClientInterface::replace()` into the `MANTICORE_TABLE` table, with the circuit breaker guard around the call (skip entirely when `allowAttempt()` is false; `recordSuccess`/`recordFailure` around the outcome). All failures (`ManticoreUnavailable`, `RuntimeException`) are caught, logged via the `logger` channel, and never re-thrown.
      Verify: unit test with stubbed client + breaker covering: closed circuit passes the row to `replace` with correct table/fields, open circuit skips the client call, thrown failures are swallowed and logged; `bin/composer lint:check` clean.
- [x] 4. Wire into the SOAP handler: inject `OrderSearchIndexer` into `OrderSoapHandler` and call it after the successful `repository->insert()` in `CreateOrder` and after the successful `repository->update()` in `UpdateOrder` (with the stored row). Handler response/fault behavior unchanged; register the service wiring in `app/config/services.yaml` only if autowiring is not sufficient.
      Verify: `bin/composer lint:check` clean; `bin/phpunit` still green (existing SOAP tests unaffected).
- [x] 5. Functional tests: extend `app/tests/Functional/Api/Order/Controller/OrdersSoapEndpointTest.php` (or add a sibling test) with a container-overridden `ManticoreClientInterface` stub:
      - successful `CreateOrder`/`UpdateOrder` with a working stub → normal success envelope, row passed to the client;
      - stub throwing `ManticoreUnavailable` → still the normal success envelope (no fault);
      - a test double of the breaker/cache proving that repeated failures open the circuit and later writes skip the client call.
      Verify: `bin/phpunit` passes.
- [ ] 6. Live check: `make up`, run `bin/sf app:manticore:setup` once, create/update an order through the SOAP endpoint, confirm the row (and the updated fields) are immediately found via the Manticore HTTP port / `GET /api/orders/search`; then stop the `manticore` container, confirm SOAP writes still succeed fast (after the threshold trips) and search returns 503; start it again and confirm syncing resumes after the cooldown (or immediately after a successful trial).
      Verify: behavior matches acceptance criteria 1–5 on a real stack.
- [ ] 7. Full validation: `docker compose config`, `bin/sf cache:warmup` + `bin/composer lint:check`, full `bin/phpunit`.
      Verify: all green; feature complete for /kh-review.
