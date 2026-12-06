# Plan: orders-soap-create

Checklist — each task is independently verifiable (test/build).

- [x] 1. **Capture the live schema.** Against `DATABASE_URL` (dockerized):
      `DESCRIBE orders` and `SHOW CREATE TABLE orders`. Save both to
      `docs/features/orders-soap-create/schema.md` and fix the request/
      response field contract (mandatory/optional per NOT NULL/default;
      detect a modification-timestamp column for update). Verify: schema doc
      lists every column with type, nullability, default.

- [x] 2. **Enable ext-soap.** Add `soap` to `install-php-extensions` in
      `.docker/Dockerfile` (`php_base` stage). Rebuild the dev image and
      verify inside the container: `php -m | grep soap`.

- [x] 3. **Author the WSDL.** Hand-write the WSDL (document/literal,
      operations `CreateOrder` and `UpdateOrder`, request/response element
      types mirroring `schema.md`: `xsd:date`/`dateTime` for date columns,
      `xsd:int`/`decimal`/`string` with documented length/range semantics)
      under `app/src/Api/Order/Soap/`. Verify: file parses as XML and PHP
      `SoapServer` can be instantiated with it (unit test or container
      one-liner).

- [x] 4. **Serve the WSDL.** Controller action
      `GET /api/orders/soap?wsdl` returning the WSDL file with content type
      `text/xml`. Functional test: HTTP 200, valid XML, contains
      `CreateOrder` and `UpdateOrder`.

- [x] 5. **Request DTOs + validation.** `CreateOrderRequest` and
      `UpdateOrderRequest` (id + patch fields) mirroring the contract with
      Symfony validator constraints derived from the MySQL types (required
      fields for create, integer ranges, string lengths, date formats,
      decimal precision; collect-all errors, no coercion) — shared rule set
      for both DTOs. Unit tests cover mandatory/optional per operation,
      each type rule, and violation collection.

- [x] 6. **Persistence repository.** `OrdersRepository` via DBAL:
      `insert()` (all contract columns + server `create_date`, returns id +
      stored row), `findById()` (for update existence check and result row),
      `update()` (partial: only provided columns in the SET clause from a
      fixed contract whitelist; refresh the modification-timestamp column if
      the schema has one; returns the resulting row). Table name resolved
      from env/parameter (default `orders`) so tests can point elsewhere.
      Functional test against a dedicated test table (created/dropped by the
      test, same schema): row contents and returned rows verified; real
      `orders` untouched.

- [x] 7. **SOAP endpoint.** `POST /api/orders/soap` controller: `SoapServer`
      in WSDL mode with classmap + handler service exposing
      `CreateOrder`/`UpdateOrder` (validate DTO → repository → response DTO
      carrying id + resulting stored data incl. server-managed timestamps).
      Functional tests: success response XML for both operations contains id
      and stored values; rows inserted/updated in the test table.

- [x] 8. **Fault mapping.** Validation violations → `Client` SOAP Fault with
      all messages, request rejected before any write; unknown id on update
      → `Client` fault "order not found" (nothing changed); unexpected/DB
      errors → `Server` fault, HTTP 500. Tests for all three paths assert no
      partial write.

- [x] 9. **Final verification.** `bin/sf cache:warmup`,
      `bin/composer lint:check`, `bin/phpunit` — all green; tick remaining
      plan items; EXPERIENCE.md entries for any issue met along the way.

- [x] 10. **Full-replacement updates.** Revision: `UpdateOrder` cannot skip
      fields — requests carry `id` + every contract column (create keeps
      optional-field defaults). WSDL `UpdateOrderRequest` declares every
      element required (`minOccurs` dropped, `nillable` kept for nullable
      columns); `OrderContract::validateUpdate` reports every missing field;
      `UpdateOrderRequest::toPatch()` returns the complete column map and
      `isProvided()` is gone; unit + functional tests rewritten (skipped
      field → Client fault, nothing written). Verify: lint + full test run
      green.

- [x] 11. **Typemap date conversion.** Revision: the SoapServer `typemap`
      (`OrderSoapTypes`) decodes `xsd:date`/`xsd:dateTime` request elements
      to `DateTimeImmutable` (`xsi:nil` → null) and serializes response
      date values back to the XSD lexical forms; DTO and `OrderData` date
      properties are `?DateTimeImmutable`, storage keeps the MySQL lexical
      forms (`Y-m-d`, `Y-m-d H:i:s`) via
      `OrderContract::normalizeValue()`. Unit tests for the converters and
      updated DTO tests; functional tests assert the response lexical
      forms. Verify: lint + full test run green.

- [x] 12. **Usual asserts on the DTOs.** Revision: the shared
      `OrderContract` callback rule set is replaced by per-property Symfony
      validator constraints on both request DTOs (`NotNull` on required /
      non-nullable columns, `Length`, `Range` — standard messages, faulted
      as "propertypath: message"; update completeness stays with the XSD
      gate). `OrderContract::FIELDS` is removed: `toRow()`/`toPatch()` map
      the DTO properties directly (the trimmed `OrderContract` keeps the
      stored-format mapping and server-managed column names; `toPatch()`
      excludes `id`), and the repository whitelist becomes `array_keys()`
      with an identifier-pattern guard. `OrderSoapTypes` gains an
      `xsd:double` typemap entry: numeric lexical forms decode to float,
      INF/-INF/NaN decode to null (like `xsi:nil`), responses serialize
      back to the XSD lexical forms. Unit, typemap and functional tests
      rewritten. Verify: lint + full test run green.
