<?php
/**
 * HostBill hook — adds a "Pay with Crypto" button to the client-area invoice.
 *
 * Install: copy to HostBill's `includes/hooks/` directory and adjust
 * $bridge_url below to where you deployed the Paygate bridge.
 *
 * @package Paygate\HostBill
 */

if ( ! defined( 'HOSTBILL' ) && ! defined( 'INIT' ) ) {
	// Guard against direct access outside HostBill.
	return;
}

// Where the bridge (pay.php) is deployed, no trailing slash.
$paygate_bridge_url = 'https://billing.example.com/paygate';
// Must match `link_secret` in the bridge config.php.
$paygate_link_secret = 'CHANGE_ME_TO_A_LONG_RANDOM_STRING';

HBEvents::getInstance()->add(
	'ClientAreaPageViewInvoice',
	function ( $args ) use ( $paygate_bridge_url, $paygate_link_secret ) {
		$invoice_id = 0;
		if ( isset( $args['invoice']['id'] ) ) {
			$invoice_id = (int) $args['invoice']['id'];
		} elseif ( isset( $args['id'] ) ) {
			$invoice_id = (int) $args['id'];
		}
		if ( $invoice_id <= 0 ) {
			return;
		}

		// Only offer crypto while the invoice is still unpaid.
		$status = isset( $args['invoice']['status'] ) ? strtolower( (string) $args['invoice']['status'] ) : '';
		if ( 'paid' === $status || 'cancelled' === $status || 'canceled' === $status ) {
			return;
		}

		$token = hash_hmac( 'sha256', 'invoice:' . $invoice_id, $paygate_link_secret );
		$url   = htmlspecialchars(
			$paygate_bridge_url . '/pay.php?invoice_id=' . $invoice_id . '&token=' . $token,
			ENT_QUOTES,
			'UTF-8'
		);

		echo '<div class="paygate-crypto" style="margin:12px 0;">'
			. '<a class="btn btn-primary" href="' . $url . '">Pay with Crypto</a>'
			. '</div>';
	}
);
