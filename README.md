# PHP M-Pesa STK Push

A modular PHP payment integration using Safaricom Daraja API for M-Pesa STK Push, OAuth authentication, asynchronous callback processing, transaction management, and MySQL persistence.

## Engineering goals

- Separate HTTP controllers, application services, domain logic, and persistence.
- Keep Daraja credentials server-side and outside version control.
- Treat STK Push as asynchronous: an accepted request is not proof of payment.
- Make callback processing idempotent and safe against duplicate delivery.
- Persist transaction state and provider references for reconciliation.
- Test business logic without calling Safaricom.

## Stack

- PHP 8.2+
- MySQL 8
- PDO
- Safaricom Daraja API (Sandbox for development)
- Composer, PHPUnit, PHPStan, PHP-CS-Fixer
- Docker Compose

## Quick start (Docker)

1. Copy the environment template:

   ```bash
   cp .env.example .env
   ```

   On Windows PowerShell:

   ```powershell
   Copy-Item .env.example .env
   ```

2. Edit `.env`. Keep Daraja credentials as placeholders until you create a Sandbox app in the [Daraja Developer Portal](https://developer.safaricom.co.ke/).

3. Start the application:

   ```bash
   docker compose up --build
   ```

4. Open `http://localhost:8080/`.

5. Create an API key for your application (shown once, so store it):

   ```bash
   docker compose exec app php bin/clients.php create "My Shop"
   ```

   Every request to the payment endpoints must send it as `Authorization: Bearer <key>`. For quick local experiments only, you can set `API_AUTH_REQUIRED=false` in `.env`.

The database schema is loaded on first initialization of the MySQL volume. If you change the initial schema after the volume has already been created, apply the SQL manually or recreate the local volume (this deletes local database data).

## Local XAMPP setup

1. Place the repository in `C:\xampp\htdocs\php-mpesa-stk-push`.
2. Enable `curl` and `pdo_mysql` in the PHP configuration.
3. Create a MySQL database named `mpesa_stk_push` and import `database/schema.sql`.
4. Copy `.env.example` to `.env`, then change `DB_HOST` to `127.0.0.1`, `DB_USERNAME` to your local MySQL user, and `DB_PASSWORD` to your local MySQL password.
5. Run `composer install`.
6. Configure Apache so the document root points to the repository's `public/` directory. Do not expose `src/`, `config/`, `database/`, or `.env` publicly.

## Quality checks

```bash
composer test
composer analyse
composer format:check
```

## API

| Method | Endpoint | Auth | Purpose |
|---|---|---|---|
| `GET` | `/health` | none | Application health check |
| `POST` | `/api/v1/payments/stk-push` | API key | Initiate an STK Push |
| `GET` | `/api/v1/payments/{id}` | API key | Retrieve the status of **your own** payment |
| `POST` | `/api/v1/mpesa/callback/{secret}` | URL secret | Receive Daraja callback (called by Safaricom, not by you) |

## Security notes

- Never commit `.env`, consumer keys, consumer secrets, or passkeys.
- Use Sandbox credentials and test data during development.
- Never collect or store a customer's M-Pesa PIN.
- Never mark a payment successful from the STK Push initiation response alone.
- Validate callback data, correlate it to a known checkout request, and prevent duplicate processing.
- A public HTTPS callback URL is required for Safaricom to reach a local development app; use a secure tunnelling tool for local testing.
- The sample Sandbox shortcode is a commonly used Daraja test value. Verify the current test credentials and parameters in the official portal.

## Security features

### API authentication

Every integrating application gets its own API key. Without one, `POST /stk-push` and `GET /payments/{id}` return `401`.

```bash
php bin/clients.php create "My Shop"      # prints the key ONCE
php bin/clients.php list                  # clients, status, last used (never keys)
php bin/clients.php revoke <id|prefix>    # disables a key immediately
```

```bash
curl -X POST http://localhost:8080/api/v1/payments/stk-push \
  -H 'Authorization: Bearer mpk_1a2b3c4d_<48 hex characters>' \
  -H 'Content-Type: application/json' \
  -d '{"phone":"0712345678","amount":100}'
```

- Keys look like `mpk_<8 hex>_<48 hex>`: 192 bits of randomness. Only a SHA-256 hash is stored, so a database leak does not expose working keys, and a lost key cannot be recovered (create a new one and revoke the old one).
- **Each payment belongs to the client that created it.** `GET /payments/{id}` answers `404` for another client's payment, identical to a payment that does not exist, so nobody can probe for IDs.
- **Idempotency keys are per client:** two clients can use the same `Idempotency-Key` without seeing each other's results.
- Per-client rate limit (default 60 requests a minute) is separate from the per-IP and per-phone limits below.
- **Guessing keys gets an IP blocked:** after `RATE_LIMIT_AUTHFAIL_MAX` failed attempts (default 10 per 5 minutes) that IP receives `429`. Clients with valid keys are not affected by someone else's failures.
- A missing, malformed, unknown or revoked key all give the same `401`, so callers cannot tell which. Failures are logged with the key's public prefix only, never the key.
- The callback route does not use API keys (Safaricom cannot send one); it is protected by the secret URL below.
- `API_AUTH_REQUIRED` defaults to `true`. Set it to `false` **only** for local development; payments created that way belong to no client.
- On Apache the `Authorization` header is forwarded by `public/.htaccess`. With PHP-FPM behind Nginx, make sure `fastcgi_param HTTP_AUTHORIZATION $http_authorization;` is set.

### Callback secret

Safaricom does not sign STK callbacks, so anyone who finds your callback URL could post a fake "payment successful". Protect it with a secret path segment:

```bash
php -r 'echo bin2hex(random_bytes(24));'      # generate a secret
```

```env
DARAJA_CALLBACK_SECRET=<the generated value>
DARAJA_CALLBACK_URL=https://your-host/api/v1/mpesa/callback/<the generated value>
```

- With a secret set, `POST /api/v1/mpesa/callback/{secret}` is the only accepted callback route. The bare route and wrong secrets return `404`, and the rejection is logged without the supplied value.
- The secret needs at least 24 characters of `A-Z a-z 0-9 _ -`.
- `POST /stk-push` refuses to run if `DARAJA_CALLBACK_URL` does not end with the secret, so a mismatch cannot silently drop callbacks.
- Treat the secret like a password: do not commit it or log full callback URLs. Rotating it means updating both variables; callbacks for in-flight payments sent to the old URL will be rejected, and `bin/reconcile.php` settles those.
- With no secret configured, the bare route keeps working (convenient for local development). Always set one in production.

### Idempotency keys

Send an `Idempotency-Key` header with `POST /api/v1/payments/stk-push` so network retries never prompt a customer twice:

```bash
curl -X POST http://localhost:8080/api/v1/payments/stk-push \
  -H 'Authorization: Bearer <your API key>' \
  -H 'Content-Type: application/json' \
  -H 'Idempotency-Key: order-1234-attempt-1' \
  -d '{"phone":"0712345678","amount":100}'
```

| Situation | Response |
|---|---|
| New key | `202` and the normal result |
| Same key, same request | `200` with `Idempotent-Replayed: true` and the stored result (`payment_id`, `status`, checkout IDs). Daraja is **not** called again |
| Same key, different phone/amount/reference | `422` |
| Same key while the first request is still being processed | `409` |
| Same key after the first attempt `failed` | `200` replaying `status: failed`. Use a **new key** to retry |

- Keys are 8-128 characters: letters, digits, `_ . : -`. Use a UUID or `<order>-<attempt>`.
- Keys are scoped to the calling API client, so you only need them to be unique within your own application. Use a UUID or `<order>-<attempt>`.
- Set `STK_REQUIRE_IDEMPOTENCY_KEY=true` to reject requests that have no key.
- The key and request fingerprint are stored on the payment but never returned by `GET /payments/{id}`.

### Rate limiting

Payment endpoints are limited per IP and per API client, and `POST /stk-push` is also limited per customer phone number (across all clients). The phone limit stops anyone from spamming a customer with payment prompts.

| Variable | Default | Meaning |
|---|---|---|
| `RATE_LIMIT_ENABLED` | `true` | Master switch |
| `RATE_LIMIT_IP_MAX` / `RATE_LIMIT_IP_WINDOW` | `10` / `60` | Requests per IP per window (seconds) |
| `RATE_LIMIT_PHONE_MAX` / `RATE_LIMIT_PHONE_WINDOW` | `5` / `600` | Prompts per phone number per window (seconds) |
| `RATE_LIMIT_CLIENT_MAX` / `RATE_LIMIT_CLIENT_WINDOW` | `60` / `60` | Requests per API client per window (seconds) |
| `RATE_LIMIT_AUTHFAIL_MAX` / `RATE_LIMIT_AUTHFAIL_WINDOW` | `10` / `300` | Failed authentications allowed per IP per window (seconds) |
| `RATE_LIMIT_TRUST_PROXY` | `false` | Use the last `X-Forwarded-For` entry as the client IP |

- Over the limit returns `429` with a `Retry-After` header and `retry_after` in the body.
- Idempotent replays do not use up the per-phone limit.
- Counters live in MySQL (`rate_limits`), so limits are shared across workers and containers. Phone numbers and IPs are stored only as SHA-256 hashes. `bin/reconcile.php` purges old rows.
- Fixed windows allow a short burst of up to twice the limit around a window boundary.
- Behind a reverse proxy, every request looks like it comes from the proxy. Set `RATE_LIMIT_TRUST_PROXY=true` **only** when exactly one trusted proxy that appends to `X-Forwarded-For` sits in front of the app, otherwise clients can spoof their address.

## Upgrading an existing database

Fresh installs get everything from `database/schema.sql`. Existing databases need the migrations **in order, once each** (skip any you already ran):

```bash
mysql -u <user> -p < database/migrations/001_idempotency_and_rate_limits.sql
mysql -u <user> -p < database/migrations/002_api_clients.sql
```

- `001` adds idempotency keys and the `rate_limits` table.
- `002` adds `api_clients`, links payments to the client that made them, and makes idempotency keys unique **per client**. Existing payments and keys keep working.

**Before deploying the authentication code**, create a key for each application that calls the API (`php bin/clients.php create "<name>"`) and give it to that application; otherwise its requests will start returning `401`.

Payments created before authentication have no owner, so no client can read them through the API. To hand them to a client, run once (use the client's id from `php bin/clients.php list`):

```sql
UPDATE payments SET client_id = <client id> WHERE client_id IS NULL;
```

## Reconciling stuck payments

If a callback never arrives (network issue, server down), a payment stays `processing`. `bin/reconcile.php` asks Daraja for the result using STK Query and applies it with the same rules as callbacks.

```bash
php bin/reconcile.php --dry-run        # show what would change, write nothing
php bin/reconcile.php                  # reconcile payments older than 3 minutes
php bin/reconcile.php --older-than=5 --limit=100
composer reconcile                     # same as php bin/reconcile.php
docker compose exec app php bin/reconcile.php
```

Run it every minute from cron:

```cron
* * * * * cd /path/to/project && php bin/reconcile.php >> var/log/reconcile.log 2>&1
```

- Only payments in `processing` with a checkout request ID are queried; final payments are never touched.
- While the customer is still deciding, Daraja answers the query with an error. That is treated as "still pending", not as a failure.
- A `pending` payment that never reached Daraja (for example the process died mid-request) is marked `failed` after `--abandon-after` minutes (default 30).
- A result confirmed through STK Query has no receipt number. If the callback arrives later, it fills in the receipt and date without changing the status.
- Overlapping runs are prevented with a lock file (`var/reconcile.lock`).
- Exit codes: `0` ok, `1` errors while reconciling, `2` invalid usage.
- Defaults come from `RECONCILE_AFTER_MINUTES`, `RECONCILE_BATCH_SIZE` and `RECONCILE_ABANDON_AFTER_MINUTES`.

There is deliberately no public HTTP endpoint for this: the API has no authentication yet, and an open endpoint that triggers Daraja calls could be abused.

## Behaviour notes

- `GET /payments/{id}` no longer returns internal columns (`id`, `client_id`, idempotency fields).
- Amounts must be whole shillings (e.g. `100`, `"100"`, `100.00`); fractions are rejected. The upper limit is `DARAJA_MAX_AMOUNT` (default `250000`).
- `DARAJA_CALLBACK_URL` must be a public HTTPS URL.
- If Daraja rejects or fails an STK Push request, the payment is stored as `failed` and the API returns `502`.
- Daraja `ResultCode` `1032` becomes `cancelled`, `1037` becomes `expired`, other non-zero codes become `failed`.
- The Daraja timestamp is generated in `Africa/Nairobi` time.

## Continuous integration

`.github/workflows/ci.yml` runs on every push to `main` and on every pull request, for PHP 8.2, 8.3 and 8.4 against a MySQL 8.4 service:

1. `composer validate --strict`
2. `composer format:check`
3. `composer analyse` (PHPStan level 8)
4. `composer test`: unit **and** database integration tests
5. a smoke run of `bin/reconcile.php --dry-run` against the real schema

CI sets `REQUIRE_TEST_DB=1`, so an unreachable database fails the build instead of silently skipping the integration tests. Locally, without that variable, they are skipped when no test database exists.

A separate, non-blocking `Dependency audit` job runs `composer audit`. `.github/dependabot.yml` opens weekly update pull requests for Composer packages and GitHub Actions.

To make CI a merge requirement, enable branch protection on `main` and require the three `PHP 8.x` checks.

## Integration tests

`tests/Integration` needs a MySQL/MariaDB test database and is skipped automatically when none is reachable. Configure with `TEST_DB_HOST`, `TEST_DB_PORT`, `TEST_DB_USER`, `TEST_DB_PASSWORD` and `TEST_DB_NAME` (defaults: `127.0.0.1`, `3306`, `mpesa_test`, `mpesa_test`, `mpesa_stk_push_test`). The test user needs permission to create the test database.

## Logging

Unexpected errors are written to `var/log/app.log` (git-ignored). API responses never expose internal error details; check the log instead. Secrets, tokens and passkeys must never be logged.

## License

Apache License 2.0. See [LICENSE](LICENSE).
