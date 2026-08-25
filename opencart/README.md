# Paygate for OpenCart

Accept non-custodial crypto payments (USDT, USDC, BTC, ETH, TON, TRON and 40+ coins)
in your OpenCart store. The customer is redirected to a hosted Paygate checkout to pick
a coin and network; payment completion is confirmed by a **signed webhook** (HMAC-SHA256).

Tested with **OpenCart 3.0.x**.

## Install

1. Copy the contents of `upload/` into your OpenCart root (it merges with the existing
   `admin/`, `catalog/` folders). Or install the `paygate-opencart-<ver>.ocmod.zip` via
   **Extensions → Installer**.
2. **Extensions → Extensions → Payments** → find **Paygate — Crypto Payments** → click **+ Install**, then **Edit** (pencil).
3. Set **Status = Enabled**, paste your **API Key** and **API Secret** (Paygate cabinet →
   Store → Settings), pick the order statuses, and **Save**.

The webhook URL is wired automatically (sent as `callback_url` on every checkout); it is
also shown on the settings page for reference:
`https://your-store/index.php?route=extension/payment/paygate.callback`

## How it works

| Step | Endpoint |
|---|---|
| Create checkout | `POST {base}/v1/checkouts` with header `X-Api-Key` |
| Redirect | customer → `checkout_url` returned by the API |
| Confirm payment | webhook `X-Signature: hmac_sha256(rawBody, api_secret)` → order status updated |

Order statuses: `paid`/`overpaid`/`settled` → **Paid**, `underpaid` → **Review**,
`expired`/`cancelled` → **Cancelled**. The webhook is idempotent (skips orders already
marked paid).

## Security

The callback verifies the `X-Signature` HMAC before touching any order. Never share your
API secret. Issues: <https://github.com/meagerthump/paygate-plugins> or `support@paygate.love`.
