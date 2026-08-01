<?php
/**
 * Paygate ↔ BigCommerce bridge — customer entry point.
 *
 * Usage (linked from the order-confirmation script or follow-up email):
 *   pay.php?order_id=123&token=<link_token>
 *
 * Validates the signed token, fetches the order from the BigCommerce Orders V2
 * API, checks it is still awaiting payment, creates a Paygate hosted checkout
 * for the order total, and redirects the customer.
 *
 * @package Paygate\BigCommerce
 */

require __DIR__ . '/paygate_lib.php';

$cfg = paygate_bc_config();

$order_id = isset( $_GET['order_id'] ) ? (int) $_GET['order_id'] : 0;
$token    = isset( $_GET['token'] ) ? (string) $_GET['token'] : '';

if ( $order_id <= 0 || '' === $token ) {
	http_response_code( 400 );
	die( 'Invalid payment link.' );
}

// Constant-time check of the signed link token — blocks order enumeration.
$expected = paygate_bc_link_token( $cfg, $order_id );
if ( ! hash_equals( $expected, $token ) ) {
	http_response_code( 403 );
	die( 'Invalid or expired payment link.' );
}

$order = paygate_bc_get_order( $cfg, $order_id );
if ( ! $order || ! isset( $order['status_id'] ) ) {
	http_response_code( 502 );
	die( 'Unable to load the order. Please try again later.' );
}

$status_id = (int) $order['status_id'];

// Already moved past Awaiting Payment? Don't create a second checkout.
if ( PAYGATE_BC_STATUS_AWAITING_PAYMENT !== $status_id ) {
	if ( in_array( $status_id, array( PAYGATE_BC_STATUS_AWAITING_FULFILLMENT, 2, 3, 8, 9, 10 ), true ) ) {
		// Paid / in fulfilment — just send them to the success page.
		header( 'Location: ' . str_replace( '{ORDER}', (string) $order_id, (string) $cfg['success_url'] ) );
		exit;
	}
	http_response_code( 409 );
	die( 'This order is not awaiting payment (it may have been cancelled or already paid).' );
}

// Amount due — Orders V2 has no "balance" field; offline-payment orders carry
// no captured funds, so the outstanding amount is the order grand total.
$due = isset( $order['total_inc_tax'] ) ? (float) $order['total_inc_tax'] : 0.0;
$due = round( $due, 2 );
if ( $due <= 0 ) {
	http_response_code( 409 );
	die( 'This order has no outstanding balance.' );
}
$amount = number_format( $due, 2, '.', '' );

// currency_code = the display currency the shopper checked out in.
$currency = isset( $order['currency_code'] ) && '' !== $order['currency_code']
	? (string) $order['currency_code']
	: ( isset( $cfg['default_currency'] ) ? (string) $cfg['default_currency'] : 'USD' );

// Callback URL: explicit config wins (reverse proxies can hide the real
// scheme/host); otherwise self-reference the directory of this script.
if ( ! empty( $cfg['callback_url'] ) ) {
	$callback_url = (string) $cfg['callback_url'];
} else {
	$scheme       = ( ! empty( $_SERVER['HTTPS'] ) && 'off' !== $_SERVER['HTTPS'] ) ? 'https' : 'http';
	$host         = isset( $_SERVER['HTTP_HOST'] ) ? $_SERVER['HTTP_HOST'] : '';
	$dir          = rtrim( str_replace( basename( $_SERVER['SCRIPT_NAME'] ), '', $_SERVER['SCRIPT_NAME'] ), '/' );
	$callback_url = $scheme . '://' . $host . $dir . '/callback.php';
}
$success_url = str_replace( '{ORDER}', (string) $order_id, (string) $cfg['success_url'] );
$pg_order_id = paygate_bc_order_id( $cfg, $order_id );

$checkout_url = paygate_bc_create_checkout( $cfg, $amount, $currency, $pg_order_id, $callback_url, $success_url );
if ( null === $checkout_url ) {
	http_response_code( 502 );
	die( 'Unable to start the crypto payment. Please try again later.' );
}

header( 'Location: ' . $checkout_url );
exit;
