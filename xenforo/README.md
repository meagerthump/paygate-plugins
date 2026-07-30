# Paygate — Crypto Payments for XenForo 2.2 / 2.3

Payment provider add-on that lets a XenForo forum sell **User Upgrades** (paid
subscriptions) for cryptocurrency via [Paygate](https://paygate.love). The
upgrade price stays in your fiat currency (USD, EUR, …) — Paygate quotes the
crypto amount, hosts the checkout page and notifies the forum with a signed
webhook.

## Contents

```
upload/
  src/addons/Paygate/Crypto/
    addon.json                       add-on manifest (id Paygate/Crypto, v1.0.0)
    Setup.php                        registers/removes the provider in xf_payment_provider
    Payment/PaygateProvider.php      the provider (extends \XF\Payment\AbstractProvider)
    _data/templates.xml              admin template payment_profile_paygateCrypto (options form)
    _data/phrases.xml                phrases used by the template / errors
```

No custom callback endpoint is shipped: XenForo's stock `payment_callback.php`
dispatches webhooks to the provider via `?_xfProvider=paygateCrypto`.

## Installation

1. Copy the contents of `upload/` into your forum root (so the add-on lands at
   `src/addons/Paygate/Crypto/`).
2. Admin CP → **Add-ons** → install **“Paygate — Crypto Payments”**.
3. Admin CP → **Setup → Payment profiles → Add payment profile** → choose
   **Paygate — Crypto Payments** and fill in:
   - **API key** — from your Paygate merchant dashboard (sent as `X-Api-Key`);
   - **API secret** — used to verify webhook signatures;
   - **API base URL** — leave empty for `https://paygate.love`.
4. Attach the profile to your User Upgrades (Admin CP → **User upgrades** →
   edit an upgrade → tick the Paygate payment profile).

In your Paygate dashboard no extra webhook configuration is needed — the
add-on passes its callback URL
(`https://your-forum/payment_callback.php?_xfProvider=paygateCrypto`) in every
checkout it creates.

## How it works

1. A member clicks “Purchase” on a user upgrade. The provider POSTs to
   `{base_url}/v1/checkouts` (headers `X-Api-Key`, `Content-Type:
   application/json`) with:

   ```json
   {
     "amount": "12.34",
     "quote_currency": "USD",
     "order_id": "<XenForo purchase request_key>",
     "callback_url": "https://forum/payment_callback.php?_xfProvider=paygateCrypto",
     "success_url": "<return URL back to the forum>"
   }
   ```

   `quote_currency` is the upgrade's `cost_currency`, passed through as-is
   (Paygate accepts fiat quote currencies). The response's `checkout_url` is
   where the member is redirected to pay.

2. When the invoice changes state, Paygate POSTs a raw-JSON webhook to the
   callback URL with header `X-Signature = hex(hmac_sha256(rawBody,
   api_secret))`:

   ```json
   { "invoice": { "id": "inv_...", "order_id": "<request_key>", "status": "paid" } }
   ```

3. The provider verifies the signature, resolves the purchase request by
   `order_id` and applies the status mapping below. XenForo then
   activates/extends the upgrade itself (`completeTransaction`).

## Status mapping

| Paygate invoice status | Action in XenForo |
|---|---|
| `paid`, `overpaid`, `settled` | `PAYMENT_RECEIVED` → upgrade is activated |
| `underpaid` | **No activation.** Logged as an *error* in the payment provider log for manual review |
| `expired`, `cancelled` | No action, informational log entry |
| anything else | No action, informational log entry |

Idempotency: XenForo stores every processed webhook in
`xf_payment_provider_log`; the provider defers to
`AbstractProvider::validateTransaction()`, so a re-delivered webhook with the
same invoice `id` is skipped instead of double-crediting.

All webhook payloads (valid or not) are visible in Admin CP → **Logs →
Payment provider log**.

## Security

- Webhooks are authenticated with `hash_equals(hash_hmac('sha256', rawBody,
  api_secret), X-Signature)`. A missing/invalid signature is logged as an
  error and answered with **HTTP 401**; nothing is credited.
- The checkout amount is created server-side from the purchase request itself,
  so the client can never influence the price; only Paygate's signed status is
  trusted.
- Outbound API calls use cURL with `CURLOPT_SSL_VERIFYPEER = true`,
  `SSL_VERIFYHOST = 2`, 10 s connect / 30 s total timeout; the base URL must
  be HTTPS.
- The API secret is stored in the payment profile options (server side only)
  and rendered as a password field in the admin form.
- Recurring billing is declined (`supportsRecurring` → `false`): crypto
  payments are one-shot, members simply re-purchase to extend an upgrade.

## Notes

- Requires PHP 8.1+ and XenForo 2.2.0+.
- Provider id: `paygateCrypto`; provider class `Paygate\Crypto:PaygateProvider`.
- The provider is registered in `Setup.php` (insert into
  `xf_payment_provider`), which is the standard approach for third-party
  XF2 payment add-ons; there is no `payment_providers.xml` add-on data type.
