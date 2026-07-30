# Paygate for vBulletin (vB4 & vB5)

Crypto payment method for vBulletin Paid Subscriptions via [Paygate](https://paygate.love).
Two separate builds:

| vBulletin | File to install | Webhook (callback) endpoint |
|---|---|---|
| **4.2.x** | `vb4/includes/paymentapi/class_paygate.php` → `<forum>/includes/paymentapi/class_paygate.php` | `https://<forum>/payment_gateway.php?method=paygate` |
| **5.x (Connect)** | `vb5/core/includes/paymentapi/class_paygate.php` → `<forum>/core/includes/paymentapi/class_paygate.php` | `https://<forum>/core/payment_gateway.php?method=paygate` |

## How it plugs into vBulletin

vBulletin's paid-subscription payment methods are PHP classes
`vB_PaidSubscriptionMethod_<classname>` in `includes/paymentapi/class_<classname>.php`,
registered by a row in the `paymentapi` DB table. vB5 inherited this subsystem
from vB4 nearly unchanged inside `core/` — same base class, same
`verify_payment()` / `generate_form_html()` / `test()` contract, same
`paymentinfo` hash lookup and `paymenttransaction` de-dup — the entry point just
moves to `core/payment_gateway.php`.

Structure was replicated from real-world sources (mirrors of leaked/redistributed
vB payment classes):

- **vB4 reference** — `class_paypal2.php` (PHPKD "Paypal Payment API #2", a 1:1
  clone of the stock `class_paypal.php` structure):
  <https://github.com/phpkd/vbpy2/blob/master/upload/includes/paymentapi/class_paypal2.php>
- **vB5 reference** — `class_stripe.php` taken from vBulletin 5 core
  (`$Revision: 109629`) and repackaged for 4.2.5, proving the paymentapi layer
  is shared across vB4/vB5 (including `$this->registry->db` inside
  `verify_payment()`, `$form['action']`+`method=get` redirect checkout, and the
  serialized `settings` format in `paymentapi`):
  <https://github.com/ThatCatGuy/Stripe-Payment-Gateway-vBulletin-4.2.5>

## Installation

1. **Copy the class file** for your version (table above). Owner/permissions
   same as the neighbouring `class_paypal.php`.
2. **Register the method** — run the matching `install.sql`
   (`vb4/install.sql` or `vb5/install.sql`) against the forum DB. Add your
   table prefix if you have one. The `settings` blob is a PHP-serialized array
   in the exact format the stock methods use, so the fields appear as normal
   inputs in AdminCP.
3. **Configure** in AdminCP → Paid Subscriptions → **Payment API Manager** →
   *Paygate (Crypto)* → Edit:
   - `api_key` — merchant API key from your Paygate dashboard
   - `api_secret` — webhook HMAC secret from your Paygate dashboard
   - `base_url` — default `https://paygate.love`
   Set **Active = Yes**. (Importing/activating any payment API flips the global
   `subscriptionmethods` option; editing and saving via Payment API Manager
   handles this, same as for PayPal.)
4. **Point Paygate at the webhook** — in checkout creation we already pass
   `callback_url` per-invoice, so no dashboard-side webhook config is required
   beyond having the HMAC secret match `api_secret`.
5. Create a subscription (AdminCP → Paid Subscriptions → Subscription Manager)
   in one of the currencies listed for the method (`usd,eur,gbp,aud,cad` by
   default — edit the `currency` column in `paymentapi` to change).

## Payment flow

1. Member picks a subscription (`payments.php` on vB4, Settings → Subscriptions
   on vB5) and chooses *Paygate (Crypto)*.
2. `generate_form_html($hash, $cost, $currency, ...)` — server-side
   `POST {base_url}/v1/checkouts` with header `X-Api-Key` and JSON:
   ```json
   {
     "amount": "12.34",
     "quote_currency": "USD",
     "order_id": "<vB paymentinfo hash>",
     "callback_url": "https://forum/.../payment_gateway.php?method=paygate",
     "success_url": "https://forum/..."
   }
   ```
   `order_id` is the **`hash`** vBulletin generated in its `paymentinfo` table
   for this order — the same key the stock PayPal class round-trips in
   `item_number`. Response `{"checkout_url": "..."}` → the form redirects the
   member to the hosted checkout (`$form['action']`, `method=get` — identical
   pattern to the official Stripe Checkout class).
3. Paygate confirms payment on-chain and POSTs the webhook to
   `payment_gateway.php?method=paygate` with header `X-Signature`.
4. `verify_payment()`:
   - reads the **raw body** (`php://input`) and checks
     `hash_equals(hash_hmac('sha256', $raw, api_secret), X-Signature)` —
     constant-time, no processing on failure;
   - parses `{"invoice": {"id", "order_id", "status", ...}}`;
   - looks up `paymentinfo` by `hash = order_id`;
   - sets `transaction_id = invoice.id`;
   - maps status (below) and returns; `payment_gateway.php` then activates the
     subscription, logs to `paymenttransaction`, and emails the admin.

### Status mapping

| Paygate invoice status | vB result |
|---|---|
| `paid`, `overpaid`, `settled` | `type = 1` — payment valid, subscription activated |
| `underpaid`, `expired`, `cancelled` | rejected (`error_code = payment_not_completed_*`), nothing activated |
| anything else | rejected (`unhandled_payment_status`) |

Note: a not-completed invoice is deliberately **not** reported as `type = 2`
(reversal) — in vBulletin type 2 revokes an already-granted subscription, which
never happened here.

### Idempotency

The Paygate **invoice id** is used as vBulletin's transaction id. vBulletin's
gateway records every processed transaction in `paymenttransaction` and bounces
duplicates, so replayed/duplicate webhooks (e.g. `paid` followed by `settled`
for the same invoice) are ignored after the first activation — exactly how
duplicate PayPal IPNs are handled.

## Security

- Webhook authenticity: HMAC-SHA256 over the raw body, verified with
  `hash_equals` (constant-time). No signature / wrong signature → hard reject,
  no DB writes.
- All outbound cURL: `CURLOPT_SSL_VERIFYPEER = true`, `SSL_VERIFYHOST = 2`.
- `order_id` from the webhook is passed through `escape_string()` before the
  `paymentinfo` lookup.
- The API key never appears client-side — checkout creation happens
  server-to-server.
- Keep `api_secret` distinct from `api_key`; rotating either is just an
  AdminCP edit.

## Not verified on a live installation — honest caveats

Neither module has been run against a real vB 4.2.x or vB 5.x forum
(proprietary software; we have no licensed install). PHP syntax is lint-checked
(php -l, PHP 8.2) and the structure mirrors the referenced real classes 1:1,
but the following are unverified assumptions, per version:

**Both versions**
- `payment_gateway.php` dispatch on the `method` request parameter and its
  duplicate-`transactionid` bounce are implemented per the stock PayPal flow as
  commonly documented/mirrored, but we could not obtain the original
  `payment_gateway.php` itself to re-read it line-by-line.
- The exact contents of Paygate's webhook `invoice` object beyond
  `id`/`order_id`/`status` (`amount`, `quote_currency`) are read defensively;
  if absent, vB falls back to the subscription's configured cost for logging.
- No amount cross-check against the subscription `cost` blob is performed —
  we trust our own gateway's `paid/underpaid` verdict (Paygate enforces amount
  server-side). The stock PayPal class does compare amounts; add it if you
  want defense-in-depth against a compromised gateway account.
- `test()` only checks settings presence + HTTPS reachability of `base_url`;
  it does not exercise an authenticated endpoint.

**vB4 specifics**
- Written against the 4.2.x base class as evidenced by `class_paypal2.php`
  (4.0-era) and the 4.2.5 Stripe port; no custom constructor is declared, so
  whatever constructor signature the base class has (it changed between 4.0
  and 4.2.5) is inherited — this is the safest cross-4.x choice but untested
  on 4.2.0–4.2.3.
- `success_url` returns the member to `payments.php`; some templates may
  prefer `payments.php?do=complete`.

**vB5 specifics**
- The claim "vB5 keeps `paymentapi` in `core/includes/paymentapi/` with the
  same class contract" is confirmed **indirectly**: the ThatCatGuy repo ships a
  `class_stripe.php` explicitly extracted from vBulletin 5 core (rev 109629)
  in that same layout, using `$this->registry->db` inside `verify_payment()`.
  We could not find a full vB5 core tree mirror to diff, so the install path
  `core/includes/paymentapi/` and the `core/payment_gateway.php` endpoint
  should be double-checked against your actual vB5 file tree before go-live.
- `vB::getDatastore()->getOption('bburl')` is used with a legacy
  `registry->options` fallback; on very old 5.0.x builds verify `bburl`
  resolves to the frontend root (the `/core/...` callback path assumes the
  standard layout where `core/` is web-reachable under the forum root).
- `success_url` points at `/settings/subscriptions`; adjust for custom routes.
- Newer vB5 (5.6+) added extra optional methods on payment classes
  (`cancelRemoteSubscription`, webhook-vs-redirect split as in the Stripe
  class). They are optional; we don't implement recurring, so they're omitted.

If any of these bite on a real install, the fix will be local to the single
class file — the webhook/HMAC/checkout logic is self-contained.
