<?php
/**
 * Paygate WooCommerce payment gateway.
 *
 * @package Paygate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class WC_Gateway_Paygate.
 *
 * Thin wrapper over Paygate's hosted-checkout HTTP API.
 */
class WC_Gateway_Paygate extends WC_Payment_Gateway {

	/** Number of processed webhook ids to remember for idempotency. */
	const WEBHOOK_LOG_OPTION = 'paygate_processed_webhooks';
	const WEBHOOK_LOG_MAX    = 500;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id                 = 'paygate';
		$this->method_title       = __( 'Paygate — Crypto Payments', 'paygate' );
		$this->method_description = __( 'Accept non-custodial crypto payments (USDT, BTC, ETH, TON, TRX and more) via Paygate. The customer is redirected to a hosted checkout to pick a coin and network.', 'paygate' );
		$this->has_fields         = false;
		$this->icon               = apply_filters( 'paygate_gateway_icon', '' );
		$this->supports           = array( 'products' );

		$this->init_form_fields();
		$this->init_settings();

		$this->title       = $this->get_option( 'title' );
		$this->description = $this->get_option( 'description' );
		$this->enabled     = $this->get_option( 'enabled' );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );

		// Webhook: {site}/wc-api/wc_gateway_paygate .
		add_action( 'woocommerce_api_wc_gateway_paygate', array( $this, 'handle_webhook' ) );
	}

	/**
	 * Admin settings fields.
	 */
	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'     => array(
				'title'   => __( 'Enable/Disable', 'paygate' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable Paygate crypto payments', 'paygate' ),
				'default' => 'no',
			),
			'title'       => array(
				'title'       => __( 'Title', 'paygate' ),
				'type'        => 'text',
				'description' => __( 'Payment method title shown to the customer at checkout.', 'paygate' ),
				'default'     => __( 'Pay with Crypto (USDT, BTC, TON…)', 'paygate' ),
				'desc_tip'    => true,
			),
			'description' => array(
				'title'       => __( 'Description', 'paygate' ),
				'type'        => 'textarea',
				'description' => __( 'Payment method description shown to the customer at checkout.', 'paygate' ),
				'default'     => __( 'Pay securely with cryptocurrency. You will be redirected to a secure checkout to choose your coin and network.', 'paygate' ),
			),
			'base_url'    => array(
				'title'       => __( 'API Base URL', 'paygate' ),
				'type'        => 'text',
				'description' => __( 'Paygate API base URL. Leave as default unless instructed otherwise.', 'paygate' ),
				'default'     => 'https://paygate.love',
				'desc_tip'    => true,
			),
			'api_key'     => array(
				'title'       => __( 'API Key', 'paygate' ),
				'type'        => 'text',
				'description' => __( 'Your Paygate API key (Paygate cabinet → Settings → API).', 'paygate' ),
				'default'     => '',
			),
			'api_secret'  => array(
				'title'       => __( 'API Secret', 'paygate' ),
				'type'        => 'password',
				'description' => __( 'Your Paygate API secret, used to verify webhook signatures. Never share it.', 'paygate' ),
				'default'     => '',
			),
			'debug'       => array(
				'title'       => __( 'Debug log', 'paygate' ),
				'type'        => 'checkbox',
				'label'       => __( 'Enable logging (WooCommerce → Status → Logs, source "paygate")', 'paygate' ),
				'default'     => 'no',
			),
		);
	}

	/**
	 * Trimmed base URL.
	 *
	 * @return string
	 */
	private function base_url() {
		$url = trim( (string) $this->get_option( 'base_url', 'https://paygate.love' ) );
		return untrailingslashit( $url ? $url : 'https://paygate.love' );
	}

	/**
	 * Write to the WooCommerce log when debug is on.
	 *
	 * @param string $message Message.
	 * @param string $level   Log level.
	 */
	private function log( $message, $level = 'info' ) {
		if ( 'yes' !== $this->get_option( 'debug' ) ) {
			return;
		}
		$logger = wc_get_logger();
		if ( $logger ) {
			$logger->log( $level, $message, array( 'source' => 'paygate' ) );
		}
	}

	/**
	 * Create a Paygate checkout and redirect the customer.
	 *
	 * @param int $order_id Order id.
	 * @return array
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			wc_add_notice( __( 'Order not found.', 'paygate' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$api_key = trim( (string) $this->get_option( 'api_key' ) );
		if ( '' === $api_key ) {
			$this->log( 'Missing API key.', 'error' );
			wc_add_notice( __( 'Crypto payment is not configured. Please contact the store.', 'paygate' ), 'error' );
			return array( 'result' => 'failure' );
		}

		// order_key keeps the merchant order id unique across installs/reinstalls.
		$merchant_order_id = $order->get_order_key();

		$body = array(
			'amount'         => number_format( (float) $order->get_total(), 2, '.', '' ),
			'quote_currency' => $order->get_currency(),
			'order_id'       => $merchant_order_id,
			'callback_url'   => WC()->api_request_url( 'wc_gateway_paygate' ),
			'success_url'    => $this->get_return_url( $order ),
		);

		$response = wp_remote_post(
			$this->base_url() . '/v1/checkouts',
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
			$this->log( 'Checkout request failed: ' . $response->get_error_message(), 'error' );
			wc_add_notice( __( 'Unable to start the crypto payment. Please try again.', 'paygate' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code < 200 || $code >= 300 || empty( $data['checkout_url'] ) ) {
			$this->log( 'Checkout creation error (HTTP ' . $code . '): ' . wp_remote_retrieve_body( $response ), 'error' );
			wc_add_notice( __( 'Unable to start the crypto payment. Please try again.', 'paygate' ), 'error' );
			return array( 'result' => 'failure' );
		}

		if ( ! empty( $data['token'] ) ) {
			$order->update_meta_data( '_paygate_token', sanitize_text_field( (string) $data['token'] ) );
		}
		$order->update_status( 'pending', __( 'Awaiting crypto payment via Paygate.', 'paygate' ) );
		$order->save();

		wc_reduce_stock_levels( $order_id );

		if ( WC()->cart ) {
			WC()->cart->empty_cart();
		}

		$this->log( 'Checkout created for order ' . $order_id . '; redirecting.' );

		return array(
			'result'   => 'success',
			'redirect' => esc_url_raw( $data['checkout_url'] ),
		);
	}

	/**
	 * Handle the Paygate webhook (source of truth for payment completion).
	 */
	public function handle_webhook() {
		$raw    = file_get_contents( 'php://input' );
		$secret = trim( (string) $this->get_option( 'api_secret' ) );
		$sig    = isset( $_SERVER['HTTP_X_SIGNATURE'] ) ? trim( wp_unslash( $_SERVER['HTTP_X_SIGNATURE'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$wid    = isset( $_SERVER['HTTP_X_WEBHOOK_ID'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_WEBHOOK_ID'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput

		if ( '' === $secret || '' === $sig || '' === $raw ) {
			$this->log( 'Webhook rejected: missing signature/secret/body.', 'warning' );
			status_header( 401 );
			echo 'invalid';
			exit;
		}

		$expected = hash_hmac( 'sha256', $raw, $secret );
		if ( ! hash_equals( $expected, $sig ) ) {
			$this->log( 'Webhook rejected: bad signature.', 'warning' );
			status_header( 401 );
			echo 'invalid signature';
			exit;
		}

		// Idempotency.
		if ( '' !== $wid && $this->webhook_already_processed( $wid ) ) {
			status_header( 200 );
			echo 'duplicate';
			exit;
		}

		$payload = json_decode( $raw, true );
		$invoice = isset( $payload['invoice'] ) && is_array( $payload['invoice'] ) ? $payload['invoice'] : null;
		if ( ! $invoice || empty( $invoice['order_id'] ) ) {
			$this->log( 'Webhook: no invoice/order_id in payload.', 'warning' );
			status_header( 200 );
			echo 'ignored';
			exit;
		}

		$order = $this->find_order_by_key( (string) $invoice['order_id'] );
		if ( ! $order ) {
			$this->log( 'Webhook: order not found for key ' . $invoice['order_id'], 'warning' );
			status_header( 200 );
			echo 'order not found';
			exit;
		}

		$status     = isset( $invoice['status'] ) ? sanitize_text_field( (string) $invoice['status'] ) : '';
		$invoice_id = isset( $invoice['id'] ) ? sanitize_text_field( (string) $invoice['id'] ) : '';
		$success    = array( 'paid', 'overpaid', 'settled' );

		if ( in_array( $status, $success, true ) ) {
			if ( ! $order->is_paid() ) {
				$order->payment_complete( $invoice_id );
				$order->add_order_note(
					sprintf(
						/* translators: 1: status, 2: invoice id */
						__( 'Paygate crypto payment %1$s (invoice %2$s).', 'paygate' ),
						$status,
						$invoice_id
					)
				);
			}
		} elseif ( 'underpaid' === $status ) {
			if ( ! $order->is_paid() ) {
				$order->update_status( 'on-hold', __( 'Paygate: crypto payment underpaid. Manual review required.', 'paygate' ) );
			}
		} elseif ( in_array( $status, array( 'expired', 'cancelled', 'canceled' ), true ) ) {
			if ( ! $order->is_paid() ) {
				$order->update_status( 'cancelled', __( 'Paygate: crypto invoice expired/cancelled.', 'paygate' ) );
			}
		}

		if ( '' !== $wid ) {
			$this->remember_webhook( $wid );
		}

		status_header( 200 );
		echo 'ok';
		exit;
	}

	/**
	 * Locate a WooCommerce order by its order key.
	 *
	 * @param string $order_key Order key.
	 * @return WC_Order|false
	 */
	private function find_order_by_key( $order_key ) {
		$order_id = wc_get_order_id_by_order_key( $order_key );
		if ( ! $order_id ) {
			return false;
		}
		return wc_get_order( $order_id );
	}

	/**
	 * Whether a webhook id was already processed.
	 *
	 * @param string $wid Webhook id.
	 * @return bool
	 */
	private function webhook_already_processed( $wid ) {
		$seen = get_option( self::WEBHOOK_LOG_OPTION, array() );
		return is_array( $seen ) && isset( $seen[ $wid ] );
	}

	/**
	 * Record a processed webhook id (bounded FIFO).
	 *
	 * @param string $wid Webhook id.
	 */
	private function remember_webhook( $wid ) {
		$seen = get_option( self::WEBHOOK_LOG_OPTION, array() );
		if ( ! is_array( $seen ) ) {
			$seen = array();
		}
		$seen[ $wid ] = time();
		if ( count( $seen ) > self::WEBHOOK_LOG_MAX ) {
			asort( $seen );
			$seen = array_slice( $seen, count( $seen ) - self::WEBHOOK_LOG_MAX, null, true );
		}
		update_option( self::WEBHOOK_LOG_OPTION, $seen, false );
	}
}
