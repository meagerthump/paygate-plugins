<?php
/**
 * Paygate ↔ BigCommerce bridge — configuration.
 *
 * Copy this file to `config.php` and fill in the values. `config.php` is
 * git-ignored so your keys never leave the server.
 *
 * This bridge uses ONLY BigCommerce's self-serve surface (store-level API
 * account + Orders V2) — it does NOT require the partner-gated payments
 * integration or app-store review.
 */

return array(
	// --- BigCommerce store-level API account ----------------------------
	// Control panel → Settings → Store-level API accounts → Create.
	// Token type: V2/V3 API token. Scopes needed:
	//   Orders = "modify" (store_v2_orders)
	//   Content → Checkout content = "modify" (only if you use the Scripts API
	//   to inject snippet.html on the confirmation page; not needed for the
	//   Script Manager UI or email-link flows).
	// The store hash is the {xxxxx} part of the API path shown at creation:
	//   https://api.bigcommerce.com/stores/{store_hash}/v3/
	'store_hash'   => 'YOUR_STORE_HASH',
	'access_token' => 'YOUR_ACCESS_TOKEN',

	// --- Paygate --------------------------------------------------------
	'paygate_base_url'   => 'https://paygate.love',
	'paygate_api_key'    => 'YOUR_PAYGATE_API_KEY',
	// Used to verify inbound webhook signatures (X-Signature).
	'paygate_api_secret' => 'YOUR_PAYGATE_API_SECRET',

	// --- Bridge link integrity -----------------------------------------
	// Any long random string. Protects pay.php against order enumeration:
	// the pay link carries hmac_sha256("bc-order:<id>", this_secret).
	// Generate once, e.g.  php -r "echo bin2hex(random_bytes(32));"
	'link_secret' => 'CHANGE_ME_TO_A_LONG_RANDOM_STRING',

	// Where to send the customer after they return from checkout.
	// {ORDER} is replaced with the BigCommerce order id.
	'success_url' => 'https://your-store.example.com/account.php?action=order_status',

	// Fallback currency if the order carries none (should not happen).
	'default_currency' => 'USD',

	// Optional: explicit public URL of callback.php. Set this when the bridge
	// sits behind a reverse proxy (auto-detection would produce http://).
	// 'callback_url' => 'https://pay.example.com/bigcommerce/callback.php',
);
