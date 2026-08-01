# Zid ↔ Paygate crypto payment bridge

Accept crypto payments on a [Zid](https://zid.sa) store via our Paygate gateway.

> ## ⚠️ PRIVATE integration — not for the Zid App Store
> Crypto payment apps will **not** pass Zid App Store review (SAMA — Saudi
> Central Bank — restrictions on crypto payments). This bridge is a
> **self-serve, private** integration: it runs against a merchant's **own
> custom app credentials** from the Zid partner dashboard, for that
> merchant's own store only. Do not attempt to publish it as a marketplace app.

## How it works

```
Zid order.create webhook ──> bridge ──> Paygate POST /v1/checkouts
                                          │ (amount 2dp, order currency)
buyer ── GET /pay/:orderId ── 302 ──> hosted crypto checkout
Paygate webhook (X-Signature hmac) ──> bridge ──> Zid change-order-status
```

1. `POST /zid/webhook?token=<secret>` — receives Zid `order.create`. Ignores
   orders whose `payment_status` is not `pending`; otherwise creates (or
   idempotently reuses) a Paygate checkout and stores the link.
2. `GET /pay/:orderId` — 302-redirects the buyer to the checkout URL. Send
   this link to the customer (order notification, WhatsApp, etc.).
3. `POST /paygate/webhook` — verifies `X-Signature`
   (`hex(hmac_sha256(rawBody, PAYGATE_API_SECRET))`, timing-safe) and on
   `paid|overpaid|settled` advances the Zid order status. `underpaid` → manual
   review log; `expired|cancelled` → order left unpaid. Replays are ignored.

## Zid API surface used (docs.zid.sa)

Auth — every Merchant API call sends **both** headers
([Authorization docs](https://docs.zid.sa/authorization)):

```
Authorization:   Bearer <partner JWT "Authorization" token>
X-Manager-Token: <store access_token (manager token)>
```

Tokens come from OAuth2 authorization-code at `https://oauth.zid.sa`
(token endpoint `https://oauth.zid.sa/oauth/token`) and last ~1 year; the
manager token can alternatively be generated from the store admin panel.

- `GET  https://api.zid.sa/v1/managers/store/orders/{order-id}/view` — order
  details (`order.order_total`, `order.currency_code`, `order.payment_status`).
- `POST https://api.zid.sa/v1/managers/store/orders/{order-id}/change-order-status`
  — body `{ "order_status": "..." }`; allowed: `new`, `preparing`, `ready`,
  `indelivery`, `delivered`, `cancelled` (custom status codes also accepted).
- `POST https://api.zid.sa/v1/managers/webhooks` — body
  `{ "event": "order.create", "target_url": "...", "original_id": "<app id>" }`.

**Important limitation:** Zid's `payment_status` (`pending|paid|refunded|voided`)
is read-only via the public API — there is no documented endpoint to set it to
`paid`. On confirmed payment this bridge advances **`order_status`** instead
(default `preparing`, tune with `ZID_PAID_ORDER_STATUS`). The order will still
show its original (offline/COD-style) payment method in the Zid admin.

**Webhook authenticity:** Zid does not HMAC-sign webhook deliveries. Defense =
secret `?token=` in the registered `target_url` (timing-safe compared) plus,
optionally, Basic auth credentials supplied at webhook registration.

## Setup

1. **Partner account & custom app.** Register at the Zid partner dashboard,
   create a *private/custom* app for the merchant's store, and complete the
   OAuth install against that store to obtain the `Authorization` token,
   `access_token` (manager token) and `refresh_token`.
2. **Paygate.** Create an API key/secret pair in the Paygate dashboard.
3. **Configure.** `cp .env.example .env`, fill it in
   (`openssl rand -hex 24` for `ZID_WEBHOOK_TOKEN`). Never commit `.env`.
4. **Build & run.**
   ```sh
   npm install && npm run build && node dist/server.js
   ```
5. **Register the webhook** (once):
   ```sh
   node dist/zid.js register <your-app-id>
   ```
   This subscribes `order.create` to
   `$PUBLIC_URL/zid/webhook?token=$ZID_WEBHOOK_TOKEN`.
6. **Point Paygate webhooks** at `$PUBLIC_URL/paygate/webhook`.
7. In the store, enable an offline-style payment method (e.g. bank transfer)
   for crypto customers; the bridge sends the buyer the `/pay/...` link.

## Env vars

See `.env.example` — Zid tokens (`ZID_AUTHORIZATION_TOKEN`,
`ZID_MANAGER_TOKEN`, optional OAuth client/refresh set), `ZID_PAID_ORDER_STATUS`,
`ZID_WEBHOOK_TOKEN`, Paygate creds, `PUBLIC_URL`, `PORT` (default 8791),
`DEFAULT_CURRENCY` (SAR), `STORE_FILE`.

## Uncertainties / to verify against a live store

- Exact `order.create` webhook payload wrapping (bare Order schema vs
  `{ order: {...} }`) — the handler accepts both; confirm on first delivery.
- Whether `change-order-status` from `new` succeeds for orders created under
  every payment method (docs note constraints around shipping-integrated
  statuses only).
- Token refresh flow parameters (docs mention `redirect_uri` in the refresh
  grant) — refresh is optional here since tokens last ~1 year.
