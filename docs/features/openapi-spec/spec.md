# Feature: openapi-spec

## Problem statement

The project exposes a REST API (order lookup, grouped statistics, order search, price
lookup) and a SOAP service (order create/update), but there is no single machine-readable
description of this API surface. Consumers cannot generate clients, review contracts, or
import the API into tooling (Redoc, Postman, code generators) without reading the PHP
source and the WSDL by hand. A single OpenAPI document gives one authoritative,
lint-checked overview of every endpoint and its schemas.

## Confirmed requirements

- File: `openapi.yaml` at the project root (the "takehome folder"), OpenAPI version **3.1.0**, YAML format.
- Scope: all 4 REST endpoints and the SOAP endpoint.

### REST endpoints (full documentation)

| Endpoint | Parameters | Responses |
| --- | --- | --- |
| `GET /api/orders/{id}` | `id` path, integer (`\d+`) | 200 full order row (`Order` schema); 404 `Error` |
| `GET /api/orders/grouped` | `page` (int ≥ 1, default 1), `perPage` (int 1–100, default 20), `year` (int 1980–2100), `month` (int 1–12, requires `year`) | 200 `GroupedStatsResponse` (`meta` + `data`); 400 `Error` |
| `GET /api/orders/search` | `q` (required, non-blank), `limit` (int 1–100, default 20), `offset` (int ≥ 0, default 0) | 200 list of `OrderHit` (full order row + `score`); 400 `Error`; 503 `Error` (search unavailable) |
| `GET /api/price` | `factory`, `collection`, `article` — required lowercase slugs (`[a-z0-9-]` pattern) | 200 `PriceResponse`; 400 `Error`; 404 `Error` (product not found); 502 `Error` (scraping failed) |

- Error contract: every REST error response uses the `{"error": string}` shape (one reusable `Error` schema), matching `JsonHttpExceptionListener`.
- Schemas live under `components.schemas`: `Order` (contract columns per the WSDL `<xsd:complexType name="Order">`), `OrderHit`, `GroupedStatsResponse` with `meta` (page, perPage, totalItems, totalPages, `groupBy` enum `year|month|day`) and `data` items (year, count, plus month/day as the level requires), `PriceResponse`, `Error`.
- All parameters documented with types, defaults, ranges and patterns taken from the DTO validation constraints.

### SOAP endpoint (summary + WSDL pointer)

- `GET /api/orders/soap?wsdl` — serves the WSDL (`text/xml`), documented with a pointer to it as the authoritative contract.
- `POST /api/orders/soap` — documented as a summary: document/literal wrapped operations `CreateOrder` and `UpdateOrder`, SOAP 1.1 and 1.2, one example envelope, fault semantics (client fault → HTTP 200 fault envelope, server fault → HTTP 500), pointer to `?wsdl` for the full field-by-field schema. No XML schemas in OpenAPI.

### Tooling

- Lint check via **Redocly CLI running in a Docker container** (host stays Docker-only): new `bin/openapi-lint` wrapper and `make openapi-lint` target.
- `info.title`/`info.version` describe the API; `servers` lists the dev default `http://127.0.0.1:8080` (configurable via `WEB_PORT`), documented as such.

## Out of scope

- Field-by-field XML schemas for SOAP requests/responses in OpenAPI (the WSDL remains the authoritative SOAP contract).
- Serving the OpenAPI document from the application, Swagger UI, client code generation, contract tests asserting responses against the spec.
- Any runtime/application code changes — this feature only adds documentation and a lint tooling target.
- Authentication/authorization (the API has none).
- CI pipeline changes beyond the make target.

## Acceptance criteria

- `openapi.yaml` exists at the project root and passes `make openapi-lint` (Redocly in Docker) with zero errors on a host that has only Docker.
- All 4 REST endpoints and both SOAP paths (`GET ?wsdl`, `POST`) are described, including every documented response status.
- All schema `$ref` references resolve (lint passes).
- Parameter constraints in the document match the DTO validation constraints in `app/src/Api/*/Dto/*` and route requirements.
- Existing test suite (`bin/phpunit`) still passes; no application behavior changes.
