<?php
/**
 * Paygate gateway for Easy Digital Downloads.
 *
 * EDD registers gateways functionally (not as a class like WooCommerce):
 *   - edd_payment_gateways .......... register the gateway (admin/checkout label + supports)
 *   - edd_{gateway}_cc_form ......... render the on-site form (off-site gateway => none)
 *   - edd_gateway_{gateway} ......... process the purchase (create order, redirect)
 *   - edd_settings_sections_gateways  register the settings subsection
 *   - edd_settings_gateways ......... register the settings fields
 *   - edd-listener query var + init . IPN/webhook listener
 *
 * This file targets EDD 3.x (orders schema: edd_add_order / edd_update_order_status /
 * edd_get_order_by) and transparently falls back to EDD < 3.0 (payments schema:
 * edd_insert_payment / edd_update_payment_status / edd_get_payment_by).
 *
 * @package Paygate_EDD
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Number of processed webhook ids remembered for idempotency (bounded FIFO).
 */
if ( ! defined( 'PAYGATE_EDD_WEBHOOK_LOG_OPTION' ) ) {
	define( 'PAYGATE_EDD_WEBHOOK_LOG_OPTION', 'paygate_edd_processed_webhooks' );
	define( 'PAYGATE_EDD_WEBHOOK_LOG_MAX', 500 );
}

/* -------------------------------------------------------------------------
 * 1. Registration
 * ---------------------------------------------------------------------- */

/**
 * Register Paygate in the list of EDD payment gateways.
 *
 * @param array $gateways Registered gateways.
 * @return array
 */
function paygate_edd_register_gateway( $gateways ) {
	$gateways[ PAYGATE_EDD_GATEWAY_ID ] = array(
		'admin_label'    => __( 'Paygate — Crypto Payments', 'paygate-edd' ),
		'checkout_label' => __( 'Pay with Crypto (USDT, BTC, TON…)', 'paygate-edd' ),
		'supports'       => array(),
	);

	return $gateways;
}
add_filter( 'edd_payment_gateways', 'paygate_edd_register_gateway' );

/**
 * Off-site gateway: no on-site credit-card / payment form is rendered.
 * EDD calls edd_{gateway}_cc_form; returning nothing suppresses the form.
 */
add_action( 'edd_paygate_cc_form', '__return_false' );

/* -------------------------------------------------------------------------
 * 2. Settings (Downloads → Settings → Payment Gateways → Paygate)
 * ---------------------------------------------------------------------- */

/**
 * Register the Paygate settings subsection under the Gateways tab.
 *
 * @param array $sections Gateway subsections.
 * @return array
 */
function paygate_edd_register_settings_section( $sections ) {
	$sections[ PAYGATE_EDD_GATEWAY_ID ] = __( 'Paygate', 'paygate-edd' );
	return $sections;
}
add_filter( 'edd_settings_sections_gateways', 'paygate_edd_register_settings_section', 1, 1 );

/**
 * Register the Paygate settings fields.
 *
 * @param array $settings Gateway settings.
 * @return array
 */
function paygate_edd_register_settings( $settings ) {
	$paygate_settings = array(
		'paygate' => array(
			array(
				'id'   => 'paygate_settings',
				'name' => '<strong>' . __( 'Paygate Settings', 'paygate-edd' ) . '</strong>',
				'type' => 'header',
			),
			array(
				'id'   => 'paygate_base_url',
				'name' => __( 'API Base URL', 'paygate-edd' ),
				'desc' => __( 'Paygate API base URL. Leave as default unless instructed otherwise.', 'paygate-edd' ),
				'type' => 'text',
				'std'  => 'https://paygate.love',
				'size' => 'regular',
			),
			array(
				'id'   => 'paygate_api_key',
				'name' => __( 'API Key', 'paygate-edd' ),
				'desc' => __( 'Your Paygate API key (Paygate cabinet → Settings → API).', 'paygate-edd' ),
				'type' => 'text',
				'size' => 'regular',
			),
			array(
				'id'   => 'paygate_api_secret',
				'name' => __( 'API Secret', 'paygate-edd' ),
				'desc' => __( 'Your Paygate API secret, used to verify webhook signatures. Never share it.', 'paygate-edd' ),
				'type' => 'password',
				'size' => 'regular',
			),
		),
	);

	return array_merge( $settings, $paygate_settings );
}
add_filter( 'edd_settings_gateways', 'paygate_edd_register_settings', 1, 1 );

/* -------------------------------------------------------------------------
 * Helpers
 * ---------------------------------------------------------------------- */

/**
 * Trimmed API base URL.
 *
 * @return string
 */
function paygate_edd_base_url() {
	$url = trim( (string) edd_get_option( 'paygate_base_url', 'https://paygate.love' ) );
	if ( '' === $url ) {
		$url = 'https://paygate.love';
	}
	return untrailingslashit( $url );
}

/**
 * Whether we are running on the EDD 3.0+ orders schema.
 *
 * @return bool
 */
function paygate_edd_is_orders_schema() {
	return function_exists( 'edd_add_order' ) && function_exists( 'edd_update_order_status' );
}

/* -------------------------------------------------------------------------
 * 3. Process purchase — create pending order, POST checkout, redirect
 * ---------------------------------------------------------------------- */

/**
 * Handle a Paygate purchase.
 *
 * Fires on edd_gateway_paygate (hook name = edd_gateway_{$gateway_id}).
 *
 * @param array $purchase_data Purchase data assembled by EDD checkout.
 * @return void
 */
function paygate_edd_process_purchase( $purchase_data ) {
	// EDD sets a gateway nonce on the checkout form.
	if ( ! wp_verify_nonce( $purchase_data['gateway_nonce'], 'edd-gateway' ) ) {
		wp_die(
			esc_html__( 'Nonce verification has failed', 'paygate-edd' ),
			esc_html__( 'Error', 'paygate-edd' ),
			array( 'response' => 403 )
		);
	}

	$api_key = trim( (string) edd_get_option( 'paygate_api_key', '' ) );
	if ( '' === $api_key ) {
		edd_set_error( 'paygate_no_api_key', __( 'Crypto payment is not configured. Please contact the store.', 'paygate-edd' ) );
		edd_send_back_to_checkout( '?payment-mode=' . PAYGATE_EDD_GATEWAY_ID );
		return;
	}

	// Create the pending order (EDD 3.x) or pending payment (EDD < 3.0).
	if ( paygate_edd_is_orders_schema() ) {
		$order_args = array(
			'status'       => 'pending',
			'gateway'      => PAYGATE_EDD_GATEWAY_ID,
			'email'        => $purchase_data['user_email'],
			'currency'     => edd_get_currency(),
			'payment_key'  => $purchase_data['purchase_key'],
			'total'        => $purchase_data['price'],
			'date_created' => $purchase_data['date'],
		);
		$order_id     = edd_add_order( $order_args );
		$order_ref_id = $order_id; // Numeric order id used for redirects.
	} else {
		$payment_data = array(
			'price'        => $purchase_data['price'],
			'date'         => $purchase_data['date'],
			'user_email'   => $purchase_data['user_email'],
			'purchase_key' => $purchase_data['purchase_key'],
			'currency'     => edd_get_currency(),
			'downloads'    => $purchase_data['downloads'],
			'user_info'    => $purchase_data['user_info'],
			'cart_details' => $purchase_data['cart_details'],
			'gateway'      => PAYGATE_EDD_GATEWAY_ID,
			'status'       => 'pending',
		);
		$order_id     = edd_insert_payment( $payment_data );
		$order_ref_id = $order_id;
	}

	if ( empty( $order_id ) ) {
		edd_record_gateway_error(
			__( 'Paygate Error', 'paygate-edd' ),
			__( 'Order creation failed before sending the buyer to Paygate.', 'paygate-edd' )
		);
		edd_set_error( 'paygate_order_failed', __( 'Unable to start the crypto payment. Please try again.', 'paygate-edd' ) );
		edd_send_back_to_checkout( '?payment-mode=' . PAYGATE_EDD_GATEWAY_ID );
		return;
	}

	// The merchant order id sent to Paygate is the purchase key: stable, unique,
	// and matchable from the webhook without exposing the internal order id.
	$merchant_order_id = (string) $purchase_data['purchase_key'];

	// Where Paygate should call us back (IPN listener) and send the customer.
	$listener_url = add_query_arg( 'edd-listener', 'paygate', home_url( 'index.php' ) );
	$success_url  = add_query_arg(
		array(
			'payment-confirmation' => PAYGATE_EDD_GATEWAY_ID,
			'payment-id'           => rawurlencode( (string) $order_ref_id ),
		),
		edd_get_success_page_uri()
	);

	$body = array(
		'amount'         => edd_sanitize_amount( $purchase_data['price'] ),
		'quote_currency' => edd_get_currency(),
		'order_id'       => $merchant_order_id,
		'callback_url'   => esc_url_raw( $listener_url ),
		'success_url'    => esc_url_raw( $success_url ),
	);

	$response = wp_remote_post(
		paygate_edd_base_url() . '/v1/checkouts',
		array(
			'timeout' => 30,
			'headers' => array(
				'X-Api-Key'    => $api_key,
				'Content-Type' => 'application/json',
				'Accept'       => 'application/json',
			),
			'body'    => wp_json_encode( $body ),
		)
	);

	if ( is_wp_error( $response ) ) {
		edd_record_gateway_error(
			__( 'Paygate Error', 'paygate-edd' ),
			sprintf(
				/* translators: %s: error message */
				__( 'Checkout request failed: %s', 'paygate-edd' ),
				$response->get_error_message()
			),
			$order_id
		);
		edd_set_error( 'paygate_request_failed', __( 'Unable to start the crypto payment. Please try again.', 'paygate-edd' ) );
		edd_send_back_to_checkout( '?payment-mode=' . PAYGATE_EDD_GATEWAY_ID );
		return;
	}

	$code = (int) wp_remote_retrieve_response_code( $response );
	$data = json_decode( wp_remote_retrieve_body( $response ), true );

	if ( $code < 200 || $code >= 300 || empty( $data['checkout_url'] ) ) {
		edd_record_gateway_error(
			__( 'Paygate Error', 'paygate-edd' ),
			sprintf(
				/* translators: 1: HTTP code, 2: response body */
				__( 'Checkout creation error (HTTP %1$d): %2$s', 'paygate-edd' ),
				$code,
				wp_remote_retrieve_body( $response )
			),
			$order_id
		);
		edd_set_error( 'paygate_checkout_failed', __( 'Unable to start the crypto payment. Please try again.', 'paygate-edd' ) );
		edd_send_back_to_checkout( '?payment-mode=' . PAYGATE_EDD_GATEWAY_ID );
		return;
	}

	// Store the Paygate token/reference for later reconciliation.
	if ( ! empty( $data['token'] ) ) {
		$token = sanitize_text_field( (string) $data['token'] );
		if ( function_exists( 'edd_add_order_meta' ) && paygate_edd_is_orders_schema() ) {
			edd_add_order_meta( $order_id, '_paygate_token', $token );
		} elseif ( function_exists( 'edd_update_payment_meta' ) ) {
			edd_update_payment_meta( $order_id, '_paygate_token', $token );
		}
	}

	// Empty the cart so a fresh purchase can be made; the pending order persists.
	if ( function_exists( 'edd_empty_cart' ) ) {
		edd_empty_cart();
	}

	// Off to the hosted checkout.
	wp_redirect( esc_url_raw( (string) $data['checkout_url'] ) ); // phpcs:ignore WordPress.Security.SafeRedirect
	exit;
}
add_action( 'edd_gateway_' . PAYGATE_EDD_GATEWAY_ID, 'paygate_edd_process_purchase' );

/* -------------------------------------------------------------------------
 * 4. IPN / webhook listener
 * ---------------------------------------------------------------------- */

/**
 * Listen for Paygate IPN requests: {home}/index.php?edd-listener=paygate .
 *
 * Mirrors EDD core PayPal Standard (edd_listen_for_paypal_ipn on 'init').
 */
function paygate_edd_listen_for_ipn() {
	if ( isset( $_GET['edd-listener'] ) && 'paygate' === strtolower( sanitize_text_field( wp_unslash( $_GET['edd-listener'] ) ) ) ) {
		do_action( 'edd_verify_paygate_ipn' );
	}
}
add_action( 'init', 'paygate_edd_listen_for_ipn' );

/**
 * Verify and process a Paygate webhook. Source of truth for completion.
 */
function paygate_edd_process_ipn() {
	$raw    = file_get_contents( 'php://input' );
	$secret = trim( (string) edd_get_option( 'paygate_api_secret', '' ) );
	$sig    = isset( $_SERVER['HTTP_X_SIGNATURE'] ) ? trim( wp_unslash( $_SERVER['HTTP_X_SIGNATURE'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	$wid    = isset( $_SERVER['HTTP_X_WEBHOOK_ID'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_WEBHOOK_ID'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput

	if ( '' === $secret || '' === $sig || '' === $raw ) {
		status_header( 401 );
		echo 'invalid';
		exit;
	}

	$expected = hash_hmac( 'sha256', $raw, $secret );
	if ( ! hash_equals( $expected, $sig ) ) {
		status_header( 401 );
		echo 'invalid signature';
		exit;
	}

	// Idempotency by webhook id.
	if ( '' !== $wid && paygate_edd_webhook_already_processed( $wid ) ) {
		status_header( 200 );
		echo 'duplicate';
		exit;
	}

	$payload = json_decode( $raw, true );
	$invoice = ( is_array( $payload ) && isset( $payload['invoice'] ) && is_array( $payload['invoice'] ) ) ? $payload['invoice'] : null;
	if ( ! $invoice || empty( $invoice['order_id'] ) ) {
		status_header( 200 );
		echo 'ignored';
		exit;
	}

	$order_key  = (string) $invoice['order_id'];
	$status     = isset( $invoice['status'] ) ? sanitize_text_field( (string) $invoice['status'] ) : '';
	$invoice_id = isset( $invoice['id'] ) ? sanitize_text_field( (string) $invoice['id'] ) : '';

	if ( paygate_edd_is_orders_schema() ) {
		$order = edd_get_order_by( 'payment_key', $order_key );
		if ( ! $order ) {
			status_header( 200 );
			echo 'order not found';
			exit;
		}
		$order_id      = $order->id;
		$current       = $order->status;
		$is_complete   = ( 'complete' === $current );
		$set_complete  = static function () use ( $order_id ) {
			edd_update_order_status( $order_id, 'complete' );
		};
		$set_pending   = static function () use ( $order_id ) {
			edd_update_order_status( $order_id, 'pending' );
		};
		$set_cancelled = static function () use ( $order_id ) {
			edd_update_order_status( $order_id, 'cancelled' );
		};
		$add_note      = static function ( $note ) use ( $order_id ) {
			if ( function_exists( 'edd_add_note' ) ) {
				edd_add_note(
					array(
						'object_id'   => $order_id,
						'object_type' => 'order',
						'content'     => $note,
					)
				);
			}
		};
		$set_txn_id    = static function ( $txn ) use ( $order_id ) {
			if ( '' !== $txn && function_exists( 'edd_add_order_transaction' ) ) {
				edd_add_order_transaction(
					array(
						'object_id'      => $order_id,
						'object_type'    => 'order',
						'transaction_id' => $txn,
						'gateway'        => PAYGATE_EDD_GATEWAY_ID,
						'status'         => 'complete',
					)
				);
			}
		};
	} else {
		// EDD < 3.0 payments schema.
		$payment = edd_get_payment_by( 'key', $order_key );
		if ( ! $payment ) {
			status_header( 200 );
			echo 'order not found';
			exit;
		}
		$order_id      = is_object( $payment ) ? $payment->ID : $payment;
		$current       = edd_get_payment_status( $order_id );
		$is_complete   = in_array( $current, array( 'publish', 'complete' ), true );
		$set_complete  = static function () use ( $order_id ) {
			edd_update_payment_status( $order_id, 'publish' );
		};
		$set_pending   = static function () use ( $order_id ) {
			edd_update_payment_status( $order_id, 'pending' );
		};
		$set_cancelled = static function () use ( $order_id ) {
			edd_update_payment_status( $order_id, 'cancelled' );
		};
		$add_note      = static function ( $note ) use ( $order_id ) {
			edd_insert_payment_note( $order_id, $note );
		};
		$set_txn_id    = static function ( $txn ) use ( $order_id ) {
			if ( '' !== $txn && function_exists( 'edd_set_payment_transaction_id' ) ) {
				edd_set_payment_transaction_id( $order_id, $txn );
			}
		};
	}

	$success = array( 'paid', 'overpaid', 'settled' );

	if ( in_array( $status, $success, true ) ) {
		// Idempotent: already complete -> ack and exit.
		if ( $is_complete ) {
			status_header( 200 );
			echo 'ok';
			exit;
		}
		$set_txn_id( $invoice_id );
		$set_complete();
		$add_note(
			sprintf(
				/* translators: 1: status, 2: invoice id */
				__( 'Paygate crypto payment %1$s (invoice %2$s).', 'paygate-edd' ),
				$status,
				$invoice_id
			)
		);
	} elseif ( 'underpaid' === $status ) {
		if ( ! $is_complete ) {
			$set_pending();
			$add_note( __( 'Paygate: crypto payment underpaid. Manual review required.', 'paygate-edd' ) );
		}
	} elseif ( in_array( $status, array( 'expired', 'cancelled' ), true ) ) {
		if ( ! $is_complete ) {
			$set_cancelled();
			$add_note( __( 'Paygate: crypto invoice expired/cancelled.', 'paygate-edd' ) );
		}
	}

	if ( '' !== $wid ) {
		paygate_edd_remember_webhook( $wid );
	}

	status_header( 200 );
	echo 'ok';
	exit;
}
add_action( 'edd_verify_paygate_ipn', 'paygate_edd_process_ipn' );

/* -------------------------------------------------------------------------
 * Idempotency log (bounded FIFO in a single option, like the Woo plugin)
 * ---------------------------------------------------------------------- */

/**
 * Whether a webhook id was already processed.
 *
 * @param string $wid Webhook id.
 * @return bool
 */
function paygate_edd_webhook_already_processed( $wid ) {
	$seen = get_option( PAYGATE_EDD_WEBHOOK_LOG_OPTION, array() );
	return is_array( $seen ) && isset( $seen[ $wid ] );
}

/**
 * Record a processed webhook id (bounded FIFO).
 *
 * @param string $wid Webhook id.
 * @return void
 */
function paygate_edd_remember_webhook( $wid ) {
	$seen = get_option( PAYGATE_EDD_WEBHOOK_LOG_OPTION, array() );
	if ( ! is_array( $seen ) ) {
		$seen = array();
	}
	$seen[ $wid ] = time();
	if ( count( $seen ) > PAYGATE_EDD_WEBHOOK_LOG_MAX ) {
		asort( $seen );
		$seen = array_slice( $seen, count( $seen ) - PAYGATE_EDD_WEBHOOK_LOG_MAX, null, true );
	}
	update_option( PAYGATE_EDD_WEBHOOK_LOG_OPTION, $seen, false );
}
