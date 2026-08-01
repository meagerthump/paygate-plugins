# Paygate — Crypto Payments for ClientExec

Accept cryptocurrency payments in [ClientExec](https://www.clientexec.com) via the
Paygate hosted checkout (https://paygate.love). Thin adapter — no external
dependencies, no crypto handled locally: the customer is redirected to a hosted
checkout page and the invoice is marked paid by a signed webhook.

## Installation

1. Copy the `paygate/` folder into your ClientExec installation at:

   ```
   <clientexec root>/plugins/gateways/paygate/
   ```

   Resulting files:

   ```
   plugins/gateways/paygate/PluginPaygate.php
   plugins/gateways/paygate/PluginPaygateCallback.php
   plugins/gateways/paygate/callback.php
   ```

2. In the ClientExec admin area go to **Settings → Plugins → Payment Processors**,
   find **Paygate** and enable it.

## Configuration

| Setting | Description |
| --- | --- |
| API Base URL | Paygate API base URL. Default `https://paygate.love` — leave as is unless instructed. |
| API Key | Your Paygate API key (Paygate cabinet → Settings → API). |
| API Secret | Your Paygate API secret. Used to verify webhook signatures — required. |
| Signup Name | Label customers see at checkout, e.g. `Crypto (Paygate)`. |

## Webhook URL

The plugin passes its callback URL automatically when creating each checkout:

```
https://<your-clientexec-domain>/plugins/gateways/paygate/callback.php
```

No manual webhook registration is needed, but make sure this URL is reachable
from the internet over HTTPS.

## How it works

- On payment, the plugin calls `POST /v1/checkouts` with the invoice amount,
  currency and callback/return URLs, then redirects the customer to the returned
  `checkout_url`.
- Paygate notifies the callback with an HMAC-SHA256 signature in the
  `X-Signature` header. The signature is verified (constant-time) before any
  action is taken.
- Statuses `paid`, `overpaid`, `settled` record the payment against the invoice.
  `underpaid` is logged for manual review. `expired`/`cancelled` are logged only —
  a paid invoice is never downgraded.

## Notes

- Refunds are not supported (crypto payments are push payments).
- Recurring/auto-payments are not supported.
- Order IDs are prefixed with your ClientExec hostname, so multiple installs can
  safely share one Paygate account.
