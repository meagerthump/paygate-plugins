# Paygate — Invision Community 4.x (Commerce/Nexus) Payment Gateway

Accept cryptocurrency payments in IPS Commerce via the Paygate hosted checkout
(https://paygate.love). Redirect-type gateway: the customer is sent to a Paygate
checkout page; payment confirmation arrives asynchronously via a signed webhook.

The structure mirrors real third-party IPS4 Commerce gateways (an IPS
*application* with a code hook on `\IPS\nexus\Gateway::gateways()`, a gateway
class in `sources/`, and a front-module webhook controller). Reference used:
XENNTEC's open-source Polar gateway for IPS4
(https://github.com/XENNTEC-UG/ips4-xpolarcheckout).

## Contents

```
applications/paygate/
├── Application.php                       — application class
├── data/*.json                           — app metadata (modules, hooks, versions…)
├── dev/lang.php                          — language strings (developer-mode source)
├── hooks/paygateGateway.php              — registers 'Paygate' in \IPS\nexus\Gateway::gateways()
├── modules/front/webhook/webhook.php     — webhook endpoint (HMAC-verified)
└── sources/Paygate/Paygate.php           — \IPS\paygate\Paygate extends \IPS\nexus\Gateway
```

## Installation

This package ships as a `.zip` containing the application source
(`applications/paygate/`). Two ways to install:

**A. Manual upload (recommended)**
1. Unzip the archive and upload the `applications/paygate/` folder into your
   community's `applications/` directory (so it sits next to `core`, `nexus`,
   etc.).
2. AdminCP → System → Applications → *Paygate Crypto Gateway* → Install.

**B. Developer mode**
1. Enable IPS developer mode (`\IPS\IN_DEV`, Developer Tools installed).
2. Copy `applications/paygate/` into your community's `applications/` directory.
3. AdminCP → System → Applications → *Paygate Crypto Gateway* → Install.
4. Optionally use "Build" in developer tools to produce a distributable `.tar`
   for the AdminCP Applications → Upload flow on production installs.

Then enable the payment method:
- AdminCP → **Commerce → Payments → Payment Settings → Payment Methods →
  Create New** → choose **Paygate (Crypto)**.
- Fill in:
  - **API Key** — merchant key from your Paygate dashboard (sent as `X-Api-Key`).
  - **API Secret** — used to verify webhook signatures (HMAC-SHA256).
  - **API Base URL** — default `https://paygate.love` (HTTPS enforced).

No webhook needs to be configured on the Paygate side: the callback URL is
passed per-checkout in the `callback_url` field
(`https://yourforum/index.php?app=paygate&module=webhook&controller=webhook`).

## Payment flow

1. Customer selects Paygate at checkout → `Paygate::auth()` saves the
   transaction as `STATUS_GATEWAY_PENDING`, then POSTs
   `{base_url}/v1/checkouts` with:
   ```json
   {
     "amount": "12.34",
     "quote_currency": "USD",
     "order_id": "<IPS transaction id>",
     "callback_url": "<webhook URL>",
     "success_url": "<transaction return URL>"
   }
   ```
   Headers: `X-Api-Key`, `Content-Type: application/json`. TLS peer
   verification is enforced (`CURLOPT_SSL_VERIFYPEER = true`).
2. Response `{"checkout_url": "..."}` → customer is redirected to the hosted
   checkout. After paying they return to the IPS transaction page (`pending`
   view) until the webhook confirms.
3. Paygate POSTs the webhook with raw JSON body
   `{"invoice":{"id":"...","order_id":"...","status":"..."}}` and header
   `X-Signature = hex( hmac_sha256( rawBody, api_secret ) )`.

## Webhook status mapping

| Paygate status              | IPS Commerce action                                                        |
|-----------------------------|----------------------------------------------------------------------------|
| `paid`, `overpaid`, `settled` | Approve via `$transaction->checkFraudRulesAndCapture()` (standard IPS pipeline: marks paid, fulfils invoice, honours fraud rules) |
| `underpaid`                 | `STATUS_HELD` — held for manual review in AdminCP → Commerce → Transactions |
| `expired`, `cancelled`      | `STATUS_REFUSED`                                                            |
| anything else (`pending`, `detected`, …) | ignored (200 OK)                                              |

Idempotency: transactions already in a terminal state (`PAID`, `REFUSED`,
`REFUNDED`, `PART_REFUNDED`) are never modified again.

## Security

- Webhook signature is verified **before** the payload is parsed or any
  transaction is loaded; comparison via `hash_equals`. Invalid/missing
  signature → HTTP 401, no state change.
- Secrets are read only from configured Paygate payment methods
  (`\IPS\nexus\Gateway::roots()`), never from request data.
- Outbound API calls use HTTPS with certificate verification
  (`VERIFYPEER=true`, `VERIFYHOST=2`); non-HTTPS base URLs are rejected at
  settings save.
- `order_id` is cast to int and the loaded transaction must belong to a
  Paygate payment method, so a valid signature can only affect Paygate
  transactions.
- Refunds are intentionally unsupported (crypto) — `SUPPORTS_REFUNDS = FALSE`.

## Known uncertainties (verify on a live IPS stand)

These points follow real-world examples but haven't been run against a live
IPS 4.x install yet:

1. **Settings key prefix stripping.** Following the reference gateway, form
   fields are named `paygate_api_key` etc. while code reads
   `$settings['api_key']` — IPS strips the prefix when saving gateway
   settings. Confirm the stored JSON keys on the stand.
2. **`STATUS_HELD` for underpaid.** The reference gateway only uses
   PAID/REFUSED/GATEWAY_PENDING/WAITING; `STATUS_HELD` ('hold') is IPS's
   manual-approval state and should surface in the ACP review queue. Also,
   `$transaction->sendNotification()` (admin notification for held
   transactions) is guarded with `method_exists`.
3. **Front controller and CSRF.** The webhook is a front module controller
   (same as the reference gateway, which works in production), so POSTs
   without CSRF keys should be accepted. If your setup rejects them, the
   alternative is an `interface/` raw script bootstrapping
   `\IPS\Dispatcher\External` (the pattern IPS core uses in
   `applications/nexus/interface/gateways/paypal.php`).
4. **`checkValidity()` / `auth()` signatures** vary slightly across IPS 4.x
   minor versions (extra `$recurrings`/`$source` args added later). The
   signatures here match the reference gateway (IPS 4.7-era).
5. **Amount formatting** uses
   `\IPS\nexus\Money::numberOfDecimalsForCurrency()` so zero-decimal
   currencies (JPY) send `"1234"` rather than `"1234.00"` — confirm the
   Paygate API accepts that for such currencies.
