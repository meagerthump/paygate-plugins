<?php
/**
 * Paygate uninstall cleanup.
 *
 * @package Paygate
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'woocommerce_paygate_settings' );
delete_option( 'paygate_processed_webhooks' );
