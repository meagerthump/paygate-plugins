<?php
/**
 * Paygate ↔ HostBill bridge — shared helpers.
 *
 * @package Paygate\HostBill
 */

/**
 * Load and validate the bridge configuration.
 *
 * @return array
 */
function paygate_hb_config() {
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
 * Build a stable order id for a HostBill invoice.
 *
 * Prefixed with the API host so several HostBill installs can safely share one
 * Paygate account without invoice-id collisions.
 *
 * @param array $cfg        Bridge config.
 * @param int   $invoice_id HostBill invoice id.
 * @return string
 */
function paygate_hb_order_id( array $cfg, $invoice_id ) {
	$host = parse_url( (string) $cfg['hostbill_api_url'], PHP_URL_HOST );
	$host = $host ? preg_replace( '/[^a-z0-9.\-]/i', '', $host ) : 'hostbill';
	return $host . ':' . (int) $invoice_id;
}

/**
 * Recover the HostBill invoice id from an order id produced above.
 *
 * @param string $order_id Order id ("<host>:<invoiceid>").
 * @return int
 */
function paygate_hb_invoice_id_from_order( $order_id ) {
	$parts = explode( ':', (string) $order_id );
	return (int) end( $parts );
}

/**
 * Signed token that authorises a pay link for one invoice.
 *
 * @param array $cfg        Bridge config.
 * @param int   $invoice_id HostBill invoice id.
 * @return string
 */
function paygate_hb_link_token( array $cfg, $invoice_id ) {
	return hash_hmac( 'sha256', 'invoice:' . (int) $invoice_id, (string) $cfg['link_secret'] );
}

/**
 * Call the HostBill Admin API.
 *
 * @param array  $cfg    Bridge config.
 * @param string $method API method (e.g. "getInvoiceDetails").
 * @param array  $args   Extra parameters.
 * @return array|null    Decoded response, or null on transport failure.
 */
function paygate_hb_api( array $cfg, $method, array $args = array() ) {
	$post = array_merge(
		array(
			'api_id'  => (string) $cfg['hostbill_api_id'],
			'api_key' => (string) $cfg['hostbill_api_key'],
			'call'    => $method,
		),
		$args
	);

	$ch = curl_init( (string) $cfg['hostbill_api_url'] );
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

	if ( false === $raw || $code < 200 || $code >= 300 ) {
		return null;
	}
	$data = json_decode( $raw, true );
	return is_array( $data ) ? $data : null;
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
function paygate_hb_create_checkout( array $cfg, $amount, $currency, $order_id, $callback_url, $success_url ) {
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
