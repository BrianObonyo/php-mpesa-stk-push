# Architecture

## Boundaries

- `Http`: request routing and HTTP controllers.
- `Services`: Daraja API orchestration and payment use cases.
- `Repositories`: persistence through PDO.
- `Domain`: payment states and business rules.
- `Config`: infrastructure configuration.
- `Support`: shared HTTP response utilities.

## Payment lifecycle (target)

`pending -> processing -> successful | failed | cancelled | expired`

The STK Push initiation response only confirms that Safaricom accepted or rejected the request. The final payment result is asynchronous and must be derived from the callback, with reconciliation through STK Query where appropriate.

## Callback safety (to implement)

1. Parse the callback body and validate its expected structure.
2. Identify the transaction using `CheckoutRequestID`.
3. Store each callback event with a unique event hash.
4. Apply the payment update in a database transaction.
5. Ignore duplicate events safely.
6. Never allow an unrelated callback to update a payment.
