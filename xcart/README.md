# Paygate crypto payments — X-Cart 5 module

Redirect-style payment module for X-Cart 5 (XLite architecture). Vendor
`Paygate`, module `Crypto`. Structure mirrors the stock redirect modules of the
X-Cart 5 / LiteCommerce core (`CDev\TwoCheckout`, `CDev\Moneybookers`,
`CDev\PaypalWPS`): processor extends `\XLite\Model\Payment\Base\WebBased`,
metadata in `Main.php`, payment-method fixtures + settings in `install.yaml`.

## Files

```
classes/XLite/Module/Paygate/Crypto/Main.php                          — module metadata
classes/XLite/Module/Paygate/Crypto/install.yaml                      — payment method + settings fixtures
classes/XLite/Module/Paygate/Crypto/Model/Payment/Processor/Paygate.php — processor
skins/admin/en/modules/Paygate/Crypto/config.tpl                      — admin settings form
```

## Installation

1. Copy the contents of `classes/` into `<xcart>/classes/` (so the module lands
   in `classes/XLite/Module/Paygate/Crypto/`) and `skins/` into `<xcart>/skins/`.
2. Rebuild the store cache: remove `var/datacache/` (or run
   `Tools -> Cache management` / `restoredb` depending on version) and open the
   storefront — X-Cart will re-deploy classes and pick the module up.
3. Enable the module: admin area, **Modules** (Extensions) — enable
   "Paygate crypto payments", let X-Cart rebuild.
4. Enable the payment method: **Store Setup -> Payment methods**, add/enable
   **Cryptocurrency (Paygate)**.

## Configuration

Payment method settings (from `install.yaml`, editable via the method's
Configure page):

| Setting      | Meaning                                        | Default              |
|--------------|------------------------------------------------|----------------------|
| `api_key`    | Merchant API key (`X-Api-Key` request header)  | —                    |
| `api_secret` | Webhook HMAC signing secret                    | —                    |
| `base_url`   | Paygate API base URL                           | `https://paygate.love` |

The method is reported as not configured until `api_key`, `api_secret` and
`base_url` are all set.

## Payment flow

1. Checkout: `doInitialPayment()` POSTs to `{base_url}/v1/checkouts` (cURL,
   JSON, `X-Api-Key` header):
   `{"amount","quote_currency","order_id","callback_url","success_url"}` where
   `order_id` is the X-Cart payment transaction id, `callback_url` comes from
   the core `getCallbackURL(null, true)` (the standard `callback` target with
   the transaction id embedded) and `success_url` from `getReturnURL(null, true)`.
2. On success the customer is redirected (plain GET) to the returned
   `checkout_url`; the transaction stays in progress (`PROLONGATION`). On API
   failure the transaction is `FAILED` with a note and logged detail.
3. Customer return (`processReturn`): does not confirm payment; the transaction
   is set to PENDING ("waiting for confirmation") unless the webhook has already
   finished it, or FAILED when returning via the cancel URL.
4. Webhook (`processCallback`): raw `php://input` is verified with
   `hash_equals(hash_hmac('sha256', raw, api_secret), $_SERVER['HTTP_X_SIGNATURE'])`.
   Invalid signature → transaction untouched, callback marked invalid, HTTP 401.

## Status mapping

| Paygate invoice status  | X-Cart transaction status                    |
|-------------------------|----------------------------------------------|
| `paid`, `overpaid`, `settled` | `STATUS_SUCCESS` (completed)           |
| `underpaid`             | `STATUS_PENDING` + note "manual review required" |
| `expired`, `cancelled`  | `STATUS_FAILED`                              |
| anything else (pending/detected/…) | `STATUS_PENDING`                  |

Idempotency: a transaction already in `STATUS_SUCCESS`/`STATUS_FAILED` is never
modified by later webhooks or customer returns.

## Security

- Webhook authenticity: HMAC-SHA256 over the raw body, constant-time compare
  (`hash_equals`); missing/invalid signature returns 401 and is logged as a
  possible hacking attempt via `setDetail` + `markCallbackRequestAsInvalid`.
- TLS certificate verification is enabled for outgoing API calls.
- API key/secret are stored as payment method settings (X-Cart standard).

## Known uncertainties

- The reference source is the public `litecommerce/core` repository (the XLite
  core X-Cart 5 was built on). The `\XLite\Model\Payment\Base\WebBased`
  processor API (`getFormURL`/`getFormFields`/`doInitialPayment`/
  `processReturn`/`processCallback`, `getReturnURL`/`getCallbackURL`, the
  transaction status constants) is the same in X-Cart 5.x, but later 5.3–5.5
  cores renamed templates from Flexy `.tpl` to Twig `.twig` — on 5.3+ the admin
  settings template may need conversion to
  `skins/admin/modules/Paygate/Crypto/config.twig` (Twig syntax), or use the
  default settings rendering.
- `Main.php` `getMajorVersion()` returns `'5.3'`; adjust to your core branch
  (X-Cart requires the module major version to match the core version).
- The `type: C` payment method classification and `install.yaml` fixture format
  follow the stock 2Checkout module; X-Cart 5.5 (service-based, composer
  modules) uses a different packaging (`config.yaml` + `composer.json`) and
  would need repackaging.
- `amount` is formatted with 2 decimals (as stock modules do); currencies with
  different precision (e.g. JPY, 0 decimals) would need
  `$currency->roundValue()`-based formatting.
