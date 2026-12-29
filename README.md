# Symfony Redis Cache + Rate Limit

A product catalog API in Symfony 7.4 that shows the two protections every
public API ends up needing: a cache in front of the database, and a rate
limit in front of the clients.

- **Read-through cache with tags.** `GET /api/products` and
  `GET /api/products/{id}` are cached for 60s (configurable) under the
  `products` tag. Every write (create, price update, delete) invalidates the
  tag, so the next read is a fresh `MISS` — no stale prices, no manual key
  tracking.
- **Observable hit/miss.** Responses carry `X-Cache: HIT|MISS` and
  `X-Response-Time-Ms`; `GET /api/stats` reports hit/miss counters, the TTL
  and which cache adapter is active.
- **Per-client rate limiting.** Symfony RateLimiter, fixed window, 30
  requests/minute per `X-Api-Key` (falling back to client IP). Every catalog
  response carries `X-RateLimit-Limit`, `X-RateLimit-Remaining` and
  `X-RateLimit-Reset`; over the limit the API answers `429` with
  `Retry-After` instead of doing the work.
- **Demo UI** at `/`: load the catalog, watch MISS turn into HIT, add a
  product to invalidate, then burst 35 requests and watch the 429s arrive.

## Redis, honestly

The cache and rate-limiter pools are built by `App\Cache\CachePoolFactory`.
Set `REDIS_DSN=redis://127.0.0.1:6379` and both pools run on Redis through
Symfony Cache's `RedisAdapter`. Leave it empty and they fall back to the
filesystem adapter, so the project runs anywhere with zero infrastructure.
TTL, tag invalidation and limiter behaviour are identical either way — only
the storage changes. The demo and the test suite in this repo ran on the
filesystem fallback (no Redis server was available in the dev environment);
`/api/stats` always reports which adapter is actually active. In production
with more than one instance, Redis is the right choice: the filesystem
fallback is per-machine, so limits and cache would not be shared.

One more demo shortcut, also explicit: cache misses sleep
`CATALOG_MISS_DELAY_MS` (default 90ms) to simulate a slow origin query, so
the HIT/MISS time difference is visible in the UI. Set it to `0` to measure
the real database.

## Run it

```bash
cp .env.example .env
composer install
php bin/console app:seed        # 12 products, cache + counters reset
php -S 127.0.0.1:8105 -t public
# open http://127.0.0.1:8105
```

With Redis: `REDIS_DSN=redis://127.0.0.1:6379 php -S 127.0.0.1:8105 -t public`
(requires the `redis` PHP extension or Predis).

## API

| Method | Path | Notes |
|---|---|---|
| GET | `/api/products?category=` | cached list, `X-Cache` header |
| GET | `/api/products/{id}` | cached item, 404 when missing |
| POST | `/api/products` | 201, invalidates cache; 422 validation, 409 duplicate SKU |
| PATCH | `/api/products/{id}` | `{"priceCents": …}`, invalidates cache |
| DELETE | `/api/products/{id}` | invalidates cache |
| POST | `/api/cache/invalidate` | manual tag invalidation |
| GET | `/api/stats` | hits, misses, TTL, adapter, limit |

Rate limiting applies to `/api/products*`. Configuration via `.env`:
`REDIS_DSN`, `CACHE_TTL`, `RATE_LIMIT`, `CATALOG_MISS_DELAY_MS`,
`DATABASE_URL` (SQLite by default, any Doctrine DSN works).

## Tests

11 functional tests, 45 assertions, real database, limit lowered to
5/minute in the test env: MISS→HIT, per-category cache entries, write and
price-update invalidation (no stale price), manual invalidation, stats
counters, rate-limit headers counting down, `429` + `Retry-After`, per-key
isolation, 422/404/409. CI on GitHub Actions.

```bash
php vendor/bin/phpunit
```

## Limits of this demo

Fixed-window limiting allows bursts at window edges (a sliding window or
token bucket smooths that); counters are read-modify-write, fine for a demo,
not for exact accounting under concurrency; there is no authentication —
the API key only identifies the client for limiting. Those are the next
steps, not hidden surprises.
