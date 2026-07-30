# Paygate payment adapter for BoxBilling

Accept cryptocurrency payments in [BoxBilling](https://github.com/boxbilling/boxbilling) via [Paygate](https://paygate.love) hosted checkout.

> Using FOSSBilling? Use the dedicated FOSSBilling adapter instead (`plugins/fossbilling/`).

## Installation

1. Copy `Paygate.php` into your BoxBilling installation:

   ```
   <boxbilling root>/bb-library/Payment/Adapter/Paygate.php
   ```

2. In the BoxBilling admin area go to **Configuration -> Payment gateways -> New payment gateway**, find **Paygate** and enable it.

3. Configure the gateway:

   | Setting      | Description                                                          |
   |--------------|----------------------------------------------------------------------|
   | `api_key`    | Your Paygate API key (sent as `X-Api-Key`). From the Paygate cabinet: Store -> Settings. |
   | `api_secret` | Your Paygate API secret. Used to verify webhook HMAC signatures.     |
   | `base_url`   | Paygate base URL. Leave default `https://paygate.love` unless instructed otherwise. |

4. In the Paygate cabinet, no extra webhook URL configuration is needed: the adapter passes its IPN URL as `callback_url` on every checkout.

## Payment flow

1. Client chooses Paygate on the invoice page. The adapter calls
   `POST {base_url}/v1/checkouts` with:

   ```json
   {
     "amount": "12.34",
     "quote_currency": "USD",
     "order_id": "<BoxBilling invoice id>",
     "callback_url": "<BoxBilling IPN url>?bb_invoice_id=<id>",
     "success_url": "<BoxBilling thank-you url>"
   }
   ```

2. The client is redirected to the returned `checkout_url` and pays in crypto.

3. Paygate calls back the IPN URL with a raw JSON body:

   ```json
   { "invoice": { "id": "...", "order_id": "...", "status": "paid" } }
   ```

   and an `X-Signature` header — hex HMAC-SHA256 of the raw body keyed with `api_secret`.

## Status mapping

| Paygate status                     | BoxBilling action                                          |
|------------------------------------|------------------------------------------------------------|
| `paid`, `overpaid`, `settled`      | Add funds to client balance, pay the invoice with credits |
| `underpaid`                        | **Not paid.** Transaction flagged with an error for manual review |
| `expired`, `cancelled`, `canceled` | Not paid; final status recorded on the transaction         |
| anything else (`pending`, ...)     | Recorded; waits for the next webhook                        |

## Security

- Webhook signature is verified with `hash_equals(hash_hmac('sha256', rawBody, api_secret), signature)`. On failure the adapter responds **401** and changes nothing.
- Idempotency: an invoice already in `paid` status is never paid again; additionally a duplicate check on `txn_id` guards against double-processed webhooks.
- Outbound API calls use cURL with `SSL_VERIFYPEER=true`, `SSL_VERIFYHOST=2`, 30 s timeout.
- Underpayments never mark an invoice paid.
