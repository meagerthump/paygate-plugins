# Paygate — Crypto Payments, module for WISECP

Accept Bitcoin, USDT and other cryptocurrencies in [WISECP](https://wisecp.com)
via [Paygate](https://paygate.love) hosted checkout. Thin adapter, no external
dependencies — plain PHP + cURL.

Third-party (redirect) payment method: the module creates a checkout through the
Paygate API, redirects the customer to the hosted payment page, and Paygate's
signed webhook marks the WISECP invoice paid.

## Requirements

- WISECP (any recent version; module follows the official `PaymentGatewayModule`
  third-party method structure)
- PHP with cURL
- A Paygate account: API Key + API Secret (Paygate cabinet → Settings → API)

## Installation

1. Copy the module directory into your WISECP root so it lands at:

   ```
   <wisecp-root>/coremio/modules/Payment/Paygate/
       Paygate.php
       config.php
       lang/en.php
   ```

   i.e. from this repo: `cp -r paygate/coremio <wisecp-root>/`

2. In WISECP admin go to **Settings → Payment Gateways**, find
   **Paygate — Crypto Payments** and enable it.

3. Configure:

   | Field        | Value                                                        |
   |--------------|--------------------------------------------------------------|
   | API Base URL | `https://paygate.love` (leave default unless instructed)     |
   | API Key      | from Paygate cabinet → Settings → API                        |
   | API Secret   | from Paygate cabinet → Settings → API (verifies webhooks)    |

## Webhook URL

No manual webhook setup is needed: the module passes WISECP's per-checkout
callback URL (`$this->links["callback"]`, typically
`https://<your-domain>/callback/Paygate`) as `callback_url` when creating each
checkout. Just make sure your WISECP site is reachable over HTTPS from the
internet so Paygate can deliver webhooks.

Webhooks are authenticated with `X-Signature: hex(hmac_sha256(rawBody, API Secret))`
and verified with a constant-time comparison before any state change.

## Payment status mapping

| Paygate status              | WISECP result                                        |
|-----------------------------|------------------------------------------------------|
| `paid`, `overpaid`, `settled` | `successful` — invoice paid (overpay surplus recorded as commission) |
| `underpaid`                 | `pending` — held for manual admin review, never auto-approved |
| `pending`, `detected`       | `pending`                                            |
| `expired`, `cancelled`      | `error` (an already-paid checkout is never downgraded) |

## Notes

- Amounts are sent as strings with 2 decimals in the invoice currency
  (`quote_currency`); make sure Paygate supports your WISECP currency.
- cURL runs with `SSL_VERIFYPEER=true`, `SSL_VERIFYHOST=2`, connect timeout 10 s,
  total timeout 30 s.
