<?php
/**
 * Paygate ↔ Tilda bridge — payment entry point.
 *
 * Set this file's public URL as the "API URL" of Tilda's Universal payment
 * system. Tilda POSTs the order here (field names per the mapping the merchant
 * configures — see README), we verify the order signature, create a Paygate
 * hosted checkout and 302-redirect the buyer to it.
 *
 * Expected POST fields (as configured in Tilda's "Mapping field list"):
 *   order_id, amount, currency, email, phone, name, description,
 *   notify_url, success_url, signature
 *
 * @package Paygate\Tilda
 */

require __DIR__ . '/paygate_lib.php';

$cfg = paygate_tilda_config();

if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' ) ) {
	http_response_code( 405 );
	die( 'Method not allowed. This URL must be set as the payment API URL in Tilda.' );
}

$order_id = isset( $_POST['order_id'] ) ? trim( (string) $_POST['order_id'] ) : '';
$amount_r = isset( $_POST['amount'] ) ? trim( (string) $_POST['amount'] ) : '';
$sig      = isset( $_POST['signature'] ) ? trim( (string) $_POST['signature'] ) : '';

if ( '' === $order_id || '' === $amount_r ) {
	http_response_code( 400 );
	die( 'Missing order_id or amount. Check the field mapping in Tilda payment settings.' );
}

// Verify the order signature over the *verbatim* posted values (Tilda signed
// them before any normalisation on our side).
if ( ! paygate_tilda_verify_order_sig( $cfg, $order_id, $amount_r, $sig ) ) {
	http_response_code( 403 );
	die( 'Invalid order signature. Check the SECRET and signature rule in Tilda payment settings.' );
}

$amount_f = (float) str_replace( ',', '.', $amount_r );
if ( $amount_f <= 0 ) {
	http_response_code( 400 );
	die( 'Invalid amount.' );
}
$amount = number_format( $amount_f, 2, '.', '' );

$currency = isset( $_POST['currency'] ) && '' !== trim( (string) $_POST['currency'] )
	? strtoupper( substr( preg_replace( '/[^A-Za-z]/', '', (string) $_POST['currency'] ), 0, 5 ) )
	: ( isset( $cfg['default_currency'] ) ? (string) $cfg['default_currency'] : 'USD' );

// Tilda's notification URL: the fixed value from config wins (it is shown in
// Tilda's payment settings panel); a POSTed notify_url is only trusted when it
// points at a Tilda host, since it is not covered by our signature rule.
$notify_url = isset( $cfg['tilda_notification_url'] ) ? trim( (string) $cfg['tilda_notification_url'] ) : '';
if ( '' === $notify_url && ! empty( $_POST['notify_url'] ) ) {
	$cand = trim( (string) $_POST['notify_url'] );
	$host = (string) parse_url( $cand, PHP_URL_HOST );
	if ( preg_match( '/(^|\.)(tilda\.cc|tilda\.ws|tildacdn\.com|tildaapi\.com)$/i', $host ) ) {
		$notify_url = $cand;
	}
}

// Where the buyer lands after checkout.
$success_url = isset( $cfg['success_url'] ) ? trim( (string) $cfg['success_url'] ) : '';
if ( ! empty( $_POST['success_url'] ) ) {
	$success_url = trim( (string) $_POST['success_url'] );
}
if ( '' === $success_url ) {
	$success_url = 'https://' . ( isset( $_SERVER['HTTP_HOST'] ) ? $_SERVER['HTTP_HOST'] : 'tilda.cc' ) . '/';
}

// Callback URL for the Paygate webhook: explicit config wins (reverse proxies
// can hide the real scheme/host); otherwise self-reference this directory.
if ( ! empty( $cfg['callback_url'] ) ) {
	$callback_url = (string) $cfg['callback_url'];
} else {
	$scheme       = ( ! empty( $_SERVER['HTTPS'] ) && 'off' !== $_SERVER['HTTPS'] ) ? 'https' : 'http';
	$host         = isset( $_SERVER['HTTP_HOST'] ) ? $_SERVER['HTTP_HOST'] : '';
	$dir          = rtrim( str_replace( basename( $_SERVER['SCRIPT_NAME'] ), '', $_SERVER['SCRIPT_NAME'] ), '/' );
	$callback_url = $scheme . '://' . $host . $dir . '/callback.php';
}

// Persist order state so callback.php can notify Tilda with the exact values
// Tilda signed the order with.
$state = array(
	'order_id'    => $order_id,
	'amount'      => $amount,
	'amount_raw'  => $amount_r,
	'currency'    => $currency,
	'email'       => isset( $_POST['email'] ) ? (string) $_POST['email'] : '',
	'phone'       => isset( $_POST['phone'] ) ? (string) $_POST['phone'] : '',
	'name'        => isset( $_POST['name'] ) ? (string) $_POST['name'] : '',
	'description' => isset( $_POST['description'] ) ? (string) $_POST['description'] : '',
	'notify_url'  => $notify_url,
	'created_at'  => gmdate( 'c' ),
	'notified'    => false,
);
file_put_contents( paygate_tilda_order_path( $cfg, $order_id ), json_encode( $state ), LOCK_EX );

$checkout_url = paygate_tilda_create_checkout(
	$cfg,
	$amount,
	$currency,
	paygate_tilda_paygate_order_id( $order_id ),
	$callback_url,
	$success_url
);
if ( null === $checkout_url ) {
	http_response_code( 502 );
	die( 'Unable to start the crypto payment. Please try again later.' );
}

header( 'Location: ' . $checkout_url, true, 302 );
exit;
