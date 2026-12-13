# Stress & Night 0 Testing

Real concurrency, out-of-order and crash-recovery behaviour must be exercised against a
**multi-worker** server. The local Windows `php artisan serve` / `php -S` uses a single
worker, so the `1500 ms` gap waits serialise and concurrency scenarios cannot pass there.

## Multi-worker stack (Docker)

PHP-FPM (one worker per open request) + Nginx + MySQL 8, defined in `docker-compose.yml`.

```bash
docker compose up -d --build
curl http://localhost:8000/health        # {"status":"ok"} once ready
```

Services:

- `app` — PHP 8.2 FPM, pool `pm = static`, `pm.max_children = 32`, `request_terminate_timeout = 30s`.
- `web` — Nginx reverse proxy (published on host port `8000`, `fastcgi_read_timeout 30s`).
- `db` — MySQL 8 on host port `3307` (internal `db:3306`).

Tune `pm.max_children` in `docker/php/php-fpm-pool.conf` to the host RAM. Each concurrent
`/decide` request (including a `1500 ms` gap wait) occupies one FPM worker.

## Running the harness

Run the commands **inside the `app` service** so DB access (`DB_HOST=db`) and the target
URL (`http://web`) line up with the server under test:

```bash
# Phase 7.1 — full Night 0 replay, every graded field, incl. the [4,3] wave
docker compose exec app php artisan night0:replay --base-url=http://web

# Phase 7.2 — concurrency / OOO / idempotency / recovery scenarios
docker compose exec app php artisan stress:run rush --base-url=http://web --reset
docker compose exec app php artisan stress:run multi-night --base-url=http://web --sessions=5 --count=30
docker compose exec app php artisan stress:run ooo --base-url=http://web
docker compose exec app php artisan stress:run dropped-late --base-url=http://web
docker compose exec app php artisan stress:run coalesce --base-url=http://web
docker compose exec app php artisan stress:run mismatch --base-url=http://web
docker compose exec app php artisan stress:run lease-recovery --base-url=http://web
```

`--reset` deletes all sessions first (use a dedicated database).

### Scenarios

| Scenario | Verifies |
| :--- | :--- |
| `rush` | 30 concurrent `TRANSFER`s on a 100k balance: exactly 10 approve, rest `INSUFFICIENT_FUNDS`, no negatives, all `< 8 s`. |
| `multi-night` | N sessions in parallel, independent outcomes, all `< 8 s`. |
| `ooo` | `[4,3]` and `[6,4,5,3]` waves process in strict `seq` order. |
| `dropped-late` | Missing `seq 3`: `seq 4` waits ~`gap_timeout_ms`; late `seq 3` (`+4 s`) → `409 STALE_SEQ`. |
| `coalesce` | Two identical concurrent duplicates while a predecessor is missing both return identical `200`. |
| `mismatch` | Altered replay → `409 PAYLOAD_MISMATCH`; a `400` does not consume the sequence. |
| `lease-recovery` | A crashed WAITING head (expired lease) is given up and the next event proceeds. |

`mismatch`, `dropped-late`, `lease-recovery`, `rush`, and `multi-night` also pass against a
single-worker server. `ooo`, `coalesce`, and the Night 0 `[4,3]` wave need concurrent workers —
use the Docker stack (above), or the multi-process fallback below.

### No-Docker fallback (multiple local processes)

Run several single-worker PHP servers against the same database and spread each concurrent
wave across them with `--peer-urls` (one URL per in-flight request, so a request that sleeps on
one worker is unblocked by a request running on another):

```powershell
# start four servers (separate shells) sharing one DB
php artisan serve --port=8011
php artisan serve --port=8012
php artisan serve --port=8013
php artisan serve --port=8014

$peers = "http://127.0.0.1:8012,http://127.0.0.1:8013,http://127.0.0.1:8014"
php artisan stress:run ooo      --base-url=http://127.0.0.1:8011 --peer-urls=$peers --reset
php artisan stress:run coalesce --base-url=http://127.0.0.1:8011 --peer-urls=$peers
php artisan night0:replay       --base-url=http://127.0.0.1:8011 --peer-urls=$peers
```

The total number of URLs (`--base-url` + `--peer-urls`) must be at least the largest wave
size — 4 for `[6,4,5,3]`, 2 for `[4,3]` and `coalesce`. In production pass only `--base-url`;
Nginx + PHP-FPM supplies the workers.

## Tunables

Configured in `config/nightwatch.php` (env overrides):

- `NIGHTWATCH_LEASE_TTL_MS` (default `15000`) — how long a WAITING row is owned before a
  crashed worker's row can be taken over / given up. Keep it above the 8 s request budget.
- `NIGHTWATCH_DEADLOCK_RETRIES` (default `3`) — bounded retry for deadlock / lock-wait errors.
- `NIGHTWATCH_POLL_MIN_US` / `NIGHTWATCH_POLL_MAX_US` — gap-wait poll jitter.
