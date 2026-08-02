<?php
/**
 * Paygate ↔ Tilda bridge — shared helpers.
 *
 * Tilda side: "Universal payment system" (Custom payment gateway),
 * help.tilda.cc/payments/custom-payment-gateway.
 *
 * @package Paygate\Tilda
 */

/**
 * Load and validate the bridge configuration.
 *
 * @return array
 */
function paygate_tilda_config() {
	$path = __DIR__ . '/config.php';
	if ( ! is_file( $path ) ) {
		http_response_code( 500 );
		die( 'Paygate bridge is not configured (missing config.php).' );
	}
	$cfg = require $path;
	if ( ! is_array( $cfg ) ) {
		http_response_code( 500 );
		die( 'Paygate bridge config is invalid.' );
	}
	return $cfg;
}

/**
 * Directory where per-order state files live. Created on demand.
 *
 * @param array $cfg Bridge config.
 * @return string
 */
function paygate_tilda_orders_dir( array $cfg ) {
	$dir = ! empty( $cfg['orders_dir'] ) ? rtrim( (string) $cfg['orders_dir'], '/' ) : __DIR__ . '/orders';
	if ( ! is_dir( $dir ) ) {
		mkdir( $dir, 0700, true );
		// Belt-and-braces if the dir ends up inside a webroot.
		@file_put_contents( $dir . '/.htaccess', "Require all denied\n" );
		@file_put_contents( $dir . '/index.html', '' );
	}
	return $dir;
}

/**
 * Path of the state file for one Tilda order.
 *
 * @param array  $cfg      Bridge config.
 * @param string $order_id Tilda order id.
 * @return string
 */
function paygate_tilda_order_path( array $cfg, $order_id ) {
	return paygate_tilda_orders_dir( $cfg ) . '/' . sha1( (string) $order_id ) . '.json';
}

/**
 * Namespaced order id sent to Paygate ("tilda:<orderid>").
 *
 * @param string $order_id Tilda order id.
 * @return string
 */
function paygate_tilda_paygate_order_id( $order_id ) {
	return 'tilda:' . (string) $order_id;
}

/**
 * Recover the Tilda order id from the Paygate order id.
 *
 * @param string $pg_order_id Paygate order id.
 * @return string
 */
function paygate_tilda_order_from_paygate( $pg_order_id ) {
	$s = (string) $pg_order_id;
	return ( 0 === strpos( $s, 'tilda:' ) ) ? substr( $s, 6 ) : $s;
}

/**
 * Verify the order signature Tilda attached to the inbound POST.
 *
 * The rule the merchant configures in Tilda (README) is:
 *   Special rule "{{order_id}}{{amount}}{{secret}}", algorithm SHA-256.
 * Tilda's UI exposes several algorithm/HMAC combinations, so we accept the
 * common encodings of that same rule to be forgiving of UI variations.
 *
 * @param array  $cfg      Bridge config.
 * @param string $order_id Order id as posted.
 * @param string $amount   Amount as posted (verbatim string).
 * @param string $sig      Posted signature.
 * @return bool
 */
function paygate_tilda_verify_order_sig( array $cfg, $order_id, $amount, $sig ) {
	$secret = trim( (string) $cfg['tilda_secret'] );
	if ( 'insecure-skip' === $secret ) {
		// Signature checking explicitly disabled by the merchant (debug only).
		return true;
	}
	if ( '' === $secret ) {
		// Fail closed: a blank secret means misconfiguration, not "no checks".
		return false;
	}
	$sig  = strtolower( trim( (string) $sig ) );
	$base = (string) $order_id . (string) $amount;
	if ( '' === $sig ) {
		return false;
	}
	$candidates = array(
		hash( 'sha256', $base . $secret ),
		hash_hmac( 'sha256', $base, $secret ),
		md5( $base . $secret ),
	);
	foreach ( $candidates as $c ) {
		if ( hash_equals( $c, $sig ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Signature for the success notification we send back to Tilda.
 *
 * Matches the notification rule the merchant configures in Tilda (README):
 *   "{{order_id}}{{amount}}{{status}}{{secret}}", algorithm SHA-256.
 *
 * @param array  $cfg      Bridge config.
 * @param string $order_id Tilda order id.
 * @param string $amount   Amount, 2-decimals string.
 * @param string $status   Status value ("paid").
 * @return string
 */
function paygate_tilda_notify_sig( array $cfg, $order_id, $amount, $status ) {
	return hash( 'sha256', (string) $order_id . (string) $amount . (string) $status . trim( (string) $cfg['tilda_secret'] ) );
}

/**
 * Create a Paygate hosted checkout.
 *
 * @param array  $cfg          Bridge config.
 * @param string $amount       Amount, 2 decimals as string.
 * @param string $currency     ISO currency code.
 * @param string $order_id     Order id.
 * @param string $callback_url Webhook URL.
 * @param string $success_url  Post-payment redirect.
 * @return string|null         checkout_url or null on failure.
 */
function paygate_tilda_create_checkout( array $cfg, $amount, $currency, $order_id, $callback_url, $success_url ) {
	$base = rtrim( trim( (string) $cfg['paygate_base_url'] ), '/' );
	if ( '' === $base ) {
		$base = 'https://paygate.love';
	}
	$body = array(
		'amount'         => $amount,
		'quote_currency' => $currency,
		'order_id'       => $order_id,
		'callback_url'   => $callback_url,
		'success_url'    => $success_url,
	);

	$ch = curl_init( $base . '/v1/checkouts' );
	curl_setopt_array(
		$ch,
		array(
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_POST           => true,
			CURLOPT_POSTFIELDS     => json_encode( $body ),
			CURLOPT_HTTPHEADER     => array(
				'X-Api-Key: ' . trim( (string) $cfg['paygate_api_key'] ),
				'Content-Type: application/json',
				'Accept: application/json',
			),
			CURLOPT_TIMEOUT        => 30,
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_SSL_VERIFYHOST => 2,
		)
	);
	$raw  = curl_exec( $ch );
	$code = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
	curl_close( $ch );

	if ( false === $raw || $code < 200 || $code >= 300 ) {
		return null;
	}
	$data = json_decode( $raw, true );
	return ( is_array( $data ) && ! empty( $data['checkout_url'] ) ) ? (string) $data['checkout_url'] : null;
}

/**
 * POST the "order paid" notification to Tilda's notification URL.
 *
 * @param array  $cfg        Bridge config.
 * @param string $notify_url Tilda notification URL.
 * @param string $order_id   Tilda order id.
 * @param string $amount     Amount, 2-decimals string.
 * @return bool  True when Tilda answered 2xx.
 */
function paygate_tilda_send_notification( array $cfg, $notify_url, $order_id, $amount ) {
	$status = 'paid';
	$post   = array(
		'order_id'  => $order_id,
		'amount'    => $amount,
		'status'    => $status,
		'signature' => paygate_tilda_notify_sig( $cfg, $order_id, $amount, $status ),
	);

	$ch = curl_init( $notify_url );
	curl_setopt_array(
		$ch,
		array(
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_POST           => true,
			CURLOPT_POSTFIELDS     => http_build_query( $post ),
			CURLOPT_TIMEOUT        => 30,
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_SSL_VERIFYHOST => 2,
		)
	);
	$raw  = curl_exec( $ch );
	$code = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
	curl_close( $ch );

	return ( false !== $raw && $code >= 200 && $code < 300 );
}

/**
 * Append a line to the reconciliation log (paid_orders.log next to config).
 *
 * @param array  $cfg  Bridge config.
 * @param string $line Log line (no newline).
 * @return void
 */
function paygate_tilda_log( array $cfg, $line ) {
	$path = paygate_tilda_orders_dir( $cfg ) . '/paid_orders.log';
	@file_put_contents( $path, gmdate( 'c' ) . ' ' . $line . "\n", FILE_APPEND | LOCK_EX );
}
