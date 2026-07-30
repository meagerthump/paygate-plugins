# Paygate payment plugin for VirtueMart 3.x / 4.x

Crypto acquiring for Joomla + VirtueMart stores. The plugin redirects the shopper to a
Paygate hosted checkout and confirms the order from a signed server-to-server webhook.

Tested to lint clean on PHP 7.2 and PHP 8.2. Requires the PHP `curl` extension (standard on
any Joomla host).

## Files

```
paygate/
├── paygate.php                                  # plgVmPaymentPaygate extends vmPSPlugin
├── paygate.xml                                  # Joomla install manifest + settings fields
├── language/en-GB/
│   ├── en-GB.plg_vmpayment_paygate.ini          # admin + runtime strings
│   └── en-GB.plg_vmpayment_paygate.sys.ini      # plugin name/description
└── README.md
```

## Installation

### Option A — install a ZIP (recommended)

1. Zip the **contents** of the `paygate/` folder so that `paygate.xml` sits at the root of the
   archive (not inside a `paygate/` subfolder):
   ```
   cd paygate && zip -r ../plg_vmpayment_paygate.zip .
   ```
2. Joomla admin → **System → Install → Extensions** (Joomla 4) or **Extensions → Manage →
   Install** (Joomla 3) → *Upload Package File* → upload `plg_vmpayment_paygate.zip`.

### Option B — copy + Discover

1. Copy the `paygate/` folder to `<joomla_root>/plugins/vmpayment/paygate/`.
2. Joomla admin → **Extensions → Manage → Discover** → click *Discover*, then install
   "VM Payment - Paygate".

## Enabling the plugin

1. Joomla admin → **Extensions → Plugins**, search "Paygate", set status to **Enabled**.
   (Payment plugins ship disabled until you turn them on.)
2. VirtueMart admin → **Payment Methods → New**. Set a name, then under *Configuration* choose
   the **Paygate** payment element. Save.

## Configuration

On the payment method's *Configuration* tab:

| Field | Meaning |
|-------|---------|
| **API base URL** | Paygate API root. Default `https://paygate.love`. |
| **API key** | Sent as the `X-Api-Key` header when creating a checkout. |
| **API secret (webhook signing)** | Shared secret used to verify the `X-Signature` HMAC on incoming webhooks. |
| **Pending status** | Order state set right after the checkout is created (default `P` Pending). |
| **Confirmed/paid status** | Order state for `paid` / `overpaid` / `settled` (default `C` Confirmed). |
| **On-hold status** | Order state for `underpaid` / `partial` (default `U`). |
| **Cancelled status** | Order state for `expired` / `cancelled` / `failed` (default `X` Cancelled). |
| Countries / min / max / fees / tax | Standard VirtueMart availability & fee controls. |

## Payment flow

1. **Checkout** — the shopper confirms the order. `plgVmConfirmedOrder()` sets the order to the
   *pending* status, stores a row in `#__virtuemart_payment_plg_paygate`, and `POST`s to
   `{base_url}/v1/checkouts`:
   ```json
   {
     "amount": "12.34",
     "quote_currency": "USD",
     "order_id": "<order_number>",
     "callback_url": "<notification URL of this plugin>",
     "success_url": "<order-done URL of this plugin>"
   }
   ```
   with the `X-Api-Key` header. The browser is then redirected to `checkout_url` from the
   response (self-submitting form + JS redirect).

2. **Webhook (IPN)** — Paygate calls `callback_url` (`task=pluginnotification`).
   `plgVmOnPaymentNotification()` reads the raw `php://input` body, verifies
   `hash_hmac('sha256', $raw, $api_secret)` against the `X-Signature` header with
   `hash_equals()`, then updates the order and records the invoice id + status.

3. **Browser return** — after paying, the shopper returns to `success_url`
   (`task=pluginresponsereceived`). `plgVmOnPaymentResponseReceived()` shows a status message and
   sends them to the order-done page. The order state itself is set authoritatively by the
   webhook.

## Status mapping

| Paygate invoice status | VirtueMart order state |
|------------------------|------------------------|
| `paid`, `overpaid`, `settled`, `confirmed`, `complete`/`completed` | **status_success** (default `C`) |
| `underpaid`, `partial` | **status_hold** (default `U`) |
| `expired`, `cancelled`/`canceled`, `failed` | **status_cancelled** (default `X`) |
| `new`, `pending`, `detected`, anything else | no state change (recorded only) |

Webhook payload consumed:
```json
{ "invoice": { "id": "...", "order_id": "...", "status": "paid" } }
```
The order is located first by the stored invoice `id`, falling back to `order_id`
(= VirtueMart `order_number`).

## Security

- **Signature verification** — every webhook body is HMAC-SHA256 verified against `api_secret`
  using constant-time `hash_equals()`. On mismatch the plugin responds **401** and leaves the
  order untouched. A `sha256=` prefix on the header value is tolerated.
- **Idempotency** — the invoice id + last status are stored in the plugin table. A repeated
  webhook that carries an already-recorded terminal status is acknowledged (200) and makes no
  further change, so retries/duplicates cannot double-process an order.
- **No trust in the browser return** — `success_url` only displays a message; it never marks an
  order paid. Money state comes solely from the signed webhook.
- **api_secret** is stored as a `password` field and is never sent to the gateway or the browser.

## Uncertainties / assumptions

- **Exact Paygate response shape.** The code reads `checkout_url` and takes the invoice id from
  `id` (falling back to `invoice_id`). If the live `/v1/checkouts` response uses different key
  names, adjust `paygateCreateCheckout()` / `plgVmConfirmedOrder()` accordingly.
- **Signature header + encoding.** Assumes the raw body is signed and delivered in
  `X-Signature` as lowercase hex (optionally `sha256=`-prefixed). If Paygate sends base64 or
  signs a different string, update `verifySignature()`.
- **Webhook routing.** VirtueMart's `pluginresponse` view is used for both the return and the
  notification (`task=pluginnotification` vs `pluginresponsereceived`), matching the BTCPay
  reference plugin. Confirm your VM build dispatches `plgVmOnPaymentNotification` for
  `task=pluginnotification`; some deployments route IPNs through `plgVmOnPaymentResponseReceived`
  instead — in that case point `callback_url` at the `pluginresponsereceived` task and add the
  signature check there. The signing/mapping logic is factored into helpers so it can be reused
  in either trigger.
- **Currency.** `quote_currency` is resolved to the order's 3-letter code via the VM currency
  model, defaulting to `USD` if it cannot be determined.
- **Two PHP deprecation notices** (`$htmlIn`, `$paymentCounter` optional-before-required) are
  inherited from VirtueMart's fixed trigger signatures and are intentionally kept to match the
  dispatcher; they are notices only, not errors, and appear in every VM payment plugin.
- Only `en-GB` language strings are shipped.
