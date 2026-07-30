<?php
/**
 * Plugin Name: Paygate for Easy Digital Downloads
 * Plugin URI: https://paygate.love
 * Description: Accept non-custodial crypto payments (USDT, BTC, ETH, TON, TRX and more) in Easy Digital Downloads via Paygate. Hosted checkout, low fees, no chargebacks.
 * Version: 1.0.0
 * Author: Paygate
 * Author URI: https://paygate.love
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: paygate-edd
 * Domain Path: /languages
 * Requires PHP: 7.4
 * Requires at least: 5.6
 *
 * @package Paygate_EDD
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // No direct access.
}

define( 'PAYGATE_EDD_VERSION', '1.0.0' );
define( 'PAYGATE_EDD_GATEWAY_ID', 'paygate' );

/**
 * Bootstrap the gateway once EDD is loaded.
 */
add_action(
	'plugins_loaded',
	static function () {
		// EDD ships edd_get_currency(); if it is missing, EDD is not active.
		if ( ! function_exists( 'edd_get_currency' ) ) {
			return;
		}

		require_once __DIR__ . '/includes/gateway.php';
	},
	20
);

/**
 * Load translations.
 */
add_action(
	'init',
	static function () {
		load_plugin_textdomain( 'paygate-edd', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
	}
);
