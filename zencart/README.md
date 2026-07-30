# Paygate — crypto payments for Zen Cart 1.5.x / 2.x

Thin adapter over Paygate's hosted-checkout API: creates a checkout via
`POST {base}/v1/checkouts`, redirects the customer to the hosted payment page,
and confirms payment through an HMAC-SHA256–signed webhook. The store never
touches wallets or private keys.

## Files

Copy the contents of `paygate/` into your Zen Cart root (merge, nothing is overwritten):

| File | Destination |
|---|---|
| `includes/modules/payment/paygate.php` | payment module class |
| `includes/languages/english/modules/payment/paygate.php` | language defines |
| `ipn_paygate.php` | **catalog root** (next to `index.php` / `ipn_main_handler.php`) — webhook endpoint |

## Enable & configure

1. Admin → **Modules → Payment** → select **Paygate** → **Install**.
2. Set:
   - **API Key** / **API Secret** — from your Paygate merchant dashboard.
   - **Base URL** — `https://paygate.love` (default; change only if self-hosting).
   - **Pending / Paid / Hold / Cancelled order statuses** — defaults: Pending(1),
     Processing(2), Pending(1), Pending(1). If your store has an "On Hold" or
     "Cancelled" status, pick it — stock Zen Cart ships only
     Pending/Processing/Delivered/Update, so we default the hold/cancel buckets
     to Pending rather than guess IDs.
3. Make sure `https://your-store/ipn_paygate.php` is reachable from the internet
   (no basic-auth / maintenance wall in front of it).

## Checkout flow (which pattern and why)

Zen Cart's `checkout_process` page runs: `before_process()` → **order created** →
`after_process()`. That leaves three possible redirect patterns:

1. **Classic PayPal-IPN style** (`paypal.php` in core): `$form_action_url` points at
   the gateway, `process_button()` emits hidden fields, and the *order is not created
   until the customer returns / the IPN arrives* (session snapshot is replayed).
   Not usable here — our gateway needs a server-side API call with a secret key to
   create the checkout; you cannot express that as a static browser form POST, and
   the deferred-order machinery (session replay in `ipn_main_handler.php`) is the
   most fragile legacy corner of Zen Cart.
2. **Redirect in `before_process()`**: the order doesn't exist yet, so there is no
   real `order_id` to send to the API and nothing for the webhook to update —
   you'd have to create the order yourself from session state. Rejected.
3. **Order-first, redirect in `after_process()`** — the pattern used by
   API-driven community modules for Zen Cart (CoinPayments, BTCPay-style modules):
   let Zen Cart create the order normally in a *pending* status, then in
   `after_process()` call `POST /v1/checkouts` with the real order id and
   `zen_redirect()` the customer to `checkout_url`. **This is what this module does.**
   The confirmation email is already queued and the cart already emptied at that
   point, which is fine — the order legitimately exists, just unpaid; the webhook
   flips it to Paid. This matches how the paid statuses work for check/moneyorder
   too (order exists, payment confirmed later).

`success_url` points back to `checkout_success`, so after paying the customer lands
on the normal thank-you page (their session is still alive).

## Webhook (`ipn_paygate.php`)

- Verifies `X-Signature == HMAC-SHA256(raw_body, API_SECRET)` with `hash_equals`;
  replies **401** on any mismatch/missing header *before* trusting the payload.
- Boots Zen Cart the same way core's `ipn_main_handler.php` does
  (`$loaderPrefix` + `includes/application_top.php`) to get `$db` and config constants.
- Status mapping (idempotent — never downgrades a paid order, duplicate paid
  webhooks for the same invoice id are skipped via an order-history check):

| Invoice status | Action |
|---|---|
| `paid` / `overpaid` / `settled` | order → **Paid** status, history comment with invoice id, customer notified |
| `underpaid` | order → **Hold** status + "manual review" comment |
| `expired` / `cancelled` | order → **Cancelled** status (only if not already paid) |
| anything else / unknown order | `200 ignored` (so Paygate stops retrying) |

## Security notes

- Webhook auth is HMAC over the raw body — no IP allowlists needed; 401 on failure.
- API key is only ever sent server-to-server over HTTPS (`CURLOPT_SSL_VERIFYPEER` on).
- `checkout_url` from the API is sanity-checked (`https?://`) before redirecting.
- All DB writes go through `(int)` casts / `zen_db_perform`.

## Honest uncertainties (Zen Cart legacy edges)

- **`application_top.php` side effects in the webhook**: on some stores it can emit
  session cookies, run "down for maintenance" redirects, or be affected by
  SSL-enforcement rules. Core's own `ipn_main_handler.php` lives with the same
  bootstrap, but if your store has aggressive .htaccess / maintenance plugins,
  whitelist `ipn_paygate.php`. Not tested against every 1.5.x point release.
- **Currency conversion**: the order total is stored in the store default currency;
  we multiply by `currency_value` to charge in the display currency. Stores with
  exotic currency setups (manual rates, 0-decimal currencies like JPY — we always
  format to 2 decimals) should test one order end-to-end.
- **Zen Cart 2.x language files**: 2.x prefers the new `lang.paygate.php` array
  format but still loads the legacy `define()` file shipped here. If a future 2.x
  drops legacy loading, add a `lang.` wrapper.
- **`after_process()` redirect** happens after the order-confirmation email is sent
  — customers get "order received" mail before paying. That is inherent to the
  order-first pattern; the Paid status change (customer_notified=1) generates the
  payment confirmation.
- Verified by `php -l` (PHP 8.2) only — not yet exercised on a live Zen Cart
  install. Test mode: point Base URL at a sandbox gateway.
