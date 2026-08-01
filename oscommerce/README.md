# Paygate for osCommerce

Crypto-payment module for **osCommerce Online Merchant v2.3.x** (developed and
patterned against the v2.3.4.1 sources: `moneyorder.php` for the module
skeleton, `paypal_standard.php` + `ext/modules/payment/paypal/standard_ipn.php`
for the redirect/notification flow).

> **Not for Phoenix / osCommerce 4.** Phoenix 1.x moved to a different module
> API (namespaced abstract classes, `.txt` language files — see the current
> `oscommerce2` master branch, which only ships `cod` and `sage_pay_*` in the
> new style). This module targets the classic 2.3.x line only.

## Files

```
catalog/includes/modules/payment/paygate.php              — payment module class
catalog/includes/languages/english/modules/payment/paygate.php — language defines
catalog/ext/modules/payment/paygate/callback.php          — signed webhook handler
```

## Installation

1. Copy the contents of `paygate/catalog/` over your store's catalog root
   (the directory containing `includes/`, `ext/`, `checkout_process.php`).
   No core files are modified.
2. Admin → **Modules → Payment → Install Module** → select **Paygate
   (Cryptocurrency)** → **Install Module**.
3. Configure:
   - **Enable Paygate Module** — True
   - **API Key** — your Paygate API key (sent as `X-Api-Key`)
   - **API Secret** — used to verify the webhook `X-Signature` HMAC
   - **Base URL** — `https://paygate.love` (default)
   - **Set Paid Order Status** — status applied when Paygate confirms
     payment (default `2` = Processing)
   - **Sort order** — display position at checkout

## How it works (and its limitations)

This module uses the honest `paypal_standard`-style pattern for external
redirect gateways on 2.3.x, where **the osCommerce order is created only when
the customer returns** to `checkout_process.php`:

1. Customer clicks **Confirm Order** → `before_process()` calls
   `POST {base}/v1/checkouts` with
   `{"amount", "quote_currency", "order_id", "callback_url", "success_url"}`.
   `amount` is the order total converted to the order's display currency;
   `order_id` is a unique reference (`cartID` + random suffix) kept in the
   session. The customer is `tep_redirect()`ed to `checkout_url`.
2. Paygate sends the customer back to
   `checkout_process.php?paygate_return=1`; on this second pass the order is
   created normally by `checkout_process`, and `after_process()` writes an
   `orders_status_history` comment `[ref <reference>] [checkout <id>]`.
3. The **webhook** `ext/modules/payment/paygate/callback.php` (source of
   truth) verifies `X-Signature` = `hash_hmac('sha256', rawBody, API_SECRET)`
   with `hash_equals()` (401 on failure), finds the order by the `[ref …]`
   history comment, and maps invoice status:

   | Paygate status              | Order action                                                    |
   |-----------------------------|-----------------------------------------------------------------|
   | `paid`, `overpaid`, `settled` | set **Paid Order Status** (default Processing) + history `[invoice <id>]`, customer notified |
   | `underpaid`                 | set status **On Hold** if such a status exists, else keep current status; history comment for manual review |
   | `expired`, `cancelled`      | set status **Cancelled** if it exists (and order not already paid), else keep current status |

   Duplicate webhook deliveries are detected by an existing
   `[invoice <id>]` history comment → answered `200` and skipped.

### Known limitations (inherent to the 2.3.x pattern)

- **No order exists until the customer returns.** If the customer pays but
  never comes back (closed tab, lost session cookie), there is no order for
  the webhook to update. The webhook answers `409` in that case so Paygate
  retries; if the customer never returns, reconcile manually from the Paygate
  dashboard (the `order_id` reference contains the cartID). To make this
  easier, every verified `paid`/`overpaid`/`settled` webhook that finds no
  matching order is also stored in the `paygate_pending_payments` table
  (created automatically: `ref`, `invoice_id`, `amount`, `currency`,
  `raw_payload`, `created_at`) — check that table periodically and create /
  update the affected orders by hand.
- The return trip depends on the customer's **session cookie** surviving the
  external redirect (same limitation as stock `paypal_standard` with `rm=2`).
- An order created on return is initially unpaid ("awaiting confirmation")
  until the webhook fires — do not ship on order creation, ship on the
  webhook-driven paid status.
- Stock 2.3.x ships only Pending/Processing/Delivered statuses. Create
  **On Hold** and **Cancelled** statuses (Admin → Localization → Orders
  Status) to get the full underpaid/expired mapping; otherwise those events
  are recorded as history comments without a status change.

## Security

- Webhook authenticated with constant-time HMAC-SHA256 comparison over the
  raw body; missing/invalid signature → `401`, body ignored.
- `curl` calls use `CURLOPT_SSL_VERIFYPEER = true`.
- All values interpolated into SQL go through `tep_db_input()` /
  `(int)` casts; the invoice id is additionally whitelisted to
  `[A-Za-z0-9_-]`.
- API key/secret live only in the `configuration` table (standard osCommerce
  practice; note the stock admin shows configuration values in plain text).

## Compatibility

- PHP: written to run on PHP 5.6–8.x (`__construct` + legacy-named alias,
  no short arrays required by the host, `hash_equals`/`hash_hmac` require
  PHP ≥ 5.6). Syntax-checked with `php -l` on PHP 8.2.
- osCommerce: 2.3.3–2.3.4.1 (uses `$HTTP_GET_VARS` with `$_GET` fallback).

## Uncertainties

- Webhook payload is assumed to be `{"invoice": {"id", "order_id",
  "status", …}}` (matches the Paygate OpenCart/WHMCS plugins in this repo);
  verify against the current gateway version before release.
- `GET`-side verification of a checkout is not performed on return (no
  documented read endpoint was relied upon); payment truth comes solely from
  the webhook.
- Not tested against a live 2.3.x install in this pass — syntax-linted only.
