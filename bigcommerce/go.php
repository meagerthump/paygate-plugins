<?php
/**
 * Paygate ↔ BigCommerce bridge — server-side redirect for the confirmation page.
 *
 * The order-confirmation snippet (snippet.html) only knows the order id — it
 * cannot compute the HMAC link token (the secret must stay server-side). This
 * endpoint bridges that gap:
 *
 *   go.php?order_id=123  →  302  pay.php?order_id=123&token=<hmac>
 *
 * TRADEOFF (documented in README): anyone can request go.php for any order id,
 * so the HMAC's anti-enumeration value is reduced for this flow. To limit what
 * an attacker learns, we only redirect when the order actually exists AND is
 * still Awaiting Payment — everything else returns a uniform 404. No order
 * data is ever echoed. If you use only the email flow, delete this file.
 *
 * @package Paygate\BigCommerce
 */

require __DIR__ . '/paygate_lib.php';

$cfg = paygate_bc_config();

$order_id = isset( $_GET['order_id'] ) ? (int) $_GET['order_id'] : 0;
if ( $order_id <= 0 ) {
	http_response_code( 404 );
	die( 'Not found.' );
}

$order = paygate_bc_get_order( $cfg, $order_id );
if ( ! $order || ! isset( $order['status_id'] )
	|| PAYGATE_BC_STATUS_AWAITING_PAYMENT !== (int) $order['status_id'] ) {
	// Uniform response for "missing", "paid" and "cancelled" alike.
	http_response_code( 404 );
	die( 'Not found.' );
}

$token = paygate_bc_link_token( $cfg, $order_id );
header( 'Location: pay.php?order_id=' . $order_id . '&token=' . rawurlencode( $token ) );
exit;
