# Architecture

## Boundaries

- `Http`: request routing and HTTP controllers.
- `Services`: Daraja API orchestration and payment use cases.
- `Repositories`: persistence through PDO.
- `Domain`: payment states and business rules.
- `Config`: infrastructure configuration.
- `Support`: shared HTTP response utilities.

## Payment lifecycle

`pending -> processing -> successful | failed | cancelled | expired`

The STK Push initiation response only confirms that Safaricom accepted or rejected the request. The final payment result is asynchronous and must be derived from the callback, with reconciliation through STK Query where appropriate.

## Callback safety

1. Parse the callback body and validate its expected structure.
2. Identify the transaction using `CheckoutRequestID`.
3. Store each callback event with a unique event hash (duplicates are ignored).
4. Apply the payment update in a database transaction.
5. Never allow an unrelated callback to update a payment.
6. Never overwrite a `successful` payment with a later result.

### Result codes

| ResultCode | Payment status |
|---|---|
| `0` | `successful` |
| `1032` | `cancelled` (customer cancelled the prompt) |
| `1037` | `expired` (prompt timed out) |
| anything else | `failed` |

### Callback arriving before the STK response is stored

A callback can reach the server before the checkout request ID has been saved on the payment. Such events are stored **unprocessed** (`processed_at IS NULL`). As soon as `setCheckoutRequest()` links the IDs, it applies any stored callbacks, so the final status is the same whichever request wins the race.

## Request protection

- **API authentication:** `RequestGuard` runs for every payment endpoint: per-IP rate limit, then `ApiAuthenticator` (Bearer key, SHA-256 hash compared in constant time, revoked keys rejected), then a per-client rate limit. Payments store `client_id`; `ApiClient::owns()` decides visibility, and a foreign payment answers exactly like a missing one. Failed attempts are throttled per IP in the `authfail` bucket so keys cannot be brute-forced, and valid keys are never affected by that bucket.
- **Callback secret:** the callback route is `/api/v1/mpesa/callback/{secret}`, compared in constant time (`hash_equals`). Unauthorized callers get a plain `404`.
- **Idempotency:** uniqueness is enforced per client by a stored generated column `idempotency_scope` = `<client id or 0>:<key>` with a `UNIQUE` index. `StkPushService` looks the key up first (replay), and if two identical requests race, the database rejects the second insert, which is then answered as a replay or `409`. A fingerprint of the normalized phone, amount and account reference detects key reuse with a different request.
- **Rate limiting:** `RateLimiter` keeps a fixed-window counter per hashed bucket in `rate_limits` using one atomic `INSERT ... ON DUPLICATE KEY UPDATE`. The IP limit runs before the body is parsed; the phone limit runs after validation and after the idempotency lookup, so invalid requests and replays do not use it up.

## Reconciliation

`PaymentReconciliationService` (run through `bin/reconcile.php`) settles payments whose callback never arrived. It selects `processing` payments untouched for N minutes, calls STK Query, and applies the `ResultCode` through the same repository method used for callbacks, so status mapping and the "never overwrite successful" rule are shared. Daraja's "transaction is being processed" error is treated as still pending. `pending` payments with no checkout request ID are failed after a grace period.

## Initiation failures

`StkPushService::initiate()` validates input and configuration (shortcode, passkey, HTTPS callback URL, whole-shilling amount up to `DARAJA_MAX_AMOUNT`) before creating the payment row. If Daraja errors or rejects the request, the payment is marked `failed` rather than left `pending`.

## HTTP client

All Daraja calls go through `App\Services\DarajaHttpClient`. Services accept an optional `httpRequest` callable so tests never hit the network.
