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

## Logging

Unexpected errors are written to `var/log/app.log` (git-ignored). API responses never expose internal error details; check the log instead. Secrets, tokens and passkeys must never be logged.

## License

Apache License 2.0. See [LICENSE](LICENSE).
