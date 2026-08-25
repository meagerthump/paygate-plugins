# Paygate for PrestaShop

Accept non-custodial crypto payments (USDT, USDC, BTC, ETH, TON, TRON and 40+ coins)
in your PrestaShop store. The customer is redirected to a hosted Paygate checkout to pick
a coin and network; payment completion is confirmed by a **signed webhook** (HMAC-SHA256).

Tested with **PrestaShop 1.7.x and 8.x**.

## Install

1. Zip the `paygate/` folder (or download the packaged `paygate-prestashop-<ver>.zip`).
2. **Back office → Modules → Module Manager → Upload a module** → choose the zip → install.
3. Click **Configure**, set the **API Key** and **API Secret** (Paygate cabinet → Store →
   Settings), leave the base URL as `https://paygate.love`, and save.

The webhook URL is wired automatically (sent as `callback_url` on every checkout) and is
also shown on the configuration page.

## How it works

| Step | Endpoint |
|---|---|
| Create checkout | `POST {base}/v1/checkouts` with header `X-Api-Key` |
| Redirect | customer → `checkout_url` returned by the API |
| Confirm payment | webhook `X-Signature: hmac_sha256(rawBody, api_secret)` → order state updated |

The module creates the order in a dedicated **"Awaiting crypto payment (Paygate)"** state,
then the webhook moves it to **Payment accepted** on `paid`/`overpaid`/`settled`,
**Payment error** on `underpaid`, or **Cancelled** on `expired`/`cancelled`. The webhook is
idempotent (skips orders already accepted).

## Security

The webhook controller verifies the `X-Signature` HMAC before touching any order. Never
share your API secret. Issues: <https://github.com/meagerthump/paygate-plugins> or
`support@paygate.love`.
