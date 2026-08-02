<?php
/**
 * Paygate ↔ Tilda bridge — Paygate webhook receiver.
 *
 * Point Paygate's Callback URL at this file. It verifies the X-Signature
 * (HMAC-SHA256 of the raw body) and, on a successful payment, POSTs the
 * "order paid" notification to Tilda's notification URL and appends the order
 * to the local reconciliation log.
 *
 * @package Paygate\Tilda
 */

require __DIR__ . '/paygate_lib.php';

$cfg = paygate_tilda_config();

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
	: ( is_array( $payload ) ? $payload : null );

if ( ! $invoice || empty( $invoice['order_id'] ) ) {
	http_response_code( 200 );
	die( 'ignored' );
}

$order_id = paygate_tilda_order_from_paygate( (string) $invoice['order_id'] );
$status   = isset( $invoice['status'] ) ? strtolower( (string) $invoice['status'] ) : '';
$trans_id = isset( $invoice['invoice_id'] ) ? (string) $invoice['invoice_id']
	: ( isset( $invoice['id'] ) ? (string) $invoice['id'] : (string) $invoice['order_id'] );
$success  = array( 'paid', 'overpaid', 'settled' );

if ( 'underpaid' === $status ) {
	paygate_tilda_log( $cfg, 'UNDERPAID order=' . $order_id . ' tx=' . $trans_id . ' — review manually, Tilda NOT notified' );
	http_response_code( 200 );
	die( 'underpaid-noted' );
}

if ( ! in_array( $status, $success, true ) ) {
	// Non-terminal / non-success event: acknowledge without recording.
	http_response_code( 200 );
	die( 'ok' );
}

// Serialize per order: two concurrent deliveries must not both notify Tilda.
$lock_path = sys_get_temp_dir() . '/paygate_tilda_' . sha1( $order_id ) . '.lock';
$lock_fp   = fopen( $lock_path, 'c' );
if ( false === $lock_fp || ! flock( $lock_fp, LOCK_EX | LOCK_NB ) ) {
	http_response_code( 200 );
	die( 'in-progress' );
}

$state_path = paygate_tilda_order_path( $cfg, $order_id );
$state      = is_file( $state_path ) ? json_decode( (string) file_get_contents( $state_path ), true ) : null;
if ( ! is_array( $state ) ) {
	$state = array();
}

// Idempotency: already notified for this order → ACK.
if ( ! empty( $state['notified'] ) ) {
	http_response_code( 200 );
	die( 'duplicate' );
}

// Notify Tilda with the VERBATIM amount string Tilda originally signed the
// order with (amount_raw). Tilda matches order number + amount against its
// stored order; a normalized "10,50"→"10.50"/"1000"→"1000.00" can fail that
// match even though our own notification signature would be self-consistent.
$amount = isset( $state['amount_raw'] ) && '' !== $state['amount_raw']
	? (string) $state['amount_raw']
	: ( isset( $state['amount'] ) && '' !== $state['amount']
		? (string) $state['amount']
		: number_format( (float) ( isset( $invoice['amount_expected'] ) ? $invoice['amount_expected'] : 0 ), 2, '.', '' ) );

$notify_url = isset( $state['notify_url'] ) ? trim( (string) $state['notify_url'] ) : '';
if ( '' === $notify_url ) {
	$notify_url = isset( $cfg['tilda_notification_url'] ) ? trim( (string) $cfg['tilda_notification_url'] ) : '';
}

$notified = false;
if ( '' !== $notify_url ) {
	$notified = paygate_tilda_send_notification( $cfg, $notify_url, $order_id, $amount );
}

paygate_tilda_log(
	$cfg,
	'PAID order=' . $order_id . ' amount=' . $amount . ' tx=' . $trans_id
	. ' tilda_notify=' . ( '' === $notify_url ? 'no-url' : ( $notified ? 'ok' : 'FAILED' ) )
);

if ( '' !== $notify_url && ! $notified ) {
	// Let Paygate retry the webhook so the Tilda notification is retried too.
	http_response_code( 502 );
	die( 'tilda-notify-failed' );
}

$state['notified']    = true;
$state['paid_at']     = gmdate( 'c' );
$state['paygate_tx']  = $trans_id;
$state['paid_amount'] = $amount;
file_put_contents( $state_path, json_encode( $state ), LOCK_EX );

http_response_code( 200 );
echo 'ok';
