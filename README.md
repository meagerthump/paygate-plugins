# Paygate for CS-Cart

Accept non-custodial crypto payments (USDT, USDC, BTC, ETH, TON, TRON and 40+ coins)
in your CS-Cart store via a hosted Paygate checkout. Payment completion is confirmed by a
**signed webhook** (HMAC-SHA256).

Tested targets: **CS-Cart / Multi-Vendor 4.x**.

## Install

1. Pack the `paygate/` folder into a zip (or download `paygate-cs-cart-<ver>.zip`).
2. **Administration → Add-ons → Manage add-ons → “+” (Upload & install)** → choose the zip.
3. **Administration → Payment methods → Add payment method** → set **Processor = “Paygate (crypto)”**,
   open the **Configure** tab, paste your **API Key** and **API Secret** (Paygate cabinet →
   Store → Settings), leave the base URL as `https://paygate.love`, save and activate.

Webhook endpoint (set automatically as `callback_url`):
`https://your-store/index.php?dispatch=payment_notification.paygate`

## How it works

| Step | Endpoint |
|---|---|
| Create checkout | `POST {base}/v1/checkouts` with header `X-Api-Key` |
| Redirect | customer → `checkout_url` from the API |
| Confirm payment | `payment_notification.paygate` verifies `X-Signature` HMAC → order status |

Status mapping: `paid`/`overpaid`/`settled` → **Processed (P)**, `underpaid` → **Incomplete (I)**,
`expired`/`cancelled` → **Failed (F)**. Idempotent (skips orders already processed).

## Security

The webhook verifies the `X-Signature` HMAC before touching any order. Never share your API
secret. Issues: <https://github.com/meagerthump/paygate-plugins> or `support@paygate.love`.
