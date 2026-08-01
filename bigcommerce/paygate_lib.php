<?php
/**
 * Paygate ↔ BigCommerce bridge — shared helpers.
 *
 * Self-hosted bridge (no BigCommerce app / partner review required):
 * uses only a store-level API account (X-Auth-Token) + Orders V2.
 *
 * @package Paygate\BigCommerce
 */

// BigCommerce standard order status ids (GET /v2/order_statuses).
define( 'PAYGATE_BC_STATUS_AWAITING_PAYMENT', 7 );
define( 'PAYGATE_BC_STATUS_AWAITING_FULFILLMENT', 11 );

/**
 * Load and validate the bridge configuration.
 *
 * @return array
 */
function paygate_bc_config() {
	$path = __DIR__ . '/config.php';
	if ( ! is_file( $path ) ) {
		http_response_code( 500 );
		die( 'Paygate bridge is not configured (missing config.php).' );
	}
	$cfg = require $path;
	if ( ! is_array( $cfg ) || empty( $cfg['store_hash'] ) || empty( $cfg['access_token'] ) ) {
		http_response_code( 500 );
		die( 'Paygate bridge config is invalid.' );
	}
	return $cfg;
}

/**
 * Build a stable Paygate order id for a BigCommerce order.
 *
 * Prefixed with the store hash so several stores can safely share one
 * Paygate account without order-id collisions.
 *
 * @param array $cfg      Bridge config.
 * @param int   $order_id BigCommerce order id.
 * @return string
 */
function paygate_bc_order_id( array $cfg, $order_id ) {
	$hash = preg_replace( '/[^a-z0-9]/i', '', (string) $cfg['store_hash'] );
	return 'bc-' . $hash . ':' . (int) $order_id;
}

/**
 * Recover the BigCommerce order id from an order id produced above.
 *
 * @param string $order_id Paygate order id ("bc-<storehash>:<orderid>").
 * @return int
 */
function paygate_bc_order_id_from_paygate( $order_id ) {
	$parts = explode( ':', (string) $order_id );
	return (int) end( $parts );
}

/**
 * Signed token that authorises a pay link for one order.
 *
 * @param array $cfg      Bridge config.
 * @param int   $order_id BigCommerce order id.
 * @return string
 */
function paygate_bc_link_token( array $cfg, $order_id ) {
	return hash_hmac( 'sha256', 'bc-order:' . (int) $order_id, (string) $cfg['link_secret'] );
}

/**
 * Call the BigCommerce Management API.
 *
 * @param array       $cfg    Bridge config.
 * @param string      $method HTTP method ("GET"/"PUT").
 * @param string      $path   Path after the store base, e.g. "/v2/orders/123".
 * @param array|null  $body   JSON body for PUT, or null.
 * @return array|null         Decoded response, or null on failure.
 */
function paygate_bc_api( array $cfg, $method, $path, $body = null ) {
	$url = 'https://api.bigcommerce.com/stores/' . rawurlencode( (string) $cfg['store_hash'] ) . $path;

	$ch   = curl_init( $url );
	$opts = array(
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_CUSTOMREQUEST  => strtoupper( (string) $method ),
		CURLOPT_HTTPHEADER     => array(
			'X-Auth-Token: ' . trim( (string) $cfg['access_token'] ),
			'Content-Type: application/json',
			'Accept: application/json',
		),
		CURLOPT_TIMEOUT        => 30,
		CURLOPT_SSL_VERIFYPEER => true,
		CURLOPT_SSL_VERIFYHOST => 2,
	);
	if ( null !== $body ) {
		$opts[ CURLOPT_POSTFIELDS ] = json_encode( $body );
	}
	curl_setopt_array( $ch, $opts );
	$raw  = curl_exec( $ch );
	$code = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
	curl_close( $ch );

	if ( false === $raw || $code < 200 || $code >= 300 ) {
		return null;
	}
	if ( '' === trim( (string) $raw ) ) {
		// 204 No Content still means success.
		return array();
	}
	$data = json_decode( $raw, true );
	return is_array( $data ) ? $data : null;
}

/**
 * Fetch one order (Orders V2).
 *
 * @param array $cfg      Bridge config.
 * @param int   $order_id Order id.
 * @return array|null
 */
function paygate_bc_get_order( array $cfg, $order_id ) {
	return paygate_bc_api( $cfg, 'GET', '/v2/orders/' . (int) $order_id );
}

/**
 * Update one order (Orders V2 PUT).
 *
 * @param array $cfg      Bridge config.
 * @param int   $order_id Order id.
 * @param array $fields   Fields to set (e.g. status_id, staff_notes).
 * @return array|null
 */
function paygate_bc_update_order( array $cfg, $order_id, array $fields ) {
	return paygate_bc_api( $cfg, 'PUT', '/v2/orders/' . (int) $order_id, $fields );
}

/**
 * Create a Paygate hosted checkout.
 *
 * @param array  $cfg          Bridge config.
 * @param string $amount       Amount, 2 decimals as string.
 * @param string $currency     ISO currency code.
 * @param string $order_id     Paygate order id.
 * @param string $callback_url Webhook URL.
 * @param string $success_url  Post-payment redirect.
 * @return string|null         checkout_url or null on failure.
 */
function paygate_bc_create_checkout( array $cfg, $amount, $currency, $order_id, $callback_url, $success_url ) {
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
