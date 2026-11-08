<?php
/**
 * Plugin Name: Codihi Smart Cart Order Sync for Skroutz
 * Plugin URI: https://codihi.com/product/codihi-smart-cart-order-sync-for-skroutz/
 * Description: Connect WooCommerce with Skroutz Smart Cart (Orders API).
 * Version: 1.1.18
 * Author: Codihi
 * Author URI: https://codihi.com
 * Text Domain: codihi-smart-cart-order-sync-for-skroutz
 * Domain Path: /languages
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly.
}

// Shared "Codihi Plugins" admin menu.
require_once plugin_dir_path( __FILE__ ) . 'includes/codihi-hub/class-codihi-hub.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/codihi-hub/class-codihi-hub-2.php';

/**
 * Loads the Greek translation bundled in /languages. A language pack from translate.wordpress.org,
 * when one exists, still wins: WordPress looks in wp-content/languages/plugins first.
 * Registered before the Premium check so the "Pro is already active" notice is translated too.
 */
add_action( 'init', 'codihi_skroutz_free_load_textdomain' );
if ( ! function_exists( 'codihi_skroutz_free_load_textdomain' ) ) {
    function codihi_skroutz_free_load_textdomain() {
        load_plugin_textdomain( 'codihi-smart-cart-order-sync-for-skroutz', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
    }
}

if ( ! function_exists( 'codihi_skroutz_free_pro_active' ) ) {
    /**
     * Is the Pro plugin loaded? Pro defines CODIHI_SKROUTZ_VERSION as soon as its main file is read.
     *
     * @return bool
     */
    function codihi_skroutz_free_pro_active() {
        return defined( 'CODIHI_SKROUTZ_VERSION' ) || class_exists( 'Codihi_Skroutz_Settings' );
    }
}

if ( ! function_exists( 'codihi_skroutz_free_premium_conflict_notice' ) ) {
    function codihi_skroutz_free_premium_conflict_notice() {
        echo '<div class="notice notice-warning is-dismissible"><p><strong>Codihi Smart Cart Order Sync for Skroutz:</strong> ' . esc_html__( 'The Pro version is already active on your store, so this Free version is not needed and has been put on hold.', 'codihi-smart-cart-order-sync-for-skroutz' ) . '</p></div>';
    }
}

// Safety Check: If Premium is active, show warning and abort.
// Only catches a Pro that loaded before this file; codihi_skroutz_free_init() checks again for one loaded after.
if ( codihi_skroutz_free_pro_active() ) {
    add_action( 'admin_notices', 'codihi_skroutz_free_premium_conflict_notice' );
} else {

define( 'CODIHI_SKROUTZ_FREE_VERSION', '1.1.18' );
define( 'CODIHI_SKROUTZ_FREE_FILE', __FILE__ );
define( 'CODIHI_SKROUTZ_FREE_DIR', plugin_dir_path( __FILE__ ) );
define( 'CODIHI_SKROUTZ_FREE_URL', plugin_dir_url( __FILE__ ) );

/**
 * Declares compatibility with WooCommerce HPOS (High-Performance Order Storage).
 *
 * Every order read/write here already goes through the WooCommerce CRUD API, so both the
 * legacy posts table and the new orders tables work. Without this declaration WooCommerce
 * lists the plugin as incompatible and blocks the merchant from enabling HPOS at all.
 *
 * Must run on before_woocommerce_init — a declaration made later is never read.
 */
add_action( 'before_woocommerce_init', 'codihi_skroutz_free_declare_hpos_compatibility' );
function codihi_skroutz_free_declare_hpos_compatibility() {
    if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', CODIHI_SKROUTZ_FREE_FILE, true );
    }
}

// Initialization
function codihi_skroutz_free_init() {
    // WordPress loads plugins in folder order, and a folder like "codihi-skroutz-orders-api-free" comes
    // before Pro's "codihi-skroutz-orders-api", so the check at the top could not see Pro yet. Every plugin
    // file is loaded by now. Running both answered Pro's webhooks with Free's secret (401): orders were lost.
    if ( codihi_skroutz_free_pro_active() ) {
        add_action( 'admin_notices', 'codihi_skroutz_free_premium_conflict_notice' );
        return;
    }

    // We will include our classes here as we build them.
    require_once CODIHI_SKROUTZ_FREE_DIR . 'includes/class-codihi-skroutz-free-logger.php';
    require_once CODIHI_SKROUTZ_FREE_DIR . 'includes/class-codihi-skroutz-free-settings.php';
    require_once CODIHI_SKROUTZ_FREE_DIR . 'includes/class-codihi-skroutz-free-api.php';
    require_once CODIHI_SKROUTZ_FREE_DIR . 'includes/class-codihi-skroutz-free-webhook.php';
    require_once CODIHI_SKROUTZ_FREE_DIR . 'includes/class-codihi-skroutz-free-admin.php';
    
    // Initialize
    Codihi_Skroutz_Free_Settings::init();
    Codihi_Skroutz_Free_Webhook::init();
    Codihi_Skroutz_Free_Admin::init();
}
add_action( 'plugins_loaded', 'codihi_skroutz_free_init' );

// Activation & Deactivation Hooks
register_activation_hook( CODIHI_SKROUTZ_FREE_FILE, 'codihi_skroutz_free_activate' );
function codihi_skroutz_free_activate() {
    // Schedule will be set up via admin_init, but we can make sure it runs initially if needed
    // or just let the settings page/admin_init handle it.
    codihi_skroutz_free_ensure_webhook_secret();
}

/**
 * The webhook endpoint fails closed when no secret is set, so it must never be empty.
 * Auto-generates one on activation, and as a fallback on admin_init for sites that were
 * already active before this behavior was added (no need to deactivate/reactivate).
 */
function codihi_skroutz_free_ensure_webhook_secret() {
    if ( empty( get_option( 'codihi_skroutz_free_webhook_secret' ) ) ) {
        update_option( 'codihi_skroutz_free_webhook_secret', wp_generate_password( 32, false ) );
    }
}
add_action( 'admin_init', 'codihi_skroutz_free_ensure_webhook_secret' );

register_deactivation_hook( CODIHI_SKROUTZ_FREE_FILE, 'codihi_skroutz_free_deactivate' );
function codihi_skroutz_free_deactivate() {
    wp_clear_scheduled_hook( 'codihi_skroutz_free_sync_orders_cron' );
}

} // End of safety check else block
