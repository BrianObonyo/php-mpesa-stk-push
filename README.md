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
- Docker Compose.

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

| Method | Endpoint | Purpose |
|---|---|---|
| `GET` | `/health` | Application health check |
| `POST` | `/api/v1/payments/stk-push` | Initiate an STK Push |
| `POST` | `/api/v1/mpesa/callback` | Receive Daraja callback |
| `GET` | `/api/v1/payments/{id}` | Retrieve payment status |

## Security notes

- Never commit `.env`, consumer keys, consumer secrets, or passkeys.
- Use Sandbox credentials and test data during development.
- Never collect or store a customer's M-Pesa PIN.
- Never mark a payment successful from the STK Push initiation response alone.
- Validate callback data, correlate it to a known checkout request, and prevent duplicate processing.
- A public HTTPS callback URL is required for Safaricom to reach a local development app; use a secure tunnelling tool for local testing.
- The sample Sandbox shortcode is a commonly used Daraja test value. Verify the current test credentials and parameters in the official portal.

## Security features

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
- Keys are global (the API has no accounts yet), so make them unguessable and unique per attempt.
- Set `STK_REQUIRE_IDEMPOTENCY_KEY=true` to reject requests that have no key.
- The key and request fingerprint are stored on the payment but never returned by `GET /payments/{id}`.

### Rate limiting

`POST /stk-push` is limited per client IP and per customer phone number. The phone limit stops anyone from spamming a customer with payment prompts.

| Variable | Default | Meaning |
|---|---|---|
| `RATE_LIMIT_ENABLED` | `true` | Master switch |
| `RATE_LIMIT_IP_MAX` / `RATE_LIMIT_IP_WINDOW` | `10` / `60` | Requests per IP per window (seconds) |
| `RATE_LIMIT_PHONE_MAX` / `RATE_LIMIT_PHONE_WINDOW` | `5` / `600` | Prompts per phone number per window (seconds) |
| `RATE_LIMIT_TRUST_PROXY` | `false` | Use the last `X-Forwarded-For` entry as the client IP |

- Over the limit returns `429` with a `Retry-After` header and `retry_after` in the body.
- Idempotent replays do not use up the per-phone limit.
- Counters live in MySQL (`rate_limits`), so limits are shared across workers and containers. Phone numbers and IPs are stored only as SHA-256 hashes. `bin/reconcile.php` purges old rows.
- Fixed windows allow a short burst of up to twice the limit around a window boundary.
- Behind a reverse proxy, every request looks like it comes from the proxy. Set `RATE_LIMIT_TRUST_PROXY=true` **only** when exactly one trusted proxy that appends to `X-Forwarded-For` sits in front of the app, otherwise clients can spoof their address.

## Upgrading an existing database

Fresh installs get everything from `database/schema.sql`. If your database already exists, run the migration **once**:

```bash
mysql -u <user> -p < database/migrations/001_idempotency_and_rate_limits.sql
```

It adds `payments.idempotency_key`, `payments.request_fingerprint` and the `rate_limits` table, and keeps existing payments untouched.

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
