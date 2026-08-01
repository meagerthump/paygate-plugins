<?php
/**
 * Paygate ↔ HostBill bridge — configuration.
 *
 * Copy this file to `config.php` and fill in the values. `config.php` is
 * git-ignored so your keys never leave the server.
 *
 * This bridge uses ONLY HostBill's free extensibility surface (Admin API +
 * Callback URL) — it does NOT require the paid "Special SDK" gateway licence.
 */

return array(
	// --- HostBill Admin API ---------------------------------------------
	// Admin → Settings → API. Create an API user, whitelist this server's IP.
	'hostbill_api_url' => 'https://billing.example.com/admin/api.php',
	'hostbill_api_id'  => 'YOUR_HOSTBILL_API_ID',
	'hostbill_api_key' => 'YOUR_HOSTBILL_API_KEY',

	// paymentmodule name shown on the recorded transaction in HostBill.
	'hostbill_payment_module' => 'Paygate — Crypto',

	// --- Paygate --------------------------------------------------------
	'paygate_base_url'  => 'https://paygate.love',
	'paygate_api_key'   => 'YOUR_PAYGATE_API_KEY',
	// Used to verify inbound webhook signatures (X-Signature).
	'paygate_api_secret' => 'YOUR_PAYGATE_API_SECRET',

	// --- Bridge link integrity -----------------------------------------
	// Any long random string. Protects pay.php against invoice enumeration:
	// the pay link carries hmac_sha256(invoice_id, this_secret).
	// Generate once, e.g.  php -r "echo bin2hex(random_bytes(32));"
	'link_secret' => 'CHANGE_ME_TO_A_LONG_RANDOM_STRING',

	// Where to send the customer after they return from checkout.
	// {INVOICE} is replaced with the HostBill invoice id.
	'success_url' => 'https://billing.example.com/clientarea.php?action=invoices',

	// Optional: explicit public URL of callback.php. Set this when the bridge
	// sits behind a reverse proxy (auto-detection would produce http://).
	// 'callback_url' => 'https://billing.example.com/paygate/callback.php',
);
