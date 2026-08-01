# Paygate — Crypto Payments for BigCommerce (self-hosted bridge)

Accept BTC, ETH, USDT and 50+ cryptocurrencies on any BigCommerce store —
**without** the partner-gated payments integration and without app-store
review. This is a small self-hosted PHP bridge that uses only self-serve
BigCommerce features: a **store-level API account** and the **Orders V2 API**.

## How it works

1. The merchant enables an **offline payment method** renamed to something
   like *"Cryptocurrency (Paygate)"*. BigCommerce places such orders in
   **Awaiting Payment** (`status_id 7`).
2. On the order-confirmation page (via Script Manager) — or in a follow-up
   email — the buyer gets a **"Pay with Crypto"** link to this bridge.
3. `pay.php` verifies the signed link, fetches the order over the Orders V2
   API, confirms it is still Awaiting Payment, creates a Paygate hosted
   checkout for `total_inc_tax` in the order's `currency_code`, and redirects
   the buyer.
4. When the crypto payment confirms, Paygate calls `callback.php`
   (HMAC-verified webhook). The bridge re-checks the order and moves it to
   **Awaiting Fulfillment** (`status_id 11`), appending the Paygate invoice id
   to the order's `staff_notes`.

Files:

| File | Purpose |
|---|---|
| `pay.php` | Buyer entry point — signed link → Paygate checkout redirect |
| `go.php` | Server-side signer/redirect used by the confirmation-page snippet |
| `callback.php` | Paygate webhook receiver — marks the order paid |
| `paygate_lib.php` | Shared helpers + BigCommerce API client |
| `config.sample.php` | Copy to `config.php` (git-ignored) and fill in |
| `snippet.html` | Script-Manager snippet rendering the pay button |

## Setup

### 0. Host the bridge

Upload this directory to any PHP 7.2+ host with cURL, reachable over
**HTTPS** (e.g. `https://pay.example.com/bigcommerce/`). Then:

```bash
cp config.sample.php config.php
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"   # → link_secret
```

### 1. Create a store-level API account

Control panel → **Settings → Store-level API accounts → Create API account**
(token type: V2/V3 API token). Scopes:

- **Orders — modify** (`store_v2_orders`) — required (read order + set status).
- **Content → Checkout content — modify** — only if you will install the
  snippet via the Scripts *API* instead of the Script Manager UI.

Copy the **access token** and the **store hash** (the `{hash}` in
`https://api.bigcommerce.com/stores/{hash}/v3/`) into `config.php`. Note:
scopes cannot be changed after creation — recreate the account if you missed
one.

### 2. Create the offline payment method

Control panel → **Settings → Payments** → enable an **offline** method
(e.g. *Check* / *Money Order* / *Pay in Store*) and set its display
name/instructions to **"Cryptocurrency (Paygate)"**, with instruction text
like *"Click 'Pay with Crypto' on the next page, or use the payment link in
your confirmation email."* Orders placed with it land in **Awaiting Payment**
and no card is charged.

> Heads-up: how freely the offline method can be renamed varies by method and
> control-panel version — verify the checkout wording on your own store.

### 3. Show the "Pay with Crypto" button

**Option A — Script Manager (recommended, no extra scope):**
Storefront → **Script Manager → Create a Script** → placement *Footer*,
location *Order confirmation*, type *Script*; paste the `<script>` block from
`snippet.html` (set `BRIDGE_URL` first). Requires **Optimized One-Page
Checkout** (default on modern stores) — scripts do not render on legacy
checkout confirmation pages.

**Option B — Scripts API:** `POST /v3/content/scripts` with
`"visibility": "order_confirmation"` (see the comment in `snippet.html`).

**Option C — email link:** put a link in your "order received" email or send
it manually. Generate the signed link server-side:

```bash
php -r '$c = require "config.php"; $id = (int) $argv[1];
  echo "https://pay.example.com/bigcommerce/pay.php?order_id=$id&token=",
    hash_hmac("sha256", "bc-order:$id", $c["link_secret"]), PHP_EOL;' 123
```

**How the token gets to the browser (and the tradeoff).** The pay link is
protected by an HMAC (`link_secret`) so order ids cannot be enumerated.
Storefront JavaScript cannot compute that HMAC without leaking the secret, so
the confirmation-page snippet links to `go.php`, which signs **server-side**
and 302-redirects to `pay.php`. Tradeoff: `go.php` will mint a link for any
order id, so for this flow the HMAC's anti-enumeration value is reduced —
`go.php` mitigates by answering a uniform 404 unless the order exists **and**
is still Awaiting Payment, and it never echoes order data (an attacker can at
most start a checkout for an unpaid order, which reveals its total on the
Paygate page). If that is unacceptable, delete `go.php` and use the email
flow only, where the token is computed out-of-band.

### 4. Point the Paygate webhook at the bridge

In your Paygate merchant dashboard set the API credentials and make sure the
callback can reach `https://pay.example.com/bigcommerce/callback.php` (the
bridge also passes `callback_url` per checkout). Fill `paygate_api_key`,
`paygate_api_secret`, `success_url` in `config.php`.

### 5. Test

1. Place a test order with the crypto offline method → order shows
   **Awaiting Payment**.
2. Open the confirmation page → click **Pay with Crypto** → you land on the
   Paygate hosted checkout with the correct amount/currency.
3. Pay (or simulate) → within a minute the order flips to
   **Awaiting Fulfillment** with a `staff_notes` line
   `Paygate: crypto payment received — … (invoice …)`.

## Behaviour details

- **Idempotent webhook:** per-transaction `flock` + live status re-check +
  invoice-id scan of `staff_notes`; duplicate deliveries are ACKed without a
  second update. Transport failures return 502 so Paygate retries.
- **Underpayment:** order stays Awaiting Payment; a staff note flags it for
  human review.
- **Currency:** charged in the order's display `currency_code` for
  `total_inc_tax` (offline orders carry no captured funds, so total = due).
- All HTTP calls use `CURLOPT_SSL_VERIFYPEER` + `VERIFYHOST=2` and timeouts;
  webhook signatures are verified with `hash_equals`.

## Honest limitations

- **Not in the payment-method dropdown.** Native payment-provider slots are
  partner-gated on BigCommerce; this bridge is the standard self-serve
  workaround (an offline method + post-checkout pay link). The buyer pays in
  a second step, so some will drop off — the follow-up email link recovers
  most of them.
- The order total is authoritative at pay time; if staff edit the order after
  checkout but before payment, the buyer pays the *current* total.
- No automatic refunds — handle crypto refunds from the Paygate dashboard and
  the BigCommerce order manually.
- `staff_notes` is a single text field (there is no API to create order
  *messages*), so payment evidence is appended there.
- Script rendering on the confirmation page requires Optimized One-Page
  Checkout; headless/custom-checkout stores should use the email-link flow.
- Renaming/relabelling offline methods is done in the control panel UI and
  its flexibility isn't formally documented — check your store's checkout.
