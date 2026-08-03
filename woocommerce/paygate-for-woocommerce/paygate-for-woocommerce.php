<?php
/**
 * Plugin Name: Paygate — Crypto Payments
 * Plugin URI: https://paygate.love/plugins/woocommerce
 * Description: Accept non-custodial crypto payments (USDT, BTC, ETH, TON, TRX and more) in WooCommerce via Paygate. Low fees, no chargebacks.
 * Version: 1.0.1
 * Author: Paygate
 * Author URI: https://paygate.love
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: paygate
 * Domain Path: /languages
 * Requires PHP: 7.4
 * Requires at least: 5.6
 * WC requires at least: 5.0
 * WC tested up to: 9.3
 *
 * @package Paygate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // No direct access.
}

define( 'PAYGATE_WC_VERSION', '1.0.1' );

/**
 * Declare HPOS (custom order tables) compatibility.
 */
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
				'custom_order_tables',
				__FILE__,
				true
			);
		}
	}
);

/**
 * Bootstrap the gateway once WooCommerce is loaded.
 */
add_action(
	'plugins_loaded',
	static function () {
		if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
			return; // WooCommerce not active.
		}

		require_once __DIR__ . '/includes/class-wc-gateway-paygate.php';

		add_filter(
			'woocommerce_payment_gateways',
			static function ( $gateways ) {
				$gateways[] = 'WC_Gateway_Paygate';
				return $gateways;
			}
		);
	}
);

/**
 * Load translations.
 */
add_action(
	'init',
	static function () {
		load_plugin_textdomain( 'paygate', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
	}
);
