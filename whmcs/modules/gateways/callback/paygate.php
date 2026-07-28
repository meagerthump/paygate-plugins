<?php
/**
 * Paygate — WHMCS webhook (callback) receiver.
 *
 * Verifies the Paygate webhook signature and records the payment against the
 * matching WHMCS invoice. Source of truth for payment completion.
 *
 * @package Paygate\WHMCS
 */

require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/../../../includes/gatewayfunctions.php';
require_once __DIR__ . '/../../../includes/invoicefunctions.php';

$gateway_module = 'paygate';
$gateway_params = getGatewayVariables( $gateway_module );

// Module must be active.
if ( ! $gateway_params['type'] ) {
	http_response_code( 500 );
	die( 'Module not activated' );
}

$secret  = trim( (string) $gateway_params['api_secret'] );
$raw     = file_get_contents( 'php://input' );
$sig     = isset( $_SERVER['HTTP_X_SIGNATURE'] ) ? trim( $_SERVER['HTTP_X_SIGNATURE'] ) : '';
$webhook = isset( $_SERVER['HTTP_X_WEBHOOK_ID'] ) ? $_SERVER['HTTP_X_WEBHOOK_ID'] : '';

if ( '' === $secret || '' === $sig || '' === $raw ) {
	logTransaction( $gateway_params['name'], array( 'reason' => 'missing signature/secret/body' ), 'Unsuccessful' );
	http_response_code( 401 );
	die( 'invalid' );
}

$expected = hash_hmac( 'sha256', $raw, $secret );
if ( ! hash_equals( $expected, $sig ) ) {
	logTransaction( $gateway_params['name'], array( 'reason' => 'bad signature', 'body' => $raw ), 'Unsuccessful' );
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

// order_id was set as "<host>:<invoiceid>" — recover the WHMCS invoice id.
$order_id   = (string) $invoice['order_id'];
$parts      = explode( ':', $order_id );
$invoice_id = (int) end( $parts );

$status  = isset( $invoice['status'] ) ? (string) $invoice['status'] : '';
$trans_id = isset( $invoice['id'] ) ? (string) $invoice['id'] : $order_id;
$success = array( 'paid', 'overpaid', 'settled' );

if ( ! in_array( $status, $success, true ) ) {
	// Non-terminal / non-success event: acknowledge without recording payment.
	http_response_code( 200 );
	die( 'ok' );
}

// Validate the invoice id maps to a real WHMCS invoice.
$invoice_id = checkCbInvoiceID( $invoice_id, $gateway_params['name'] );

// Idempotency: the Paygate invoice id is the transaction id; a repeat is skipped.
checkCbTransID( $trans_id );

$amount = isset( $invoice['amount_received'] ) && '' !== $invoice['amount_received']
	? $invoice['amount_received']
	: ( isset( $invoice['amount_expected'] ) ? $invoice['amount_expected'] : 0 );

addInvoicePayment(
	$invoice_id,
	$trans_id,
	$amount,
	0, // fees
	$gateway_module
);

logTransaction(
	$gateway_params['name'],
	array(
		'invoiceid' => $invoice_id,
		'transid'   => $trans_id,
		'status'    => $status,
		'amount'    => $amount,
	),
	'Successful'
);

http_response_code( 200 );
echo 'ok';
