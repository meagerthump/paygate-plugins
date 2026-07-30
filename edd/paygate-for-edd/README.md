# Paygate for Easy Digital Downloads

Accept non-custodial cryptocurrency payments (USDT, BTC, ETH, TON, TRX and more)
in [Easy Digital Downloads](https://easydigitaldownloads.com/) via
[Paygate](https://paygate.love). The customer is redirected to a Paygate-hosted
checkout to choose a coin and network; the EDD order is completed automatically
by a signed webhook.

Targets **EDD 3.x** (orders schema) with automatic fallback to **EDD < 3.0**
(payments schema).

## Installation

1. In WP admin go to **Plugins → Add New → Upload Plugin** and upload the
   `paygate-for-edd` ZIP (or copy the `paygate-for-edd` folder into
   `wp-content/plugins/`).
2. Click **Activate**.

## Configuration

1. Go to **Downloads → Settings → Payment Gateways**.
2. In **Enabled Gateways**, tick **Paygate — Crypto Payments**.
3. Open the **Paygate** subsection (top of the Payment Gateways tab) and fill in:
   - **API Base URL** — default `https://paygate.love`. Leave as-is unless told otherwise.
   - **API Key** — from your Paygate cabinet (Settings → API).
   - **API Secret** — from your Paygate cabinet; used to verify webhook signatures.
4. **Save Changes**.

No webhook URL needs to be configured in the Paygate cabinet — the plugin sends
its callback (IPN) URL with every checkout request.

## Payment flow

1. Customer selects **Pay with Crypto** at EDD checkout and submits.
2. `edd_gateway_paygate` fires → the plugin creates a **pending** order
   (`edd_add_order` on EDD 3.x, `edd_insert_payment` on < 3.0).
3. The plugin `POST`s to `{base_url}/v1/checkouts` with header `X-Api-Key` and JSON body:

   ```json
   {
     "amount": "12.34",
     "quote_currency": "USD",
     "order_id": "<EDD purchase key>",
     "callback_url": "https://your-site/index.php?edd-listener=paygate",
     "success_url": "https://your-site/checkout/purchase-confirmation/?payment-confirmation=paygate&payment-id=123"
   }
   ```

   - `amount` = `edd_sanitize_amount( price )`
   - `quote_currency` = `edd_get_currency()`
   - `order_id` = the EDD **purchase key** (stable, unique, matchable from the webhook)
   - `callback_url` = `add_query_arg('edd-listener','paygate', home_url('index.php'))`
   - `success_url` = `edd_get_success_page_uri()` + confirmation args
4. The plugin `wp_redirect`s the customer to `checkout_url` from the response.
5. Customer pays. Paygate calls the callback URL → the IPN listener verifies the
   signature and updates the order.

## Webhook / IPN

- Listener: EDD's `edd-listener` query var. `?edd-listener=paygate` on `init`
  fires `edd_verify_paygate_ipn`, mirroring EDD core's PayPal Standard IPN.
- Verification: HMAC-SHA256 over the **raw** request body
  (`file_get_contents('php://input')`) using your API Secret, compared against
  the `X-Signature` header with `hash_equals`. Failure → HTTP 401.
- Payload:

  ```json
  { "invoice": { "id": "...", "order_id": "<purchase key>", "status": "paid" } }
  ```
- The order is located by purchase key (`edd_get_order_by('payment_key', …)` on
  3.x, `edd_get_payment_by('key', …)` on < 3.0).

### Status mapping

| Paygate status               | EDD 3.x order status | EDD < 3.0 payment status |
|------------------------------|----------------------|--------------------------|
| `paid` / `overpaid` / `settled` | `complete`        | `publish`                |
| `underpaid`                  | `pending` + note     | `pending` + note         |
| `expired` / `cancelled`      | `cancelled`          | `cancelled`              |

On success the invoice id is recorded as the order transaction id.

## Security

- Webhook body is authenticated with HMAC-SHA256 + `hash_equals` (constant-time).
  Missing/invalid signature, secret, or body → **401**.
- **Idempotency**: processed webhook ids (`X-Webhook-Id`) are stored in a bounded
  FIFO option (`paygate_edd_processed_webhooks`, max 500). Duplicates → `200 duplicate`.
  Additionally, an already-`complete` order short-circuits to `200` without
  re-processing.
- Off-site gateway: no card data or private keys are handled on the store.
- The checkout `POST` uses `X-Api-Key`; the API secret is never sent to the browser.

## Hook / API mapping (EDD)

| Contract step        | EDD hook / function |
|----------------------|---------------------|
| Register gateway     | `edd_payment_gateways` filter |
| No on-site form      | `edd_paygate_cc_form` → `__return_false` |
| Settings subsection  | `edd_settings_sections_gateways` filter |
| Settings fields      | `edd_settings_gateways` filter |
| Process purchase     | `edd_gateway_paygate` action (`edd_gateway_{$gateway_id}`) |
| Create pending order | `edd_add_order` (3.x) / `edd_insert_payment` (< 3.0) |
| IPN listener         | `edd-listener=paygate` on `init` → `edd_verify_paygate_ipn` |
| Complete order       | `edd_update_order_status(..,'complete')` / `edd_update_payment_status(..,'publish')` |
| Find order           | `edd_get_order_by('payment_key', …)` / `edd_get_payment_by('key', …)` |

## Uncertainties / notes

- **Paygate response shape** (`checkout_url`, `token`) and **webhook payload**
  (`invoice.id/order_id/status`, `X-Signature`, `X-Webhook-Id`) mirror the
  WooCommerce plugin's contract. If the live Paygate API differs, adjust the JSON
  keys in `includes/gateway.php`.
- The `edd-listener` value is matched case-insensitively (`strtolower`), so the
  `X-Api-Key`/callback URL emit `paygate`; EDD core uses `IPN` for PayPal.
- EDD 3.x order-note / transaction helper names
  (`edd_add_note`, `edd_add_order_transaction`, `edd_add_order_meta`) are called
  guarded by `function_exists` so the plugin degrades gracefully across point
  releases.
