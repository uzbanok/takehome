# Plan: openapi-spec

Ordered checklist of small implementation tasks; each task is independently verifiable.
Run `make openapi-lint` (Redocly CLI in Docker) after every task that touches `openapi.yaml`.

- [x] 1. Create a minimal valid `openapi.yaml` skeleton at the project root
      (`openapi: 3.1.0`, `info` with title/version, `servers` with the dev URL
      `http://127.0.0.1:8080`, empty `paths`).
      Verify: file exists, `git diff` review.

- [x] 2. Add the Dockerized lint wrapper: `bin/openapi-lint` (runs `redocly/cli`
      in a container mounting the repo root, linting `openapi.yaml`) and a
      `make openapi-lint` target with a `##` help comment.
      Verify: `make openapi-lint` passes against the skeleton.

- [x] 3. Add reusable error and order schemas under `components.schemas`:
      `Error` (`{"error": string}`) and `Order` (contract columns mirrored from
      the WSDL `<xsd:complexType name="Order">`).
      Verify: `make openapi-lint`.

- [x] 4. Document `GET /api/orders/{id}` (path parameter `id` integer `\d+`;
      200 → `Order`, 404 → `Error`).
      Verify: `make openapi-lint`.

- [x] 5. Document `GET /api/orders/grouped`: query parameters with defaults and
      ranges (page ≥ 1, perPage 1–100, year 1980–2100, month 1–12 requiring
      year), `GroupedStatsResponse` schema (`meta` with `groupBy` enum
      `year|month|day` + `data` items year/month/day/count), 400 → `Error`.
      Verify: `make openapi-lint`.

- [x] 6. Document `GET /api/orders/search`: query parameters (q required
      non-blank, limit 1–100 default 20, offset ≥ 0 default 0),
      `OrderHit` schema (order row + `score`), 400 → `Error`, 503 → `Error`.
      Verify: `make openapi-lint`.

- [x] 7. Document `GET /api/price`: required slug parameters
      (`factory`, `collection`, `article`, lowercase-slug pattern),
      `PriceResponse` schema, 400/404/502 → `Error`.
      Verify: `make openapi-lint`.

- [x] 8. Document the SOAP service as summary + WSDL pointer:
      `GET /api/orders/soap?wsdl` (serves WSDL, `text/xml`) and
      `POST /api/orders/soap` (document/literal wrapped `CreateOrder` /
      `UpdateOrder`, SOAP 1.1 + 1.2, one example envelope, fault semantics,
      pointer to `?wsdl` as authoritative contract).
      Verify: `make openapi-lint`.

- [x] 9. Final cross-check: parameter constraints and response shapes against
      controllers/DTOs/WSDL; run `make openapi-lint` and `bin/phpunit` to
      confirm nothing else broke.
      Verify: lint passes with zero errors, test suite green.

Amendment (user-requested after task 9):

- [x] 10. Configure the OpenAPI server URL/port via setup: move
      `openapi.yaml` to `openapi.yaml.template` (`{{APP_URL}}`/`{{WEB_PORT}}`
      placeholders), render `openapi.yaml` in `make setup` (gitignored, same
      flow as the WSDL template), guard `bin/openapi-lint` against a missing
      rendered file.
      Verify: `make setup` writes openapi.yaml, `make openapi-lint` passes.
