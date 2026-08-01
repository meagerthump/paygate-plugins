<?php
/**
 * Paygate ↔ HostBill bridge — webhook (Callback URL) receiver.
 *
 * Point Paygate's callback at this file. It verifies the signature and, on a
 * successful payment, records it against the HostBill invoice via the Admin API
 * (addInvoicePayment). Source of truth for payment completion.
 *
 * @package Paygate\HostBill
 */

require __DIR__ . '/paygate_lib.php';

$cfg = paygate_hb_config();

$secret = trim( (string) $cfg['paygate_api_secret'] );
$raw    = file_get_contents( 'php://input' );
$sig    = isset( $_SERVER['HTTP_X_SIGNATURE'] ) ? trim( $_SERVER['HTTP_X_SIGNATURE'] ) : '';

if ( '' === $secret || '' === $sig || '' === $raw ) {
	http_response_code( 401 );
	die( 'invalid' );
}

$expected = hash_hmac( 'sha256', $raw, $secret );
if ( ! hash_equals( $expected, $sig ) ) {
	http_response_code( 401 );
	die( 'invalid signature' );
}

$payload = json_decode( $raw, true );
$invoice = ( is_array( $payload ) && isset( $payload['invoice'] ) && is_array( $payload['invoice'] ) )
	? $payload['invoice']
	: null;

if ( ! $invoice || empty( $invoice['order_id'] ) ) {
	http_response_code( 200 );
	die( 'ignored' );
}

$invoice_id = paygate_hb_invoice_id_from_order( $invoice['order_id'] );
$status     = isset( $invoice['status'] ) ? strtolower( (string) $invoice['status'] ) : '';
$trans_id   = isset( $invoice['id'] ) ? (string) $invoice['id'] : (string) $invoice['order_id'];
$success    = array( 'paid', 'overpaid', 'settled' );

if ( $invoice_id <= 0 || ! in_array( $status, $success, true ) ) {
	// Non-terminal / non-success event: acknowledge without recording.
	http_response_code( 200 );
	die( 'ok' );
}

$amount = ( isset( $invoice['amount_received'] ) && '' !== $invoice['amount_received'] )
	? $invoice['amount_received']
	: ( isset( $invoice['amount_expected'] ) ? $invoice['amount_expected'] : 0 );

// Idempotency: skip if this Paygate transaction is already recorded.
$existing = paygate_hb_api( $cfg, 'getInvoiceDetails', array( 'id' => $invoice_id ) );
if ( $existing && ! empty( $existing['invoice']['status'] ) && 'paid' === strtolower( (string) $existing['invoice']['status'] ) ) {
	http_response_code( 200 );
	die( 'already-paid' );
}
if ( $existing && ! empty( $existing['transactions'] ) && is_array( $existing['transactions'] ) ) {
	foreach ( $existing['transactions'] as $t ) {
		$tn = isset( $t['transaction_id'] ) ? (string) $t['transaction_id'] : ( isset( $t['number'] ) ? (string) $t['number'] : '' );
		if ( $tn !== '' && hash_equals( $tn, $trans_id ) ) {
			http_response_code( 200 );
			die( 'duplicate' );
		}
	}
}

$res = paygate_hb_api(
	$cfg,
	'addInvoicePayment',
	array(
		'id'             => $invoice_id,
		'amount'         => number_format( (float) $amount, 2, '.', '' ),
		'paymentmodule'  => (string) $cfg['hostbill_payment_module'],
		'fee'            => '0',
		'transaction_id' => $trans_id,
	)
);

if ( null === $res || ( isset( $res['success'] ) && ! $res['success'] ) ) {
	// Let Paygate retry the webhook.
	http_response_code( 502 );
	die( 'record-failed' );
}

http_response_code( 200 );
echo 'ok';
