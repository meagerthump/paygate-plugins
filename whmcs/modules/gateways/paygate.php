<?php
/**
 * Paygate — Crypto payment gateway module for WHMCS.
 *
 * Thin wrapper over Paygate's hosted-checkout HTTP API (https://paygate.love).
 *
 * @package Paygate\WHMCS
 */

if ( ! defined( 'WHMCS' ) ) {
	die( 'This file cannot be accessed directly' );
}

/**
 * Module metadata.
 *
 * @return array
 */
function paygate_MetaData() {
	return array(
		'DisplayName'                 => 'Paygate — Crypto',
		'APIVersion'                  => '1.1',
		'DisableLocalCreditCardInput' => true,
		'TokenisedStorage'            => false,
	);
}

/**
 * Admin configuration fields.
 *
 * @return array
 */
function paygate_config() {
	return array(
		'FriendlyName' => array(
			'Type'  => 'System',
			'Value' => 'Paygate — Crypto Payments',
		),
		'base_url'     => array(
			'FriendlyName' => 'API Base URL',
			'Type'         => 'text',
			'Size'         => '40',
			'Default'      => 'https://paygate.love',
			'Description'  => 'Paygate API base URL. Leave as default unless instructed.',
		),
		'api_key'      => array(
			'FriendlyName' => 'API Key',
			'Type'         => 'text',
			'Size'         => '50',
			'Description'  => 'Your Paygate API key (Paygate cabinet → Settings → API).',
		),
		'api_secret'   => array(
			'FriendlyName' => 'API Secret',
			'Type'         => 'password',
			'Size'         => '50',
			'Description'  => 'Your Paygate API secret, used to verify webhook signatures.',
		),
	);
}

/**
 * Build a stable, install-unique order id for an invoice.
 *
 * Prefixing with the system URL host keeps order ids unique across WHMCS
 * installs that might share a Paygate account.
 *
 * @param array $params Gateway params.
 * @return string
 */
function paygate_order_id( array $params ) {
	$host = parse_url( (string) $params['systemurl'], PHP_URL_HOST );
	$host = $host ? preg_replace( '/[^a-z0-9.\-]/i', '', $host ) : 'whmcs';
	return $host . ':' . $params['invoiceid'];
}

/**
 * Render the payment button (creates a Paygate checkout, redirects there).
 *
 * @param array $params Gateway params.
 * @return string
 */
function paygate_link( array $params ) {
	$base_url = rtrim( trim( (string) $params['base_url'] ), '/' );
	if ( '' === $base_url ) {
		$base_url = 'https://paygate.love';
	}
	$api_key = trim( (string) $params['api_key'] );
	if ( '' === $api_key ) {
		return '<p>Crypto payment is not configured. Please contact us.</p>';
	}

	$system_url  = rtrim( (string) $params['systemurl'], '/' );
	$call_url    = $system_url . '/modules/gateways/callback/paygate.php';
	$order_id    = paygate_order_id( $params );

	$body = array(
		'amount'         => number_format( (float) $params['amount'], 2, '.', '' ),
		'quote_currency' => $params['currency'],
		'order_id'       => $order_id,
		'callback_url'   => $call_url,
		'success_url'    => $params['returnurl'],
	);

	$ch = curl_init( $base_url . '/v1/checkouts' );
	curl_setopt_array(
		$ch,
		array(
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_POST           => true,
			CURLOPT_POSTFIELDS     => json_encode( $body ),
			CURLOPT_HTTPHEADER     => array(
				'X-Api-Key: ' . $api_key,
				'Content-Type: application/json',
				'Accept: application/json',
			),
			CURLOPT_TIMEOUT        => 30,
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_SSL_VERIFYHOST => 2,
		)
	);
	$response  = curl_exec( $ch );
	$http_code = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
	$curl_err  = curl_error( $ch );
	curl_close( $ch );

	if ( false === $response || $http_code < 200 || $http_code >= 300 ) {
		logModuleCall( 'paygate', 'create_checkout', $body, $curl_err ? $curl_err : $response, $http_code );
		return '<p>Unable to start the crypto payment. Please try again later.</p>';
	}

	$data = json_decode( $response, true );
	if ( empty( $data['checkout_url'] ) ) {
		logModuleCall( 'paygate', 'create_checkout', $body, $response, $http_code );
		return '<p>Unable to start the crypto payment. Please try again later.</p>';
	}

	$checkout_url = htmlspecialchars( $data['checkout_url'], ENT_QUOTES, 'UTF-8' );

	return '<form action="' . $checkout_url . '" method="get">'
		. '<input type="submit" value="Pay with Crypto" />'
		. '</form>';
}
