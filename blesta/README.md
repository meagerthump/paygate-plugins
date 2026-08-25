# Paygate for Blesta

Accept non-custodial crypto payments (USDT, USDC, BTC, ETH, TON, TRON and 40+ coins) in
Blesta via a hosted Paygate checkout. Payment completion is confirmed by a **signed
webhook** (HMAC-SHA256).

Non-merchant (redirect) gateway. Tested target: **Blesta 5.x**.

## Install

1. Copy `components/gateways/nonmerchant/paygate/` into your Blesta install at the same
   path (or upload the `paygate-blesta-<ver>.zip` contents).
2. **Settings → Company → Payment Gateways → Available** → install **Paygate — Crypto Payments**.
3. Click **Manage**, enter your **API Key** and **API Secret** (Paygate cabinet → Store →
   Settings), leave the base URL as `https://paygate.love`, and save.

The webhook (callback) URL is Blesta's standard gateway callback and is sent automatically
as `callback_url` on every checkout.

## How it works

| Step | Endpoint |
|---|---|
| Create checkout | `POST {base}/v1/checkouts` with header `X-Api-Key` |
| Redirect | client → `checkout_url` from the API |
| Confirm payment | webhook `X-Signature: hmac_sha256(rawBody, api_secret)` → `validate()` records the transaction |

Blesta invoice context (client id, currency, invoice split) is packed into the checkout
`order_id`, so it round-trips back on the webhook. Status mapping: `paid`/`overpaid`/`settled`
→ **approved**, `underpaid`/`expired`/`cancelled` → **declined**. The client-return handler
never approves on its own — the signed webhook is the source of truth.

## Security

`validate()` verifies the `X-Signature` HMAC before recording anything; the API secret is
stored encrypted. Never share it. Issues: <https://github.com/meagerthump/paygate-plugins>
or `support@paygate.love`.
