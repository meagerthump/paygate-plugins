<?php
/**
 * Uninstall Paygate for Easy Digital Downloads.
 *
 * @package Paygate_EDD
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Remove the idempotency log. Gateway settings live in EDD's own settings option
// and are managed/removed by EDD, so we do not touch them here.
delete_option( 'paygate_edd_processed_webhooks' );
