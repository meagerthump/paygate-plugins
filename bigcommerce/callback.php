<?php
/**
 * Paygate ↔ BigCommerce bridge — webhook (Callback URL) receiver.
 *
 * Point Paygate's callback at this file. It verifies the signature and, on a
 * successful payment, marks the BigCommerce order "Awaiting Fulfillment" via
 * Orders V2 and appends the Paygate invoice id to the order's staff notes.
 * Source of truth for payment completion.
 *
 * @package Paygate\BigCommerce
 */

require __DIR__ . '/paygate_lib.php';

$cfg = paygate_bc_config();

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

$order_id = paygate_bc_order_id_from_paygate( $invoice['order_id'] );
$status   = isset( $invoice['status'] ) ? strtolower( (string) $invoice['status'] ) : '';
$trans_id = isset( $invoice['id'] ) ? (string) $invoice['id'] : (string) $invoice['order_id'];
$success  = array( 'paid', 'overpaid', 'settled' );

/**
 * Append a line to the order's staff_notes (preserving what is there).
 *
 * @param array  $cfg      Bridge config.
 * @param int    $order_id Order id.
 * @param array  $order    Current order payload (for existing staff_notes).
 * @param string $line     Line to append.
 * @param array  $extra    Extra fields to set in the same PUT (e.g. status_id).
 * @return array|null
 */
function paygate_bc_append_note( array $cfg, $order_id, array $order, $line, array $extra = array() ) {
	$notes = isset( $order['staff_notes'] ) ? (string) $order['staff_notes'] : '';
	$notes = '' === trim( $notes ) ? $line : rtrim( $notes ) . "\n" . $line;
	// staff_notes is a modest text field — keep the tail if something bloats it.
	if ( strlen( $notes ) > 60000 ) {
		$notes = substr( $notes, -60000 );
	}
	return paygate_bc_update_order( $cfg, $order_id, array_merge( array( 'staff_notes' => $notes ), $extra ) );
}

// Underpayment needs a human decision — surface it on the order instead of
// vanishing with a bare 200. Status stays Awaiting Payment.
if ( $order_id > 0 && 'underpaid' === $status ) {
	$order = paygate_bc_get_order( $cfg, $order_id );
	if ( $order ) {
		paygate_bc_append_note(
			$cfg,
			$order_id,
			$order,
			'Paygate: crypto payment UNDERPAID (invoice ' . $trans_id . ') — review before fulfilling.'
		);
	}
	http_response_code( 200 );
	die( 'underpaid-noted' );
}

if ( $order_id <= 0 || ! in_array( $status, $success, true ) ) {
	// Non-terminal / non-success event: acknowledge without recording.
	http_response_code( 200 );
	die( 'ok' );
}

// Serialize processing per transaction: two concurrent deliveries of the same
// webhook must not both pass the status re-check below (TOCTOU → double update).
$lock_path = sys_get_temp_dir() . '/paygate_bc_' . sha1( $trans_id ) . '.lock';
$lock_fp   = fopen( $lock_path, 'c' );
if ( false === $lock_fp || ! flock( $lock_fp, LOCK_EX | LOCK_NB ) ) {
	// A twin request is already recording this payment — ACK and let it finish.
	http_response_code( 200 );
	die( 'in-progress' );
}

// Idempotency: re-check the live order state before mutating.
$order = paygate_bc_get_order( $cfg, $order_id );
if ( ! $order || ! isset( $order['status_id'] ) ) {
	// Let Paygate retry the webhook.
	http_response_code( 502 );
	die( 'order-fetch-failed' );
}
if ( PAYGATE_BC_STATUS_AWAITING_PAYMENT !== (int) $order['status_id'] ) {
	// Already moved on (this webhook was retried, or staff acted manually).
	http_response_code( 200 );
	die( 'already-processed' );
}
// Belt-and-braces: this exact SUCCESS marker already on the order. The marker
// must be distinct from the UNDERPAID note (which shares the invoice id) —
// otherwise an underpaid-then-topped-up invoice would be swallowed as a
// duplicate and the order would never leave Awaiting Payment.
if ( isset( $order['staff_notes'] ) && '' !== $trans_id
	&& false !== strpos( (string) $order['staff_notes'], 'PAID:' . $trans_id . ';' ) ) {
	http_response_code( 200 );
	die( 'duplicate' );
}

$received = ( isset( $invoice['amount_received'] ) && '' !== $invoice['amount_received'] )
	? $invoice['amount_received']
	: ( isset( $invoice['amount_expected'] ) ? $invoice['amount_expected'] : 0 );

$note = 'Paygate: crypto payment received — ' . number_format( (float) $received, 2, '.', '' )
	. ' (status ' . $status . ', PAID:' . $trans_id . ';).';

$res = paygate_bc_append_note(
	$cfg,
	$order_id,
	$order,
	$note,
	array( 'status_id' => PAYGATE_BC_STATUS_AWAITING_FULFILLMENT )
);

if ( null === $res ) {
	// Let Paygate retry the webhook.
	http_response_code( 502 );
	die( 'record-failed' );
}

http_response_code( 200 );
echo 'ok';
