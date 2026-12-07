# Plan: soap-create-order-idempotency

Checklist — each task is independently verifiable (test/build).

- [ ] 1. **Install symfony/lock.** `bin/composer require symfony/lock`
      (pinned `7.4.*` in `app/composer.json` alongside the other
      `symfony/*` packages). Verify: `bin/composer install` clean,
      `bin/sf cache:warmup` succeeds in Docker.

- [x] 2. **TTL parameter + infrastructure wiring.** Add `app.create_order_idempotency.cache`
      (namespaced `FilesystemAdapter` under `%kernel.cache_dir%`) and a
      filesystem `LockFactory` in `app/config/services.yaml`, mirroring
      `app.circuit_breaker.cache`; bind `IDEMPOTENCY_TTL` (default `5`,
      `env(int:...)` with fallback default) as a `CreateOrderIdempotency`
      constructor argument. Verify: `bin/sf debug:container` shows the
      wired service with ttl 5 and warmup passes.

- [x] 3. **Fingerprinter.** `Soap/Idempotency/CreateOrderFingerprinter`:
      canonicalize a validated `CreateOrderRequest` into a normalized
      field map (stable key order, normalized scalar values) and return
      the SHA-256 hex hash. Unit tests: same data → same hash;
      any field difference → different hash; hash is 64-char hex.
      Verify: `bin/phpunit --filter Fingerprinter` green.

- [x] 4. **Idempotency service.** `Soap/Idempotency/CreateOrderIdempotency`:
      flow = acquire fingerprint lock (blocking acquire, wait timeout =
      ttl) → pool has cached response → deserialize and return it;
      otherwise run the create callback, cache the `CreateOrderResponse`
      on success (ttl lifetime), release; cache nothing on fault; release
      lock on every path; on wait timeout throw a dedicated exception →
      `ServerSoapFault`; all cache/lock backend failures are swallowed
      (degrade: execute the callback normally). Unit tests with in-memory
      cache adapter + real filesystem lock: replay hit, miss-then-store,
      fault does not store, backend failure degrades, wait-timeout
      surfaces the exception. Verify: `bin/phpunit --filter Idempotency` green.

- [x] 5. **Handler integration (CreateOrder only).** `OrderSoapHandler::CreateOrder`
      delegates to the idempotency service (fingerprint → replay or
      fresh create incl. search-index sync); `UpdateOrder` untouched.
      Unit tests updated: handler returns replayed response on duplicate,
      performs create on miss, UpdateOrder path unaffected. Verify:
      `bin/phpunit --filter OrderSoapHandler` green.

- [ ] 6. **Functional replay tests.** Extend `OrdersSoapControllerTest`/
      `OrdersSoapEndpointTest`: same payload twice (same envelope and
      1.1-vs-1.2 variants with reformatted XML) → identical response XML
      data, single row in the test table; differing payload → second row;
      `UpdateOrder` repeated → behaves as before. Verify: `bin/phpunit` green.

- [ ] 7. **TTL expiry + degraded-mode tests.** Functional/unit: advance
      past the TTL (clock/adapter `defaultLifetime` or manually expiring
      entry) → same payload creates a new row; simulate backend failure
      (broken adapter/lock dir) → request succeeds without dedup.
      Verify: `bin/phpunit` green.

- [ ] 8. **Final verification.** `bin/sf cache:warmup`,
      `bin/composer lint:check`, `bin/phpunit` — all green; tick plan
      items; EXPERIENCE.md entries for any issue met along the way.
