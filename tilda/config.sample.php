<?php
/**
 * Paygate ↔ Tilda bridge — configuration.
 *
 * Copy this file to `config.php` and fill in the values. `config.php` is
 * git-ignored so your keys never leave the server.
 */

return array(
	// --- Paygate --------------------------------------------------------
	'paygate_base_url'   => 'https://paygate.love',
	'paygate_api_key'    => 'YOUR_PAYGATE_API_KEY',
	// Used to verify inbound webhook signatures (X-Signature).
	'paygate_api_secret' => 'YOUR_PAYGATE_API_SECRET',

	// --- Tilda ----------------------------------------------------------
	// The same SECRET you enter in Tilda's Universal payment system settings
	// ("Secret for order sign"). Used to verify the signature on incoming
	// orders and to sign the "order paid" notification we send back.
	// Generate once, e.g.  php -r "echo bin2hex(random_bytes(16));"
	'tilda_secret' => 'CHANGE_ME_SAME_SECRET_AS_IN_TILDA',

	// Tilda's notification URL — the dedicated Tilda server URL shown in your
	// project's payment settings panel. Copy it verbatim. If left empty the
	// bridge falls back to a POSTed notify_url field, accepted only when it
	// points at a Tilda host.
	'tilda_notification_url' => '',

	// Fiat currency of your Tilda store if Tilda does not pass one.
	'default_currency' => 'USD',

	// Where to send the buyer after successful checkout (your Tilda
	// thank-you page). A success_url field POSTed by Tilda overrides this.
	'success_url' => 'https://yoursite.com/thankyou',

	// Optional: explicit public URL of callback.php. Set this when the bridge
	// sits behind a reverse proxy (auto-detection would produce http://).
	// 'callback_url' => 'https://yoursite.com/paygate-tilda/callback.php',

	// Optional: directory for order state + paid_orders.log. Defaults to
	// ./orders next to the scripts; prefer a path OUTSIDE the webroot.
	// 'orders_dir' => '/var/lib/paygate-tilda',
);
