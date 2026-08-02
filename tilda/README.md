# Paygate — Crypto Payments for Tilda

Accept cryptocurrency on your [Tilda](https://tilda.cc) website through
**Paygate — Crypto Payments** (BTC, ETH, USDT and more) using Tilda's built-in
**Universal payment system** (a.k.a. *Custom payment gateway*).

Tilda has no plugin marketplace, so this integration is a tiny self-hosted PHP
bridge (2 scripts + config) that you upload to any PHP 7.2+ hosting with cURL.

```
Buyer → Tilda cart → POST → receive.php → Paygate checkout (302)
Paygate → webhook → callback.php → "order paid" notification → Tilda
```

Based on Tilda's official docs:

- EN: https://help.tilda.cc/payments/custom-payment-gateway
- RU: https://help-ru.tilda.cc/payments/custom-payment-gateway

Tilda's Universal payment system is *template-driven*: **you** define the
parameter names, signature rule and success indicator in the payment settings,
and Tilda POSTs the order to your API URL using exactly those names. This
bridge expects the mapping described below — configure Tilda to match.

## 1. Install the bridge

1. Upload this folder to your PHP hosting, e.g. `https://yoursite.com/paygate-tilda/`.
   HTTPS is required (Tilda and Paygate both call these URLs).
2. `cp config.sample.php config.php` and fill in:
   - `paygate_api_key` / `paygate_api_secret` — from your Paygate merchant
     dashboard at https://paygate.love;
   - `tilda_secret` — invent a long random string; you will paste the **same**
     value into Tilda's settings;
   - `tilda_notification_url` — copy the notification URL that Tilda shows in
     the payment-system settings panel (dedicated Tilda server URL);
   - `success_url` — your thank-you page.
3. Make sure `config.php` and the `orders/` directory are not downloadable
   (the bridge drops an `.htaccess` into `orders/`; on nginx add a
   `location ~ /(config\.php|orders/) { deny all; }` rule, or point
   `orders_dir` outside the webroot).
4. In your Paygate dashboard, set the **Callback URL** for this shop to
   `https://yoursite.com/paygate-tilda/callback.php` (or set `callback_url`
   in config — the bridge also sends it per checkout).

## 2. Configure Tilda

Tilda: **Site Settings → Payment systems → Universal payment system**
(if it is not visible, request it via the form linked from the doc pages
above — Tilda enables the custom gateway constructor per account).

Fill in:

| Tilda setting | Value |
|---|---|
| Payment system name | `Paygate — Crypto Payments` |
| API URL | `https://yoursite.com/paygate-tilda/receive.php` |
| Secret for order sign | the same string as `tilda_secret` in `config.php` |

**Mapping field list** — name the fields exactly like this (left = Tilda's
order attribute, right = parameter name sent to the API URL):

| Tilda field | Parameter name |
|---|---|
| Order number | `order_id` |
| Order amount | `amount` (2 decimals) |
| Currency | `currency` |
| Customer email | `email` |
| Customer phone | `phone` |
| Customer name | `name` |
| Order description | `description` |
| Notification URL | `notify_url` |
| Success URL (return page) | `success_url` |
| Signature | `signature` |

**Order signature rule** (signature Tilda adds to the order POST):

- Rule: *Special rule* → `{{order_id}}{{amount}}{{secret}}`
- Algorithm: **SHA-256** (plain hash; the bridge also accepts HMAC-SHA256 with
  the secret as key over `order_id+amount`, and MD5 of the same string, in
  case your Tilda panel exposes different algorithm options)

**Notification (payment confirmation) settings** — how the bridge reports a
paid order back to Tilda:

- The bridge POSTs to the notification URL: `order_id`, `amount`, `status`,
  `signature`.
- Successful payment indicator: field **`status`**, value **`paid`**.
- Notification signature rule: `{{order_id}}{{amount}}{{status}}{{secret}}`,
  algorithm **SHA-256**.

Per Tilda's docs, the order is marked paid only after a request with the
correct signature, order number, amount and success indicator reaches the
notification URL — which is exactly what `callback.php` sends once Paygate
confirms the crypto payment (statuses `paid` / `overpaid` / `settled`).

**Republish your pages** after any change to payment settings (Tilda
requirement — old settings stay live until you republish).

## 3. Test

1. Place a small test order on your Tilda site and choose
   *Paygate — Crypto Payments*.
2. You should be redirected to the Paygate hosted checkout.
3. Pay (or use a Paygate sandbox invoice). Within a minute Tilda should mark
   the order as paid; the order also appears in `orders/paid_orders.log`.

## Reconciliation fallback

If your Tilda plan/panel does not expose the notification settings, or the
notification is rejected, payments are **still captured**: every confirmed
payment is appended to `orders/paid_orders.log`
(`PAID order=... amount=... tx=... tilda_notify=...`), and `callback.php`
answers 502 on a failed Tilda notification so Paygate retries the webhook.
Reconcile the log against Tilda's order list (CRM / email notifications)
manually in that case. Underpaid invoices are logged as `UNDERPAID` and never
reported to Tilda — review them by hand.

## Notes & limitations

- Tilda's public docs describe the Universal payment system's *mechanics*
  (POST to API URL, configurable mapping/signature, notification URL, success
  indicator) but do not publish a fixed universal field list — field names are
  whatever you configure. This README's mapping is the contract the bridge
  code expects; if your Tilda panel offers slightly different signature
  options, pick the closest and test — the order-signature check accepts the
  common variants, and you can temporarily set `tilda_secret` to `insecure-skip` to
  disable inbound signature checking while debugging (not for production).
- Research sources included Tilda's EN/RU help pages above plus live
  Universal-payment-system integration guides from existing gateways
  (CryptoCloud, PayKeeper, Heleket) to cross-check the mechanics.
