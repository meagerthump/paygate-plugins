# Paygate payment method for Azuriom (Shop plugin)

Crypto payments via [paygate.love](https://paygate.love) for the [Azuriom](https://azuriom.com) game-server CMS, integrated into its official [Shop plugin](https://github.com/Azuriom/Plugin-Shop).

## Files

- `src/PaygateMethod.php` — payment method class (`extends Azuriom\Plugin\Shop\Payment\PaymentMethod`), mirrors the structure of the built-in methods (Mollie/Xsolla).
- `resources/views/admin/gateways/methods/paygate.blade.php` — admin settings form (same markup conventions as the built-in gateway views).

## Installation

Azuriom's Shop plugin has no auto-discovery of external payment methods — a method must end up in `PaymentManager`'s method map. Two honest options:

### Option A — patch into Plugin-Shop (simplest)

1. Copy `src/PaygateMethod.php` to `plugins/shop/src/Payment/Method/PaygateMethod.php` (namespace already matches `Azuriom\Plugin\Shop\Payment\Method`).
2. Copy `resources/views/admin/gateways/methods/paygate.blade.php` to `plugins/shop/resources/views/admin/gateways/methods/paygate.blade.php`.
3. Register the method in `plugins/shop/src/Payment/PaymentManager.php` — add to the collection in `__construct()`:
   ```php
   'paygate' => \Azuriom\Plugin\Shop\Payment\Method\PaygateMethod::class,
   ```

Downside: overwritten on Shop plugin updates — re-apply after each update.

### Option B — separate Azuriom plugin (update-safe)

Create a minimal Azuriom plugin (see [azuriom.com/docs/plugins](https://azuriom.com/docs/plugins)) that depends on the shop plugin, keep `PaygateMethod.php` in your plugin's namespace (adjust the `namespace` line), point `view()` to your plugin's view (e.g. `return 'paygate::admin.gateway';`), and in your plugin's ServiceProvider `boot()`:

```php
use Azuriom\Plugin\Shop\Payment\PaymentManager;

$this->app->make(PaymentManager::class)->registerPaymentMethod('paygate', PaygateMethod::class);
```

`PaymentManager::registerPaymentMethod(string $id, string $method)` is the public extension point (verified in Plugin-Shop master). Note: `PaymentManager` is resolved from the container; whether it is bound as a singleton in your Shop plugin version affects when registration must happen — if the method does not appear in the admin gateway list, register earlier (e.g. via a container `resolving()` hook on `PaymentManager`).

## Configuration

Admin panel → Shop → Settings → Payment gateways → add **Paygate**:

- **API key** — merchant API key from your Paygate dashboard (sent as `X-Api-Key`).
- **API secret** — webhook signing secret (HMAC-SHA256 of the raw callback body).
- **Base URL** — defaults to `https://paygate.love`; change only for self-hosted/staging instances.

## Payment flow

1. `startPayment(Cart, float, string)` creates a pending Shop `Payment` (`$this->createPayment(...)`), then `POST {base_url}/v1/checkouts` with `X-Api-Key` and JSON: `amount` (string, 2 decimals), `quote_currency` (shop currency), `order_id` (the Payment id), `description`, `callback_url` (`route('shop.payments.notification', ['gateway' => 'paygate'])`), `success_url` (`route('shop.payments.success', ...)`). The buyer is redirected to the returned `checkout_url`.
2. Paygate calls the webhook with raw JSON `{"invoice": {"id", "order_id", "status", ...}}` and header `X-Signature = hex(hmac_sha256(raw_body, api_secret))`. Invalid/missing signature → HTTP 401, nothing is touched.

## Status mapping

| Paygate invoice status | Action |
|---|---|
| `paid`, `overpaid`, `settled` | `processPayment($payment, $invoiceId)` → delivers the order. Idempotent: already-completed payments return 200 with no redelivery. |
| `underpaid` | Logged, invoice id stored in `transaction_id`, payment stays `pending` for manual review. Returns 200. |
| `expired`, `cancelled` | Payment marked `error` via the base class `invalidPayment()` helper (no-op if already completed). |
| anything else | Acknowledged with 200 and ignored. |

## Security notes

- Webhook authenticity: constant-time `hash_equals()` against HMAC-SHA256 of the **raw** request body — the payload cannot be forged or replayed with modified content without the secret.
- The `order_id` is our own Payment id; delivery only happens for payments in `pending` state (base-class guard), so replaying a valid `paid` webhook cannot double-deliver.
- API key is only sent server-to-server over HTTPS.

## Uncertainties

- The exact JSON shape of the `POST /v1/checkouts` **response** is assumed to expose top-level `checkout_url` and invoice `id`; verify against the Paygate API spec and adjust `startPayment()` if the fields are nested.
- Webhook signature encoding assumed lowercase hex (PHP `hash_hmac()` default). If Paygate signs with base64 or a prefix (`sha256=`), adjust the comparison.
- Whether replayed `expired` webhooks should mark a payment `error` after an earlier `underpaid` is a product decision; current code follows the built-in methods' `invalidPayment()` convention.
- Tested against Plugin-Shop `master` (July 2026); older Shop versions may differ (e.g. `notification()` signature).
