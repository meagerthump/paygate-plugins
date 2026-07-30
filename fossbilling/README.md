# Paygate payment adapter for FOSSBilling

Accept cryptocurrency payments in [FOSSBilling](https://fossbilling.org) via [Paygate](https://paygate.love).

The adapter is a thin wrapper over the Paygate hosted checkout: it creates a checkout, redirects the customer to the Paygate payment page, and marks the FOSSBilling invoice paid when a signed webhook arrives.

Requires FOSSBilling 0.6+ and PHP 8.1+.

## Installation

1. Copy `Paygate.php` into your FOSSBilling installation:

   ```
   <fossbilling-root>/library/Payment/Adapter/Paygate.php
   ```

   (In the source repository this path is `src/library/Payment/Adapter/`; in a deployed installation it is `library/Payment/Adapter/` relative to the web root.)

2. In the FOSSBilling admin panel go to **System -> Payment gateways -> New payment gateway**, find **Paygate** and enable it.

## Configuration

Get your credentials in the Paygate cabinet: **Store -> Settings**.

| Setting | Description |
|---|---|
| `API key` | Sent as `X-Api-Key` when creating checkouts |
| `API secret` | Used to verify the `X-Signature` HMAC on webhooks |
| `Paygate base URL` | Default `https://paygate.love`; change only if instructed |

No webhook URL needs to be configured on the Paygate side: the adapter passes its own callback URL (FOSSBilling's `ipn.php` notify URL) with every checkout it creates.

## How it works

| Step | Actor | What happens |
|---|---|---|
| 1 | Customer | Opens an unpaid invoice and selects Paygate |
| 2 | Adapter | `POST {base_url}/v1/checkouts` with amount (2 decimals), invoice currency, `order_id` = FOSSBilling invoice id, `callback_url`, `success_url` |
| 3 | Customer | Is redirected to the returned `checkout_url` and pays in crypto |
| 4 | Paygate | Sends a webhook (raw JSON body, `X-Signature` header) to the callback URL |
| 5 | Adapter | Verifies the HMAC signature, matches the invoice by `order_id`, applies the status mapping below |
| 6 | Customer | Returns to the thank-you page; the invoice is marked paid by the webhook (source of truth) |

## Status mapping

| Paygate status | FOSSBilling action |
|---|---|
| `paid`, `overpaid`, `settled` | Invoice marked paid (funds credited to client balance, invoice paid with credits; deposit invoices marked paid directly) |
| `underpaid` | Invoice is **not** paid; the transaction is left in `received` state with an error note for manual review |
| `expired`, `cancelled` | Nothing is paid; final gateway status recorded on the transaction |
| anything else (`pending`, ...) | Recorded, no action — a later webhook decides |

Idempotency: a repeated webhook for an already-paid invoice is a no-op (the adapter checks the invoice status and additionally claims the transaction for processing before crediting), so payments are never applied twice.

## Security

- Every webhook must carry `X-Signature: hex(hmac_sha256(rawBody, api_secret))`. The adapter recomputes the HMAC over the exact raw request body and compares with `hash_equals()`. Invalid or missing signature → HTTP 401, the transaction is not touched.
- Outgoing API calls use cURL with `CURLOPT_SSL_VERIFYPEER = true`, `CURLOPT_SSL_VERIFYHOST = 2` and a 30-second timeout.
- The API secret is stored as a password field in the gateway configuration.
