<?php
/**
 * Paygate ↔ HostBill bridge — customer entry point.
 *
 * Usage (linked from the invoice, see README):
 *   pay.php?invoice_id=123&token=<link_token>
 *
 * Validates the signed token, fetches the invoice from HostBill, creates a
 * Paygate hosted checkout for the unpaid balance, and redirects the customer.
 *
 * @package Paygate\HostBill
 */

require __DIR__ . '/paygate_lib.php';

$cfg = paygate_hb_config();

$invoice_id = isset( $_GET['invoice_id'] ) ? (int) $_GET['invoice_id'] : 0;
$token      = isset( $_GET['token'] ) ? (string) $_GET['token'] : '';

if ( $invoice_id <= 0 || '' === $token ) {
	http_response_code( 400 );
	die( 'Invalid payment link.' );
}

// Constant-time check of the signed link token — blocks invoice enumeration.
$expected = paygate_hb_link_token( $cfg, $invoice_id );
if ( ! hash_equals( $expected, $token ) ) {
	http_response_code( 403 );
	die( 'Invalid or expired payment link.' );
}

$details = paygate_hb_api( $cfg, 'getInvoiceDetails', array( 'id' => $invoice_id ) );
if ( ! $details || empty( $details['invoice'] ) || ! is_array( $details['invoice'] ) ) {
	http_response_code( 502 );
	die( 'Unable to load the invoice. Please try again later.' );
}
$inv = $details['invoice'];

// Already settled? Don't create a second checkout.
$status = isset( $inv['status'] ) ? strtolower( (string) $inv['status'] ) : '';
if ( 'paid' === $status ) {
	header( 'Location: ' . str_replace( '{INVOICE}', (string) $invoice_id, (string) $cfg['success_url'] ) );
	exit;
}

// Amount due — grand total minus applied credit and already-recorded payments.
// (getInvoiceDetails has no ready "balance" field, so compute it explicitly to
// avoid re-charging the full total on a partially-paid invoice.)
$total  = 0.0;
foreach ( array( 'grandtotal', 'total' ) as $k ) {
	if ( isset( $inv[ $k ] ) && '' !== $inv[ $k ] ) {
		$total = (float) $inv[ $k ];
		break;
	}
}
$paid = isset( $inv['credit'] ) ? (float) $inv['credit'] : 0.0;
if ( ! empty( $details['transactions'] ) && is_array( $details['transactions'] ) ) {
	foreach ( $details['transactions'] as $t ) {
		if ( isset( $t['in'] ) ) {
			$paid += (float) $t['in'];
		} elseif ( isset( $t['amount'] ) ) {
			$paid += (float) $t['amount'];
		}
	}
}
$due = round( $total - $paid, 2 );
if ( $due <= 0 ) {
	http_response_code( 409 );
	die( 'This invoice has no outstanding balance.' );
}
$amount = number_format( $due, 2, '.', '' );

$currency = isset( $inv['currency'] ) && '' !== $inv['currency']
	? (string) $inv['currency']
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
$success_url  = str_replace( '{INVOICE}', (string) $invoice_id, (string) $cfg['success_url'] );
$order_id     = paygate_hb_order_id( $cfg, $invoice_id );

$checkout_url = paygate_hb_create_checkout( $cfg, $amount, $currency, $order_id, $callback_url, $success_url );
if ( null === $checkout_url ) {
	http_response_code( 502 );
	die( 'Unable to start the crypto payment. Please try again later.' );
}

header( 'Location: ' . $checkout_url );
exit;
