# Paygate gateway for Paymenter

Crypto payment gateway extension for [Paymenter](https://paymenter.org) (v1, Laravel-based).
Redirects the customer to a Paygate hosted checkout and marks the invoice paid via a
HMAC-signed webhook.

## Installation

Copy the `Paygate` folder into your Paymenter installation's gateway extensions directory:

```bash
cp -r Paygate /var/www/paymenter/extensions/Gateways/Paygate
```

The resulting layout must be:

```
extensions/Gateways/Paygate/Paygate.php
extensions/Gateways/Paygate/routes.php
```

Then in the Paymenter admin panel: **Admin → Gateways → Create**, pick the
`Paygate` extension, fill in the settings and enable it.
(If the extension does not appear, clear caches: `php artisan optimize:clear`.)

## Configuration

| Setting      | Description                                                                 |
|--------------|-----------------------------------------------------------------------------|
| `api_key`    | Paygate API key — sent as `X-Api-Key` when creating checkouts.              |
| `api_secret` | Webhook signing secret — used to verify `X-Signature` (HMAC-SHA256).        |
| `base_url`   | Paygate API base URL. Default `https://paygate.love`.                       |

Both keys are issued in the Paygate merchant dashboard.

## Payment flow

1. Customer selects Paygate on an invoice; the extension calls
   `POST {base_url}/v1/checkouts` with the invoice amount, currency, Paymenter
   invoice id (`order_id`), the extension's webhook URL (`callback_url`) and a
   `success_url` back to the invoice page.
2. The customer is redirected to the returned `checkout_url` and pays in crypto.
3. Paygate POSTs a webhook to
   `https://your-panel/extensions/gateways/paygate/webhook`
   with a raw JSON body and `X-Signature: hex(hmac_sha256(body, api_secret))`.
4. On valid signature, the invoice is settled via `ExtensionHelper::addPayment`.

## Status mapping

| Paygate status              | Action in Paymenter                                        |
|-----------------------------|------------------------------------------------------------|
| `paid`, `overpaid`, `settled` | Invoice marked paid (payment recorded for the remaining amount). |
| `underpaid`                 | No payment recorded; warning written to the Laravel log for manual review. |
| `expired`, `cancelled`      | Ignored.                                                   |

## Security & idempotency

- Webhook signature verified with `hash_equals` against HMAC-SHA256 of the **raw**
  request body; invalid or missing signatures get `401` and no side effects.
- Replayed webhooks are safe: payments are keyed by the Paygate invoice id
  (`transaction_id`), already-recorded or fully-paid invoices are skipped, and
  Paymenter's `addPayment` additionally upserts by transaction id under a DB lock.
- The webhook route bypasses CSRF only (standard for gateway callbacks), nothing else.

## Requirements

- Paymenter v1 (extensions under `extensions/Gateways/*`, `App\Classes\Extension\Gateway` API)
- PHP 8.1+
