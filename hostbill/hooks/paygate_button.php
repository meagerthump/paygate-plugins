<?php
/**
 * HostBill hook — adds a "Pay with Crypto" button to the client-area invoice.
 *
 * Install: copy to HostBill's `includes/hooks/` directory and adjust the two
 * constants below. HostBill hooks are class-based: any class in this directory
 * extending HBEventListener is auto-loaded, and a public method named after an
 * event is called when that event fires.
 *
 * If the button does not appear on your HostBill version/theme, fall back to a
 * template include (see README "Add the link" — the signed pay.php URL can be
 * embedded anywhere).
 *
 * @package Paygate\HostBill
 */

class PaygateButtonHook extends HBEventListener {

	/** Where the bridge (pay.php) is deployed, no trailing slash. */
	const BRIDGE_URL = 'https://billing.example.com/paygate';

	/** Must match `link_secret` in the bridge config.php. */
	const LINK_SECRET = 'CHANGE_ME_TO_A_LONG_RANDOM_STRING';

	/**
	 * Client-area invoice view.
	 *
	 * @param array $params Event params (invoice details).
	 */
	public function ClientAreaPageViewInvoice( $params ) {
		$invoice_id = 0;
		if ( isset( $params['invoice']['id'] ) ) {
			$invoice_id = (int) $params['invoice']['id'];
		} elseif ( isset( $params['id'] ) ) {
			$invoice_id = (int) $params['id'];
		}
		if ( $invoice_id <= 0 ) {
			return;
		}

		// Only offer crypto while the invoice is still unpaid.
		$status = isset( $params['invoice']['status'] ) ? strtolower( (string) $params['invoice']['status'] ) : '';
		if ( in_array( $status, array( 'paid', 'cancelled', 'canceled' ), true ) ) {
			return;
		}

		$token = hash_hmac( 'sha256', 'invoice:' . $invoice_id, self::LINK_SECRET );
		$url   = htmlspecialchars(
			self::BRIDGE_URL . '/pay.php?invoice_id=' . $invoice_id . '&token=' . $token,
			ENT_QUOTES,
			'UTF-8'
		);

		echo '<div class="paygate-crypto" style="margin:12px 0;">'
			. '<a class="btn btn-primary" href="' . $url . '">Pay with Crypto</a>'
			. '</div>';
	}
}
