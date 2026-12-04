# Plan: orders-soap-create

Checklist — each task is independently verifiable (test/build).

- [ ] 1. **Capture the live schema.** Against `DATABASE_URL` (dockerized):
      `DESCRIBE orders` and `SHOW CREATE TABLE orders`. Save both to
      `docs/features/orders-soap-create/schema.md` and fix the request/
      response field contract (mandatory/optional per NOT NULL/default;
      detect a modification-timestamp column for update). Verify: schema doc
      lists every column with type, nullability, default.

- [ ] 2. **Enable ext-soap.** Add `soap` to `install-php-extensions` in
      `.docker/Dockerfile` (`php_base` stage). Rebuild the dev image and
      verify inside the container: `php -m | grep soap`.

- [ ] 3. **Author the WSDL.** Hand-write the WSDL (document/literal,
      operations `CreateOrder` and `UpdateOrder`, request/response element
      types mirroring `schema.md`: `xsd:date`/`dateTime` for date columns,
      `xsd:int`/`decimal`/`string` with documented length/range semantics)
      under `app/src/Api/Order/Soap/`. Verify: file parses as XML and PHP
      `SoapServer` can be instantiated with it (unit test or container
      one-liner).

- [ ] 4. **Serve the WSDL.** Controller action
      `GET /api/orders/soap?wsdl` returning the WSDL file with content type
      `text/xml`. Functional test: HTTP 200, valid XML, contains
      `CreateOrder` and `UpdateOrder`.

- [ ] 5. **Request DTOs + validation.** `CreateOrderRequest` and
      `UpdateOrderRequest` (id + patch fields) mirroring the contract with
      Symfony validator constraints derived from the MySQL types (required
      fields for create, integer ranges, string lengths, date formats,
      decimal precision; collect-all errors, no coercion) — shared rule set
      for both DTOs. Unit tests cover mandatory/optional per operation,
      each type rule, and violation collection.

- [ ] 6. **Persistence repository.** `OrdersRepository` via DBAL:
      `insert()` (all contract columns + server `create_date`, returns id +
      stored row), `findById()` (for update existence check and result row),
      `update()` (partial: only provided columns in the SET clause from a
      fixed contract whitelist; refresh the modification-timestamp column if
      the schema has one; returns the resulting row). Table name resolved
      from env/parameter (default `orders`) so tests can point elsewhere.
      Functional test against a dedicated test table (created/dropped by the
      test, same schema): row contents and returned rows verified; real
      `orders` untouched.

- [ ] 7. **SOAP endpoint.** `POST /api/orders/soap` controller: `SoapServer`
      in WSDL mode with classmap + handler service exposing
      `CreateOrder`/`UpdateOrder` (validate DTO → repository → response DTO
      carrying id + resulting stored data incl. server-managed timestamps).
      Functional tests: success response XML for both operations contains id
      and stored values; rows inserted/updated in the test table.

- [ ] 8. **Fault mapping.** Validation violations → `Client` SOAP Fault with
      all messages, request rejected before any write; unknown id on update
      → `Client` fault "order not found" (nothing changed); unexpected/DB
      errors → `Server` fault, HTTP 500. Tests for all three paths assert no
      partial write.

- [ ] 9. **Final verification.** `bin/sf cache:warmup`,
      `bin/composer lint:check`, `bin/phpunit` — all green; tick remaining
      plan items; EXPERIENCE.md entries for any issue met along the way.
