=== Paygate for Easy Digital Downloads ===
Contributors: paygate
Tags: easy-digital-downloads, edd, cryptocurrency, bitcoin, usdt, crypto, ton, tron, ethereum, payments
Requires at least: 5.6
Tested up to: 6.6
Requires PHP: 7.4
Stable tag: 1.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept non-custodial cryptocurrency payments (USDT, BTC, ETH, TON, TRX and more) in Easy Digital Downloads via Paygate. Low fees, no chargebacks.

== Description ==

Paygate lets your Easy Digital Downloads (EDD) store accept cryptocurrency payments through a secure hosted checkout. The customer picks their coin and network on Paygate's page and pays; your EDD order is completed automatically via a signed webhook.

* Non-custodial crypto acceptance — funds settle to your Paygate account.
* Supports popular assets: USDT (TRC-20/ERC-20/TON), BTC, ETH, TON, TRX and more.
* Low processing fees and no chargebacks — crypto payments are final.
* Hosted checkout: no card data or private keys touch your server.
* Webhook payments confirmed with HMAC-SHA256 signatures and replay protection.
* EDD 3.x orders schema, with automatic fallback to the EDD < 3.0 payments schema.

== Installation ==

1. Upload the `paygate-for-edd` folder to `/wp-content/plugins/`, or install the ZIP via Plugins → Add New → Upload.
2. Activate the plugin.
3. Go to Downloads → Settings → Payment Gateways and enable "Paygate — Crypto Payments".
4. Open the "Paygate" gateway subsection and paste your **API Base URL** (default `https://paygate.love`), **API Key**, and **API Secret** from your Paygate cabinet (Settings → API).
5. Save. No webhook URL setup is required in your Paygate cabinet — the plugin sends its callback URL (`{your-site}/index.php?edd-listener=paygate`) with every checkout.

== Frequently Asked Questions ==

= Which cryptocurrencies are supported? =
USDT (TRC-20/ERC-20/TON), BTC, ETH, TON, TRX and other assets offered on the Paygate checkout.

= Is it custodial? =
Payments settle to your Paygate account; no card data or private keys are stored on your EDD site.

= How is a payment confirmed? =
Paygate sends a signed webhook (HMAC-SHA256 over the raw body using your API Secret). The plugin verifies the signature, applies idempotency by webhook id, and completes the order only on `paid`, `overpaid`, or `settled`.

= Does it work with EDD 3.0? =
Yes. The plugin uses the EDD 3.x orders API (edd_add_order / edd_update_order_status / edd_get_order_by) and automatically falls back to the legacy payments API on EDD < 3.0.

= Are there chargebacks? =
No. Cryptocurrency payments are final once confirmed.

== Changelog ==

= 1.0.1 =
* Fix: amount always sent as 2-decimal string; never downgrade a paid order; accept both cancelled/canceled webhook spellings.

= 1.0.0 =
* Initial release: hosted-checkout crypto payments with signed webhook confirmation.
