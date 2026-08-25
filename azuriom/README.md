# Paygate payment method for Azuriom (Shop plugin)

Crypto payments via [paygate.love](https://paygate.love) for the [Azuriom](https://azuriom.com) game-server CMS, integrated into its official [Shop plugin](https://github.com/Azuriom/Plugin-Shop).

This ships as a **standalone Azuriom plugin** that self-registers its payment method into the Shop — no manual edits to Plugin-Shop files, and nothing to re-apply after Shop updates.

## Files

- `plugin.json` — plugin manifest; declares the `shop` dependency and the service provider.
- `src/Providers/PaygateServiceProvider.php` — boots the plugin and registers the payment method into the Shop's `PaymentManager` via `registerPaymentMethod()`.
- `src/Payment/PaygateMethod.php` — payment method class (`extends Azuriom\Plugin\Shop\Payment\PaymentMethod`), mirrors the structure of the built-in methods (Mollie/Xsolla).
- `resources/views/admin/gateway.blade.php` — admin settings form (view namespace `paygate::admin.gateway`).

## Installation (recommended — update-safe)

1. Copy this `azuriom/` directory into your Azuriom install as `plugins/paygate/`.
2. Admin panel → **Plugins** → enable **Paygate — Crypto Payments** (the Shop plugin must be installed and enabled first).

That's it. On boot, `PaygateServiceProvider` calls
`PaymentManager::registerPaymentMethod('paygate', PaygateMethod::class)`, so the method
appears in **Shop → Settings → Payment gateways** automatically. Shop plugin updates do
**not** wipe it, because nothing was patched into Plugin-Shop's own files.

This is the same self-registration pattern the built-in gateways and third-party methods
(e.g. Dedipass) use — `registerPaymentMethod(string $id, string $method)` is the Shop
plugin's public extension point.

> Compatibility note: `PaymentManager` is resolved from the container. The provider hooks
> `resolving(PaymentManager::class, …)` **and** registers immediately if it was already
> resolved, so the method shows up whether your Shop version binds it as a singleton or
> resolves it per-request. If a very old Shop version lacks `registerPaymentMethod()`, the
> provider degrades gracefully (no-op) — use the legacy patch below in that case.

### Legacy / manual fallback (only if auto-registration is unavailable)

For Shop versions without `registerPaymentMethod()`, you can still patch the method in
directly. Downside: **overwritten on Shop plugin updates — re-apply after each update.**

1. Copy `src/Payment/PaygateMethod.php` to `plugins/shop/src/Payment/Method/PaygateMethod.php`
   and change its namespace line to `Azuriom\Plugin\Shop\Payment\Method`.
2. Copy `resources/views/admin/gateway.blade.php` to
   `plugins/shop/resources/views/admin/gateways/methods/paygate.blade.php`, and change the
   method's `view()` return to `'shop::admin.gateways.methods.paygate'`.
3. Register the method in `plugins/shop/src/Payment/PaymentManager.php` — add to the
   collection in `__construct()`:
   ```php
   'paygate' => \Azuriom\Plugin\Shop\Payment\Method\PaygateMethod::class,
   ```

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
| `paid`, `overpaid`, `settled` | `processPayment($payment, $invoiceId)` → delivers the order. Idempotent: already-completed payments return 200 with no redelivery. Amount is verified against the Shop payment before delivery. |
| `underpaid` | Logged, invoice id stored in `transaction_id`, payment stays `pending` for manual review. Returns 200. |
| `expired`, `cancelled` | Payment marked `error` via the base class `invalidPayment()` helper (no-op if already completed). |
| anything else | Acknowledged with 200 and ignored. |

## Security notes

- Webhook authenticity: constant-time `hash_equals()` against HMAC-SHA256 of the **raw** request body — the payload cannot be forged or replayed with modified content without the secret.
- The `order_id` is our own Payment id; delivery only happens for payments in `pending` state (base-class guard) and only after the invoice amount matches, so replaying a valid `paid` webhook cannot double-deliver.
- API key is only sent server-to-server over HTTPS.

## Uncertainties

- The exact JSON shape of the `POST /v1/checkouts` **response** is assumed to expose top-level `checkout_url` and invoice `id`; verify against the Paygate API spec and adjust `startPayment()` if the fields are nested.
- Webhook signature encoding assumed lowercase hex (PHP `hash_hmac()` default). If Paygate signs with base64 or a prefix (`sha256=`), adjust the comparison.
- Tested against Plugin-Shop `master` (July 2026); older Shop versions may differ (e.g. `notification()` signature).
