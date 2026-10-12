<?php
/**
 * Logger for Codihi Smart Cart Order Sync for Skroutz
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Codihi_Skroutz_Free_Logger {
    public static function log( $message, $level = 'info' ) {
        if ( ! get_option( 'codihi_skroutz_free_enable_logs' ) ) {
            return;
        }
        
        if ( function_exists( 'wc_get_logger' ) ) {
            $logger = wc_get_logger();
            $context = array( 'source' => 'smart-cart' );
            if ( is_array( $message ) || is_object( $message ) ) {
                $message = wp_json_encode( $message );
            }
            $logger->log( $level, $message, $context );
        }
    }
}
