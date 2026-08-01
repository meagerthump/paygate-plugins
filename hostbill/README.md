# Paygate — Crypto Payments for HostBill (free bridge)

Accept crypto (USDT, USDC, BTC, ETH, TON, TRON and 40+ coins) on **HostBill**
without buying HostBill's paid *Special SDK* gateway licence.

This is a small self-hosted **bridge**, not a native gateway module. It uses
only HostBill's free extensibility surface — the **Admin API** + a **Callback
URL** — which every HostBill licence includes:

1. The customer opens a **Pay with Crypto** link on their invoice.
2. `pay.php` reads the invoice via the Admin API, creates a Paygate hosted
   checkout, and redirects the customer to it.
3. The customer pays; Paygate confirms on-chain and calls `callback.php`.
4. `callback.php` verifies the signature and records the payment against the
   invoice with `addInvoicePayment` — the invoice flips to **Paid**.

## Install

1. Copy this `hostbill/` folder somewhere web-accessible, e.g.
   `https://billing.example.com/paygate/`.
2. In HostBill: **Settings → API** → create an API user, note the **API ID**
   and **API key**, and whitelist the IP of the server hosting these files.
3. Copy `config.sample.php` → `config.php` and fill in:
   - HostBill API URL / ID / key
   - Paygate base URL, API key, API secret (Paygate cabinet → Settings → API)
   - a long random `link_secret` (`php -r "echo bin2hex(random_bytes(32));"`)
4. In Paygate, set the store **webhook / callback URL** to
   `https://billing.example.com/paygate/callback.php`.

## Add the "Pay with Crypto" link to invoices

The pay link for an invoice is:

```
https://billing.example.com/paygate/pay.php?invoice_id=<ID>&token=<TOKEN>
```

where `<TOKEN>` is `hash_hmac('sha256', 'invoice:'.<ID>, link_secret)`. The
token stops anyone from paying/enumerating arbitrary invoices. Two ways to
surface it:

- **Client-area hook** (recommended): add a HostBill hook on
  `ClientAreaPageViewInvoice` that appends the button. A ready snippet is in
  `hooks/paygate_button.php` — drop it into HostBill's `includes/hooks/`.
- **Manual**: generate the link server-side and email/show it to the customer.

## Security

- Webhook body is verified with `HMAC-SHA256(rawBody, api_secret)` before
  anything is recorded.
- Pay links are signed; `config.php` holds all secrets and is git-ignored.
- Payment recording is idempotent (checks existing status/transactions first).
- All outbound calls pin TLS (`SSL_VERIFYPEER` + `VERIFYHOST=2`).

## Why not a native module?

HostBill's own gateway-module framework requires the paid *Special SDK* licence
(for licence holders only). This bridge delivers the same end result — invoices
auto-close on crypto payment — using the free API. The only cosmetic tradeoff:
crypto appears as a link/button on the invoice rather than as a built-in entry
in the payment-method dropdown.
