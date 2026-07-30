# Paygate for Drupal Commerce

Accept cryptocurrency payments in [Drupal Commerce](https://drupalcommerce.org)
(Drupal 10/11, Commerce 2.x/3.x) via the **Paygate** off-site redirect gateway.

The customer is redirected to a hosted Paygate checkout page to pay. Payment
confirmation is driven by a **signed server-to-server webhook** — this is the
single source of truth, so the order updates even if the customer never returns
to the store.

## Requirements

- Drupal 10 or 11 (PHP 8.1+)
- Drupal Commerce with the `commerce_payment` submodule enabled
- A Paygate merchant account with an **API key** and a **webhook secret**

## Installation

### Manual

Copy the `paygate/` directory into `web/modules/custom/` (or `modules/custom/`):

```
web/modules/custom/paygate/
```

### Composer (if published)

```
composer require paygate/commerce-paygate
```

Then enable the module:

```
drush en paygate
```

or via **Extend** in the admin UI.

## Configuration

1. Go to **Commerce → Configuration → Payment gateways** (`/admin/commerce/config/payment-gateways`).
2. Click **Add payment gateway**.
3. Choose plugin **Paygate (Crypto)**.
4. Fill in:
   - **API key** — sent as the `X-Api-Key` header when creating checkouts.
   - **Webhook secret** — the shared secret used to verify the `X-Signature`
     HMAC on incoming webhooks.
   - **Base URL** — the Paygate API base, e.g. `https://paygate.love`
     (no trailing slash).
   - **Mode** — Test or Live (standard Commerce setting).
5. Save. The gateway is now selectable at checkout.

The webhook (notify) URL that you must configure on the Paygate side is the
standard Commerce notify route:

```
https://your-store.example/payment/notify/{gateway_machine_name}
```

It is also passed automatically to the API as `callback_url` on each checkout,
via `getNotifyUrl()`.

## Payment flow

1. At checkout the customer selects **Pay with cryptocurrency**.
2. `PaymentOffsiteForm` POSTs to `{base_url}/v1/checkouts` with the order amount,
   currency, order id, `callback_url` (webhook), `success_url` and `cancel_url`.
3. The customer is redirected (GET) to the returned `checkout_url`.
4. The customer pays. Paygate sends a signed webhook to the notify URL.
5. `onNotify()` verifies the signature and creates/completes the Commerce payment.
6. On return (`onReturn()`) the store shows a "waiting for confirmation" message;
   it does **not** confirm payment on its own.

## Request / response contract

Checkout creation — `POST {base_url}/v1/checkouts`, header `X-Api-Key`:

```json
{
  "amount": "12.34",
  "quote_currency": "USD",
  "order_id": "42",
  "callback_url": "https://store/payment/notify/paygate",
  "success_url": "https://store/checkout/42/payment/return",
  "cancel_url": "https://store/checkout/42/payment/cancel"
}
```

Expected response contains at least `checkout_url` (and optionally `invoice.id`).

Webhook — `POST {notify_url}`, header `X-Signature: <hex hmac_sha256(secret, raw_body)>`:

```json
{
  "invoice": { "id": "inv_abc", "order_id": "42", "status": "paid" }
}
```

## Status mapping

| Paygate status            | Commerce action                    |
|---------------------------|------------------------------------|
| `paid`, `overpaid`, `settled` | Create/complete payment (`completed`) |
| `underpaid`               | Log, order stays pending           |
| `expired`, `cancelled`    | Void payment if one exists (`voided`) |
| anything else             | Logged, no state change            |

Idempotency: a payment already in the `completed` state for the same
`remote_id` (Paygate invoice id) is acknowledged and skipped.

## Security

- Webhooks are authenticated with `hash_hmac('sha256', raw_body, secret)` and
  `hash_equals()`. Invalid or missing signatures return **HTTP 401**.
- The signature is computed over the **raw** request body, before JSON decoding.
- The webhook is the source of truth; the browser return is never trusted to
  mark an order paid.
- Serve the store over HTTPS so the API key and webhook are not exposed.

## Uncertainties / notes

- **API shape** (`/v1/checkouts` fields, `checkout_url`, webhook JSON) reflects
  the agreed Paygate contract; adjust field names if the live API differs.
- `payment_method_types` is set to `credit_card` because Commerce requires a
  concrete method type for off-site gateways; crypto is not modelled natively.
- `underpaid` currently only logs. If Paygate later settles the balance and
  re-sends `paid`/`settled`, that terminal event completes the payment.
- The `voided` state assumes a payment entity already exists; expiry/cancel of a
  never-created payment is a no-op (Commerce handles unpaid-order expiry).
