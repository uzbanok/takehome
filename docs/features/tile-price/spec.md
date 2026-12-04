# Feature: tile-price

## Problem statement

Consumers of our REST API need the price of a tile product sold on tile.expert.
The price lives on product pages like
`https://tile.expert/it/tile/marca-corona/arteseta/a/k263-arteseta-camoscio-s000628660`,
which are not available as structured data. The app must expose an endpoint that,
given a factory, collection and article, fetches the corresponding tile.expert
product page, extracts the price in euros, and returns it as JSON.

## Confirmed requirements

- Endpoint: `GET /api/price` with query parameters `factory`, `collection`, `article`.
  - Example: `GET /api/price?factory=marca-corona&collection=arteseta&article=k263-arteseta-camoscio-s000628660`
- Success response — HTTP 200, JSON, exactly this shape:
  ```json
  {"price": 59.99, "factory": "marca-corona", "collection": "arteseta", "article": "k263-arteseta-camoscio-s000628660"}
  ```
  - `price` is a float in EUR (the page is always requested in the `/it/` locale).
- Target page URL is always built as `https://tile.expert/it/tile/<factory>/<collection>/a/<article>`.
- The page is fetched server-side with browser-like HTTP headers (User-Agent, Accept,
  Accept-Language, etc.) because tile.expert applies bot protection (plain requests
  receive HTTP 403).
- A product page shows the main unit price (per piece or per m²) plus secondary
  figures (per-box price, volume-discount tiers, struck-through market price).
  The returned `price` is the main unit price: the first `data-price-raw` price
  tag on the page. In particular, the JSON-LD `Product.offers.price` on real
  tile.expert pages holds the per-box price and must not win over it.
- Price parsing should be resilient to HTML layout changes and work from saved HTML
  fixtures during development: prefer structured sources first (JSON-LD `Product`
  schema, `itemprop="price"` meta/elements), then visible euro-amount patterns.
- Caching: parsed prices are cached per `factory/collection/article` for 1 hour
  (symfony/cache), so tile.expert is hit at most once per hour per article.
- Error responses — JSON with an `error` message and a meaningful HTTP status:
  - `400` — missing or invalid query parameters (e.g., empty or not slug-like values).
  - `404` — tile.expert responds that the product does not exist.
  - `502` — tile.expert is unreachable, blocks the request, or the price cannot be
    parsed from the page.
- Implementation follows the project global rules: idiomatic Symfony, attribute-based
  routing, DTO with validation, JSON responses.
- New dependencies allowed: `symfony/http-client`, `symfony/cache` (+ `symfony/dom-crawler`
  only if needed for parsing).

## Out of scope

- Currency conversion or non-EUR locales (`/it/` only).
- Any endpoint other than `GET /api/price`.
- Writing prices to a database or any persistence beyond the 1-hour cache.
- Authentication / API keys on the endpoint.
- Bypassing tile.expert bot protection with proxies, headless browsers or paid
  scraping services; if browser-like headers are still blocked, the endpoint
  returns `502` per the error contract above.
- Batch/multiple article requests.

## Acceptance criteria

1. `GET /api/price?factory=marca-corona&collection=arteseta&article=k263-arteseta-camoscio-s000628660`
   returns HTTP 200 with `{"price": <float>, "factory": "marca-corona", "collection": "arteseta", "article": "k263-arteseta-camoscio-s000628660"}`.
2. Same-price repeats within 1 hour are served from cache (single upstream fetch).
3. Missing or invalid `factory`/`collection`/`article` returns HTTP 400 with JSON `{"error": ...}`.
4. A product page that does not exist (tile.expert 404) returns HTTP 404 with JSON `{"error": ...}`.
5. Upstream failure or unparseable page returns HTTP 502 with JSON `{"error": ...}`.
6. A second factory/collection/article combination returns that product's correct price.
7. `bin/phpunit` passes (unit + functional tests with mocked HTTP responses).
8. `bin/sf cache:warmup && bin/composer lint:check` passes (PHPStan + PHP-CS-Fixer).
