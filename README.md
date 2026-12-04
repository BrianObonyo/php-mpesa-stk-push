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

## Integration tests

`tests/Integration` needs a MySQL/MariaDB test database and is skipped automatically when none is reachable. Configure with `TEST_DB_HOST`, `TEST_DB_PORT`, `TEST_DB_USER`, `TEST_DB_PASSWORD` and `TEST_DB_NAME` (defaults: `127.0.0.1`, `3306`, `mpesa_test`, `mpesa_test`, `mpesa_stk_push_test`). The test user needs permission to create the test database.

## Logging

Unexpected errors are written to `var/log/app.log` (git-ignored). API responses never expose internal error details; check the log instead. Secrets, tokens and passkeys must never be logged.

## License

Apache License 2.0. See [LICENSE](LICENSE).
