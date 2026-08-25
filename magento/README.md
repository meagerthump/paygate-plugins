# Paygate for Magento 2

Accept non-custodial crypto payments (USDT, USDC, BTC, ETH, TON, TRON and 40+ coins)
in your Magento 2 store. The customer is redirected to a hosted Paygate checkout to pick
a coin and network; payment completion is confirmed by a **signed webhook** (HMAC-SHA256).

Tested with **Magento 2.4.x** (Open Source / Adobe Commerce).

## Install (manual)

1. Copy the `Paygate` folder into `app/code/` so the module lives at
   `app/code/Paygate/Crypto`.
2. From the Magento root:
   ```
   bin/magento module:enable Paygate_Crypto
   bin/magento setup:upgrade
   bin/magento setup:di:compile
   bin/magento setup:static-content:deploy
   bin/magento cache:flush
   ```
3. **Admin → Stores → Configuration → Sales → Payment Methods → Paygate — Crypto Payments**:
   set **Enabled = Yes**, paste your **API Key** and **API Secret** (Paygate cabinet →
   Store → Settings), leave the base URL as `https://paygate.love`, and save.

The webhook endpoint is `https://your-store/paygate/webhook` (sent automatically as
`callback_url` on every checkout).

## How it works

| Step | Endpoint |
|---|---|
| Create checkout | `POST {base}/v1/checkouts` with header `X-Api-Key` |
| Redirect | `paygate/redirect` controller → `checkout_url` from the API |
| Confirm payment | `paygate/webhook` verifies `X-Signature: hmac_sha256(rawBody, api_secret)` |

On `paid`/`overpaid`/`settled` the module creates an offline invoice (order → Processing),
`underpaid` puts the order **On Hold** for review, and `expired`/`cancelled` cancels it.
The webhook is idempotent (skips orders already invoiced) and CSRF-exempt but
signature-verified.

## Security

The webhook controller verifies the HMAC signature before touching any order. The API
secret is stored encrypted (Magento config `obscure` field). Never share it.
Issues: <https://github.com/meagerthump/paygate-plugins> or `support@paygate.love`.
