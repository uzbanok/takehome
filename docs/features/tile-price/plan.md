# Plan: tile-price

Ordered checklist. Each task is independently verifiable (test/build).

- [x] 1. Add dependencies: `symfony/http-client`, `symfony/cache` (+ `symfony/dom-crawler` if needed for parsing).
      Verify: `bin/composer install` succeeds, `bin/composer lint:check` still passes.
- [x] 2. Create `App\Api\Price\Dto\PriceRequest` query DTO with validation constraints
      (`NotBlank`, slug-format regex on `factory`, `collection`, `article`).
      Verify: unit test — valid DTO passes; blank/malformed values raise validation errors (400 case).
- [x] 3. Create `App\Api\Price\Scraper\TileExpertPriceScraper`:
      builds `https://tile.expert/it/tile/<factory>/<collection>/a/<article>`,
      fetches via Symfony HttpClient with browser-like headers.
      Verify: unit test with `MockHttpClient` — correct URL, headers sent, upstream 404 mapped to a not-found result, network error mapped to a failure result.
- [ ] 4. Implement price extraction from HTML in the scraper (JSON-LD `Product` price →
      `itemprop="price"` → visible `€` amount fallback), based on saved HTML fixtures.
      Verify: unit tests against fixture HTML files (success fixture, no-price fixture, malformed HTML).
- [ ] 5. Add 1-hour caching around scraping (symfony/cache, cache key per factory/collection/article).
      Verify: unit test — second call within TTL is served from cache without a second HTTP call.
- [ ] 6. Create `App\Api\Price\Controller\PriceController` with attribute route `GET /api/price`,
      DTO validation, JSON response `{"price", "factory", "collection", "article"}`;
      map validation → 400, not found → 404, scraper failure → 502 (JSON `{"error": ...}`).
      Verify: functional tests (`App\Tests`) with mocked HTTP: 200 happy path, 400, 404, 502.
- [ ] 7. Full verification: `bin/phpunit` (all tests green), `bin/sf cache:warmup` +
      `bin/composer lint:check` (PHPStan + PHP-CS-Fixer clean).
      Commit: `feat(tile-price): add price endpoint scraping tile.expert`.
