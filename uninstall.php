<?php
/**
 * Fired when the plugin is uninstalled.
 * Ensures Database Integrity by removing orphaned options.
 */

// If uninstall not called from WordPress, then exit.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

global $wpdb;

// Clean up options
$wpdb->query(
    $wpdb->prepare(
        "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
        $wpdb->esc_like( 'codihi_skroutz_free_' ) . '%'
    )
);

// Per-user "Available in Pro" panel visibility
delete_metadata( 'user', 0, 'codihi_skroutz_free_hide_pro_panel', '', true );

// Clear scheduled cron events just in case
wp_clear_scheduled_hook( 'codihi_skroutz_free_sync_orders_cron' );
