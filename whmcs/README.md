# Paygate — WHMCS Crypto Gateway Module

Thin third-party payment-gateway module that lets a WHMCS install accept
crypto via Paygate's hosted checkout (https://paygate.love).

## Install

1. Copy the module files into your WHMCS root, preserving structure:
   - `modules/gateways/paygate.php`
   - `modules/gateways/callback/paygate.php`
2. In the WHMCS admin: **Setup → Payments → Payment Gateways → All Payment Gateways**, click **Paygate — Crypto** to activate it.
3. Fill in:
   - **API Base URL** — `https://paygate.love` (default; leave unless told otherwise).
   - **API Key** — from your Paygate cabinet → Settings → API.
   - **API Secret** — from the same place; used to verify webhook signatures.
4. Save. No webhook URL configuration is needed in Paygate — the module sends its
   callback URL (`{systemurl}/modules/gateways/callback/paygate.php`) with each checkout.

## How it works

- `paygate_link()` calls `POST {base}/v1/checkouts` (header `X-Api-Key`) and renders a
  "Pay with Crypto" button that redirects the client to the returned `checkout_url`.
- `callback/paygate.php` receives the Paygate webhook, verifies the `X-Signature`
  HMAC-SHA256 over the raw body using your API Secret (`hash_equals`), and on
  `paid` / `overpaid` / `settled` records the payment via `addInvoicePayment`.
  The Paygate invoice id is used as the WHMCS transaction id, so replays are
  idempotent (`checkCbTransID`).

The `order_id` sent to Paygate is `"<systemurl-host>:<invoiceid>"` so it stays unique
per install; the callback strips the prefix to recover the WHMCS invoice id.
