<?php
/**
 * Settings Page for Codihi Smart Cart Order Sync for Skroutz
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Codihi_Skroutz_Free_Settings {

    public static function init() {
        add_action( 'admin_menu', array( __CLASS__, 'add_settings_page' ) );
        add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
        add_action( 'admin_post_codihi_skroutz_free_regenerate_secret', array( __CLASS__, 'handle_regenerate_secret' ) );
        add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_settings_assets' ) );
    }

    /**
     * "Generate new secret" button: replaces the Webhook Secret with a fresh random one.
     * The old Webhook URL stops working immediately, so the admin has to paste the new one into Skroutz.
     */
    public static function handle_regenerate_secret() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( esc_html__( 'You are not allowed to do this.', 'codihi-smart-cart-order-sync-for-skroutz' ), '', array( 'response' => 403 ) );
        }
        check_admin_referer( 'codihi_skroutz_free_regenerate_secret' );

        update_option( 'codihi_skroutz_free_webhook_secret', wp_generate_password( 32, false ) );

        wp_safe_redirect( add_query_arg(
            array(
                'page'            => 'codihi-skroutz-settings',
                'tab'             => 'settings',
                'codihi_skroutz_free_secret_renewed' => '1',
            ),
            admin_url( 'admin.php' )
        ) );
        exit;
    }

    public static function add_settings_page() {
        add_submenu_page(
            Codihi_Hub_1::SLUG,
            __( 'Skroutz Orders API', 'codihi-smart-cart-order-sync-for-skroutz' ),
            __( 'Skroutz Orders', 'codihi-smart-cart-order-sync-for-skroutz' ),
            'manage_woocommerce',
            'codihi-skroutz-settings',
            array( __CLASS__, 'render_settings_page' )
        );
    }

    /**
     * Enqueues the settings page's sub-tab switcher, properly registered instead of printed
     * as an inline <script> tag in the page markup (WordPress.org Plugin Check flags raw
     * <script> output; core's wp_add_inline_script() is the supported way to attach a small
     * script to an already-loaded dependency like jQuery).
     */
    public static function enqueue_settings_assets( $hook ) {
        if ( 'codihi-plugins_page_codihi-skroutz-settings' !== $hook ) {
            return;
        }

        wp_enqueue_script( 'jquery' );
        wp_add_inline_script( 'jquery', "
            jQuery(document).ready(function ($) {
                $('.sub-tabs-wrapper .nav-tab').on('click', function (e) {
                    e.preventDefault();

                    $('.sub-tabs-wrapper .nav-tab').removeClass('nav-tab-active');
                    $('.sub-tabs-wrapper .nav-tab').css({'background': '', 'border-bottom': '', 'margin-bottom': ''});

                    $(this).addClass('nav-tab-active');
                    $(this).css({'background': '#fff', 'border-bottom': '1px solid #fff', 'margin-bottom': '-1px'});

                    $('.skroutz-settings-group').hide();
                    var target = $(this).attr('href');
                    $(target).fadeIn(200);
                });
            });
        " );
    }

    public static function register_settings() {
        $settings = array(
            'codihi_skroutz_free_unique_id',
            'codihi_skroutz_free_custom_meta_key',
            'codihi_skroutz_free_api_token',
            'codihi_skroutz_free_webhook_secret',
            'codihi_skroutz_free_auto_complete',
            'codihi_skroutz_free_email_notify',
            'codihi_skroutz_free_notify_email_address',
            'codihi_skroutz_free_enable_logs',
            'codihi_skroutz_free_status_map_new',
            'codihi_skroutz_free_status_map_accepted',
            'codihi_skroutz_free_status_map_ready',
            'codihi_skroutz_free_status_map_dispatched',
            'codihi_skroutz_free_status_map_delivered',
            'codihi_skroutz_free_status_map_rejected',
            'codihi_skroutz_free_status_map_canceled',
            'codihi_skroutz_free_status_map_expired'
        );

        foreach ( $settings as $setting ) {
            if ( 'codihi_skroutz_free_webhook_secret' === $setting ) {
                register_setting( 'codihi_skroutz_free_settings_group', $setting, array(
                    'type'              => 'string',
                    'sanitize_callback' => array( __CLASS__, 'sanitize_webhook_secret' ),
                    'default'           => NULL,
                ) );
            } else {
                register_setting( 'codihi_skroutz_free_settings_group', $setting, array(
                    'type'              => 'string',
                    'sanitize_callback' => 'sanitize_text_field',
                    'default'           => NULL,
                ) );
            }
        }
    }

    /**
     * The webhook fails closed with no secret (see class-codihi-skroutz-free-webhook.php), so this
     * field must never be saved empty. If the admin clears it, keep the previous value instead
     * and show an error, rather than silently reopening the webhook.
     */
    public static function sanitize_webhook_secret( $value ) {
        $value = sanitize_text_field( $value );
        if ( empty( $value ) ) {
            add_settings_error(
                'codihi_skroutz_free_webhook_secret',
                'codihi_skroutz_free_webhook_secret_required',
                __( 'Webhook Secret cannot be empty — it protects your webhook from unauthenticated calls. Your previous secret was kept unchanged.', 'codihi-smart-cart-order-sync-for-skroutz' )
            );
            return get_option( 'codihi_skroutz_free_webhook_secret' );
        }
        return $value;
    }

    /**
     * The Pro plugin's product page on codihi.com. A fixed URL on purpose: this code runs on the
     * merchant's own site, so looking the product up in the local database never finds it there.
     * The slug matches the "codihi-skroutz-orders-api" entry of the Codihi Plugins product map.
     */
    private static function get_pro_upgrade_url() {
        return 'https://codihi.com/product/codihi-skroutz-smart-cart-api/';
    }

    /**
     * Nonce-protected link that hides ('hide') or shows again ('show') the "Available in Pro" panel
     * for the current user, landing on the Settings tab.
     */
    private static function get_pro_panel_toggle_url( $action ) {
        return wp_nonce_url(
            add_query_arg(
                array(
                    'page'                          => 'codihi-skroutz-settings',
                    'tab'                           => 'settings',
                    'codihi_skroutz_free_pro_panel' => $action,
                ),
                admin_url( 'admin.php' )
            ),
            'codihi_skroutz_free_pro_panel'
        );
    }

    /**
     * Warns when the shop has taxes on but prices entered WITHOUT tax: WooCommerce then adds VAT on top of the
     * Skroutz amounts, which already include VAT, and order totals no longer match Skroutz.
     */
    private static function render_tax_notice() {
        if ( ! function_exists( 'wc_tax_enabled' ) || ! wc_tax_enabled() || 'yes' === get_option( 'woocommerce_prices_include_tax' ) ) {
            return;
        }

        echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Skroutz sends amounts that already include VAT, but WooCommerce is set to prices entered WITHOUT tax. It therefore adds VAT on top of every Skroutz amount and the order totals come out higher than what Skroutz reports. In WooCommerce → Settings → Tax, set "Prices entered with tax" to "Yes, I will enter prices inclusive of tax" (this changes how prices are entered for the whole store).', 'codihi-smart-cart-order-sync-for-skroutz' ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=tax' ) ) . '">' . esc_html__( 'Open the tax settings', 'codihi-smart-cart-order-sync-for-skroutz' ) . '</a></p></div>';
    }

    public static function render_settings_page() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            return;
        }

        $secret = get_option( 'codihi_skroutz_free_webhook_secret' );
        $webhook_url = rest_url( 'codihi-skroutz/v1/webhook' );
        if ( ! empty( $secret ) ) {
            $webhook_url = add_query_arg( 'token', $secret, $webhook_url );
        }

        // The "Available in Pro" panel can be closed (and reopened from the manual), per user.
        if ( isset( $_GET['codihi_skroutz_free_pro_panel'] ) && check_admin_referer( 'codihi_skroutz_free_pro_panel' ) ) {
            $hide = 'hide' === sanitize_key( wp_unslash( $_GET['codihi_skroutz_free_pro_panel'] ) );
            update_user_meta( get_current_user_id(), 'codihi_skroutz_free_hide_pro_panel', $hide ? 1 : 0 );
        }
        $hide_pro_panel = (bool) get_user_meta( get_current_user_id(), 'codihi_skroutz_free_hide_pro_panel', true );

        ?>
        <div class="wrap">
            <?php
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only tab switch on an already capability-gated admin page, no data is written.
            $active_tab = isset( $_GET['tab'] ) ? sanitize_text_field( wp_unslash( $_GET['tab'] ) ) : 'settings';
            ?>
            <h1 style="margin-bottom: 20px; display: flex; align-items: center; gap: 10px;">
                <img src="<?php echo esc_url( CODIHI_SKROUTZ_FREE_URL . 'assets/icon.png' ); ?>" style="width: 40px; height: 40px; border-radius: 8px; box-shadow: 0 0 10px rgba(0,0,0,0.5);" alt="Icon">
                <?php esc_html_e( 'Codihi Smart Cart Order Sync for Skroutz', 'codihi-smart-cart-order-sync-for-skroutz' ); ?>
                <span style="background:#f0f0f1; color:#50575e; font-size:12px; font-weight:600; padding:3px 10px; border-radius:12px; border:1px solid #dcdcde;">Free</span>
            </h1>

            <?php self::render_tax_notice(); ?>
            <h2 class="nav-tab-wrapper" style="margin-bottom: 20px;">
                <a href="?page=codihi-skroutz-settings&tab=settings" class="nav-tab <?php echo $active_tab == 'settings' ? 'nav-tab-active' : ''; ?>"><span class="dashicons dashicons-admin-settings" style="margin-top:4px;"></span> <?php esc_html_e( 'Settings', 'codihi-smart-cart-order-sync-for-skroutz' ); ?></a>
                <a href="?page=codihi-skroutz-settings&tab=manual" class="nav-tab <?php echo $active_tab == 'manual' ? 'nav-tab-active' : ''; ?>"><span class="dashicons dashicons-book" style="margin-top:4px;"></span> <?php esc_html_e( 'User Manual (Instructions)', 'codihi-smart-cart-order-sync-for-skroutz' ); ?></a>
            </h2>

            <?php if ( $active_tab == 'settings' ) : ?>

            <?php
            // Plain information only: the Pro features are not part of this plugin's code, so they
            // are listed here rather than shown as disabled settings.
            if ( ! $hide_pro_panel ) :
            $pro_features = array(
                array( 'dashicons-yes-alt', __( 'Order management', 'codihi-smart-cart-order-sync-for-skroutz' ), __( 'Accept, reject and print courier vouchers right from the WooCommerce order screen.', 'codihi-smart-cart-order-sync-for-skroutz' ) ),
                array( 'dashicons-clock', __( 'Auto Accept', 'codihi-smart-cart-order-sync-for-skroutz' ), __( 'New orders are accepted automatically, with the first or last available pick-up time.', 'codihi-smart-cart-order-sync-for-skroutz' ) ),
                array( 'dashicons-update', __( 'Manual import & safety net', 'codihi-smart-cart-order-sync-for-skroutz' ), __( 'Import an older order by its Skroutz code, and a scheduled check catches missed webhooks.', 'codihi-smart-cart-order-sync-for-skroutz' ) ),
                array( 'dashicons-shield', __( 'Advanced webhook security', 'codihi-smart-cart-order-sync-for-skroutz' ), __( 'Accepts calls only from Skroutz IP ranges and rejects replayed events.', 'codihi-smart-cart-order-sync-for-skroutz' ) ),
                array( 'dashicons-admin-generic', __( 'Order defaults', 'codihi-smart-cart-order-sync-for-skroutz' ), __( 'Default payment method, shipping method, customer and billing email for Skroutz orders.', 'codihi-smart-cart-order-sync-for-skroutz' ) ),
                array( 'dashicons-tag', __( 'Custom order statuses', 'codihi-smart-cart-order-sync-for-skroutz' ), __( 'Create new WooCommerce statuses such as "Shipped by Skroutz" for the status map.', 'codihi-smart-cart-order-sync-for-skroutz' ) ),
            );
            ?>
            <div style="position: relative; background: #fff; border: 1px solid #ccd0d4; border-top: 4px solid #f0b849; border-radius: 4px; padding: 18px 20px 20px; margin-bottom: 20px; box-shadow: 0 1px 1px rgba(0,0,0,.04);">
                <a href="<?php echo esc_url( self::get_pro_panel_toggle_url( 'hide' ) ); ?>" title="<?php esc_attr_e( 'Close', 'codihi-smart-cart-order-sync-for-skroutz' ); ?>" aria-label="<?php esc_attr_e( 'Close the Pro features panel', 'codihi-smart-cart-order-sync-for-skroutz' ); ?>" style="position:absolute; top:8px; right:8px; color:#787c82; text-decoration:none; box-shadow:none;"><span class="dashicons dashicons-no-alt" style="font-size:22px; width:22px; height:22px;"></span></a>
                <div style="display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:12px; margin-bottom:16px; padding-right:28px;">
                    <div>
                        <h2 style="margin:0 0 4px; display:flex; align-items:center; gap:8px;">
                            <?php esc_html_e( 'Available in Pro', 'codihi-smart-cart-order-sync-for-skroutz' ); ?>
                            <span style="background:#f0b849; color:#1d2327; font-size:10px; font-weight:700; padding:2px 6px; border-radius:3px; letter-spacing:0.5px;">PRO</span>
                        </h2>
                        <p style="margin:0; color:#50575e;"><?php esc_html_e( 'A separate plugin that also manages the order on Skroutz, straight from WooCommerce.', 'codihi-smart-cart-order-sync-for-skroutz' ); ?></p>
                    </div>
                    <a href="<?php echo esc_url( self::get_pro_upgrade_url() ); ?>" target="_blank" rel="noopener" class="button button-primary"><?php esc_html_e( 'Learn more about Pro', 'codihi-smart-cart-order-sync-for-skroutz' ); ?></a>
                </div>
                <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(max(240px, calc((100% - 24px) / 3)), 1fr)); gap:12px;">
                    <?php foreach ( $pro_features as $feature ) : ?>
                        <div style="background:#f6f7f7; border:1px solid #dcdcde; border-radius:6px; padding:14px;">
                            <span class="dashicons <?php echo esc_attr( $feature[0] ); ?>" style="color:#2271b1; font-size:24px; width:24px; height:24px;"></span>
                            <h3 style="margin:8px 0 4px; font-size:14px;"><?php echo esc_html( $feature[1] ); ?></h3>
                            <p style="margin:0; font-size:13px; color:#50575e;"><?php echo esc_html( $feature[2] ); ?></p>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>

            <form method="post" action="options.php">
                <?php settings_fields( 'codihi_skroutz_free_settings_group' ); ?>

                <h3 class="nav-tab-wrapper sub-tabs-wrapper" style="margin-top: 20px; border-bottom: 0; display: flex; flex-wrap: wrap;">
                    <a href="#skroutz-group-1" class="nav-tab nav-tab-active" style="margin-bottom: -1px; background: #fff; border-bottom: 1px solid #fff; display: inline-flex; align-items: center; gap: 4px;"><span class="dashicons dashicons-admin-network"></span> <?php esc_html_e( 'Connection', 'codihi-smart-cart-order-sync-for-skroutz' ); ?></a>
                    <a href="#skroutz-group-2" class="nav-tab" style="display: inline-flex; align-items: center; gap: 4px;"><span class="dashicons dashicons-chart-pie"></span> <?php esc_html_e( 'Matching', 'codihi-smart-cart-order-sync-for-skroutz' ); ?></a>
                    <a href="#skroutz-group-4" class="nav-tab" style="display: inline-flex; align-items: center; gap: 4px;"><span class="dashicons dashicons-admin-tools"></span> <?php esc_html_e( 'Automation', 'codihi-smart-cart-order-sync-for-skroutz' ); ?></a>
                    <a href="#skroutz-group-5" class="nav-tab" style="display: inline-flex; align-items: center; gap: 4px;"><span class="dashicons dashicons-bell"></span> <?php esc_html_e( 'Notifications', 'codihi-smart-cart-order-sync-for-skroutz' ); ?></a>
                    <a href="#skroutz-group-6" class="nav-tab" style="display: inline-flex; align-items: center; gap: 4px;"><span class="dashicons dashicons-randomize"></span> <?php esc_html_e( 'Status Map', 'codihi-smart-cart-order-sync-for-skroutz' ); ?></a>
                </h3>

                <div style="background: #fff; padding: 15px 20px 20px; border: 1px solid #c3c4c7; box-shadow: 0 1px 1px rgba(0,0,0,.04);">

                <div id="skroutz-group-1" class="skroutz-settings-group">
                    <h2 style="border-bottom: 1px solid #ccc; padding-bottom: 10px; margin-top: 5px;"><span class="dashicons dashicons-admin-network" style="margin-top:5px;"></span> <?php esc_html_e( 'Connection & Security', 'codihi-smart-cart-order-sync-for-skroutz' ); ?></h2>
                <table class="form-table">
                    <tr valign="top">
                        <th scope="row"><?php esc_html_e( 'Skroutz API Token', 'codihi-smart-cart-order-sync-for-skroutz' ); ?> <span class="dashicons dashicons-editor-help" title="<?php esc_attr_e( 'The access key (Token) given to you by the Skroutz Merchant Panel to communicate with their API.', 'codihi-smart-cart-order-sync-for-skroutz' ); ?>" style="color: #2271b1; cursor: help; vertical-align: middle; margin-left: 5px; font-size: 18px;"></span></th>
                        <td>
                            <input type="text" name="codihi_skroutz_free_api_token" value="<?php echo esc_attr( get_option('codihi_skroutz_free_api_token') ); ?>" style="width: 100%; max-width: 400px;" />
                            <p class="description"><?php esc_html_e( 'Paste the API Token you created from the Skroutz panel.', 'codihi-smart-cart-order-sync-for-skroutz' ); ?></p>
                        </td>
                    </tr>

                    <tr valign="top">
                        <th scope="row"><?php esc_html_e( 'Webhook Secret (Security)', 'codihi-smart-cart-order-sync-for-skroutz' ); ?> <span class="dashicons dashicons-editor-help" title="<?php esc_attr_e( 'Set a secret code that will protect your Webhook URL from malicious calls. Fill in the same in Skroutz.', 'codihi-smart-cart-order-sync-for-skroutz' ); ?>" style="color: #2271b1; cursor: help; vertical-align: middle; margin-left: 5px; font-size: 18px;"></span></th>
                        <td>
                            <input type="text" name="codihi_skroutz_free_webhook_secret" value="<?php echo esc_attr( $secret ); ?>" style="width: 100%; max-width: 400px;" />
                            <p class="description"><?php echo wp_kses_post( __( 'Set a random code (e.g. <code>my_secret_123</code>) to protect the Webhook URL.', 'codihi-smart-cart-order-sync-for-skroutz' ) ); ?></p>
                            <p>
                                <a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=codihi_skroutz_free_regenerate_secret' ), 'codihi_skroutz_free_regenerate_secret' ) ); ?>" class="button" onclick="return confirm( <?php echo esc_attr( wp_json_encode( __( 'Generate a new Webhook Secret? The current Webhook URL stops working immediately, so you must paste the new one into the Skroutz Merchants Panel.', 'codihi-smart-cart-order-sync-for-skroutz' ) ) ); ?> );"><?php esc_html_e( 'Generate new secret', 'codihi-smart-cart-order-sync-for-skroutz' ); ?></a>
                            </p>
                            <?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only confirmation flag after the nonce-protected redirect. ?>
                            <?php if ( isset( $_GET['codihi_skroutz_free_secret_renewed'] ) ) : ?>
                                <p style="color:#d63638; font-weight:600;"><?php esc_html_e( 'A new Webhook Secret was generated. Copy the Webhook URL below into the Skroutz Merchants Panel now, because the old URL no longer works.', 'codihi-smart-cart-order-sync-for-skroutz' ); ?></p>
                            <?php endif; ?>
                        </td>
                    </tr>

                    <tr valign="top">
                        <th scope="row"><?php esc_html_e( 'Webhook URL', 'codihi-smart-cart-order-sync-for-skroutz' ); ?></th>
                        <td>
                            <input type="text" readonly="readonly" value="<?php echo esc_url( $webhook_url ); ?>" style="width: 100%; max-width: 640px; font-family: monospace; background: #f6f7f7;" />
                            <p class="description"><?php esc_html_e( 'Copy this URL and paste it into the Webhook URL field inside the Skroutz Merchant Panel. It includes the Webhook Secret, so if you change the secret, save first and copy the URL again.', 'codihi-smart-cart-order-sync-for-skroutz' ); ?></p>
                        </td>
                    </tr>

                </table>
                </div>

                <div id="skroutz-group-2" class="skroutz-settings-group" style="display:none;">
                    <h2 style="border-bottom: 1px solid #ccc; padding-bottom: 10px; margin-top: 5px;"><span class="dashicons dashicons-chart-pie" style="margin-top:5px;"></span> <?php esc_html_e( 'Product Matching', 'codihi-smart-cart-order-sync-for-skroutz' ); ?></h2>
                <table class="form-table">
                    <tr valign="top">
                        <th scope="row"><?php esc_html_e( 'Unique ID (How products are matched)', 'codihi-smart-cart-order-sync-for-skroutz' ); ?> <span class="dashicons dashicons-editor-help" title="<?php esc_attr_e( 'Select the field by which the product will be searched in WooCommerce based on the SKU sent by Skroutz.', 'codihi-smart-cart-order-sync-for-skroutz' ); ?>" style="color: #2271b1; cursor: help; vertical-align: middle; margin-left: 5px; font-size: 18px;"></span></th>
                        <td>
                            <select name="codihi_skroutz_free_unique_id">
                                <option value="sku" <?php selected( get_option('codihi_skroutz_free_unique_id'), 'sku' ); ?>><?php esc_html_e( 'SKU', 'codihi-smart-cart-order-sync-for-skroutz' ); ?></option>
                                <option value="id" <?php selected( get_option('codihi_skroutz_free_unique_id'), 'id' ); ?>><?php esc_html_e( 'Product ID', 'codihi-smart-cart-order-sync-for-skroutz' ); ?></option>
                                <option value="custom_meta" <?php selected( get_option('codihi_skroutz_free_unique_id'), 'custom_meta' ); ?>><?php esc_html_e( 'Custom Meta Field (e.g. PrestaShop ID)', 'codihi-smart-cart-order-sync-for-skroutz' ); ?></option>
                                <option value="smart" <?php selected( get_option('codihi_skroutz_free_unique_id'), 'smart' ); ?>><?php esc_html_e( 'Smart Match', 'codihi-smart-cart-order-sync-for-skroutz' ); ?></option>
                            </select>
                            <p class="description" style="margin-top: 5px;">
                                <?php echo wp_kses_post( __( '<strong>SKU:</strong> Searches exclusively based on the SKU.<br><strong>Product ID:</strong> Searches exclusively based on the internal Post ID.<br><strong>Custom Meta:</strong> Ideal for Migrations (e.g. search based on PrestaShop ID).<br><strong>Smart Match:</strong> Searches sequentially in Custom Meta, SKU, Product ID, EAN and MPN (the safest choice if the XML changes).', 'codihi-smart-cart-order-sync-for-skroutz' ) ); ?>
                            </p>
                        </td>
                    </tr>

                    <tr valign="top">
                        <th scope="row"><?php esc_html_e( 'Custom Meta Key Name', 'codihi-smart-cart-order-sync-for-skroutz' ); ?> <span class="dashicons dashicons-editor-help" title="<?php esc_attr_e( 'If you selected Custom Meta Field above, fill in the meta key name here (e.g. _my_custom_sku).', 'codihi-smart-cart-order-sync-for-skroutz' ); ?>" style="color: #2271b1; cursor: help; vertical-align: middle; margin-left: 5px; font-size: 18px;"></span></th>
                        <td>
                            <input type="text" name="codihi_skroutz_free_custom_meta_key" value="<?php echo esc_attr( get_option('codihi_skroutz_free_custom_meta_key') ); ?>" style="width: 250px;" />
                            <p class="description"><?php echo wp_kses_post( __( 'Fill this in only if you selected <strong>"Custom Meta Field"</strong> above (e.g. <code>_prestashop_id</code>).', 'codihi-smart-cart-order-sync-for-skroutz' ) ); ?></p>
                        </td>
                    </tr>

                </table>
                </div>

                <div id="skroutz-group-4" class="skroutz-settings-group" style="display:none;">
                    <h2 style="border-bottom: 1px solid #ccc; padding-bottom: 10px; margin-top: 5px;"><span class="dashicons dashicons-admin-tools" style="margin-top:5px;"></span> <?php esc_html_e( 'Automation', 'codihi-smart-cart-order-sync-for-skroutz' ); ?></h2>
                <table class="form-table">
                    <tr valign="top">
                        <th scope="row"><?php esc_html_e( 'Auto Complete', 'codihi-smart-cart-order-sync-for-skroutz' ); ?> <span class="dashicons dashicons-editor-help" title="<?php esc_attr_e( 'If selected, the order will be set to Completed instead of the default status.', 'codihi-smart-cart-order-sync-for-skroutz' ); ?>" style="color: #2271b1; cursor: help; vertical-align: middle; margin-left: 5px; font-size: 18px;"></span></th>
                        <td>
                            <label>
                                <input type="checkbox" name="codihi_skroutz_free_auto_complete" value="1" <?php checked( 1, get_option( 'codihi_skroutz_free_auto_complete' ), true ); ?> />
                                <?php esc_html_e( 'Enable auto complete', 'codihi-smart-cart-order-sync-for-skroutz' ); ?>
                            </label>
                            <p class="description"><?php esc_html_e( 'Automatically change order status to "Completed" once Skroutz reports it as delivered.', 'codihi-smart-cart-order-sync-for-skroutz' ); ?></p>
                        </td>
                    </tr>
                </table>
                </div>

                <div id="skroutz-group-5" class="skroutz-settings-group" style="display:none;">
                    <h2 style="border-bottom: 1px solid #ccc; padding-bottom: 10px; margin-top: 5px;"><span class="dashicons dashicons-bell" style="margin-top:5px;"></span> <?php esc_html_e( 'Notifications & Logging', 'codihi-smart-cart-order-sync-for-skroutz' ); ?></h2>
                <table class="form-table">
                    <tr valign="top">
                        <th scope="row"><?php esc_html_e( 'Email Notification', 'codihi-smart-cart-order-sync-for-skroutz' ); ?> <span class="dashicons dashicons-editor-help" title="<?php esc_attr_e( 'Sends an automated email to the administrator every time a new Skroutz order comes in.', 'codihi-smart-cart-order-sync-for-skroutz' ); ?>" style="color: #2271b1; cursor: help; vertical-align: middle; margin-left: 5px; font-size: 18px;"></span></th>
                        <td>
                            <label>
                                <input type="checkbox" name="codihi_skroutz_free_email_notify" value="1" <?php checked( 1, get_option( 'codihi_skroutz_free_email_notify' ), true ); ?> />
                                <?php esc_html_e( 'Enable notification', 'codihi-smart-cart-order-sync-for-skroutz' ); ?>
                            </label>
                            <br><br>
                            <label><strong><?php esc_html_e( 'Recipient Email:', 'codihi-smart-cart-order-sync-for-skroutz' ); ?></strong></label><br>
                            <input type="email" name="codihi_skroutz_free_notify_email_address" value="<?php echo esc_attr( get_option('codihi_skroutz_free_notify_email_address') ); ?>" placeholder="<?php echo esc_attr( get_option('admin_email') ); ?>" style="width: 300px;" />
                            <p class="description"><?php
                            /* translators: %s: default WordPress admin email address */
                            echo wp_kses_post( sprintf( __( 'Leave blank to send to the default email (<code>%s</code>).', 'codihi-smart-cart-order-sync-for-skroutz' ), get_option('admin_email') ) );
                            ?></p>
                        </td>
                    </tr>

                    <tr valign="top">
                        <th scope="row"><?php esc_html_e( 'Logging', 'codihi-smart-cart-order-sync-for-skroutz' ); ?> <span class="dashicons dashicons-editor-help" title="<?php esc_attr_e( 'Saves error data in WooCommerce log (Logs -> smart-cart) for troubleshooting.', 'codihi-smart-cart-order-sync-for-skroutz' ); ?>" style="color: #2271b1; cursor: help; vertical-align: middle; margin-left: 5px; font-size: 18px;"></span></th>
                        <td>
                            <label>
                                <input type="checkbox" name="codihi_skroutz_free_enable_logs" value="1" <?php checked( 1, get_option( 'codihi_skroutz_free_enable_logs' ), true ); ?> />
                                <?php esc_html_e( 'Enable logging', 'codihi-smart-cart-order-sync-for-skroutz' ); ?>
                            </label>
                            <p class="description"><?php echo wp_kses_post( __( 'Calls will be logged in <code>smart-cart.log</code>.', 'codihi-smart-cart-order-sync-for-skroutz' ) ); ?></p>
                        </td>
                    </tr>
                </table>
                </div>

                <div id="skroutz-group-6" class="skroutz-settings-group" style="display:none;">
                    <h2 style="border-bottom: 1px solid #ccc; padding-bottom: 10px; margin-top: 5px;"><span class="dashicons dashicons-randomize" style="margin-top:5px;"></span> <?php esc_html_e( 'Status Mapping', 'codihi-smart-cart-order-sync-for-skroutz' ); ?></h2>
                <p><?php esc_html_e( 'Select which WooCommerce Order Status will automatically apply at each step of the Skroutz order.', 'codihi-smart-cart-order-sync-for-skroutz' ); ?></p>

                <table class="form-table">
                <?php
                $wc_statuses = wc_get_order_statuses();
                $skroutz_states = array(
                    'new'        => __( 'NEW / PLACED', 'codihi-smart-cart-order-sync-for-skroutz' ),
                    'accepted'   => __( 'ACCEPTED', 'codihi-smart-cart-order-sync-for-skroutz' ),
                    'ready'      => __( 'READY (For Courier)', 'codihi-smart-cart-order-sync-for-skroutz' ),
                    'dispatched' => __( 'DISPATCHED (With Courier)', 'codihi-smart-cart-order-sync-for-skroutz' ),
                    'delivered'  => __( 'DELIVERED', 'codihi-smart-cart-order-sync-for-skroutz' ),
                    'rejected'   => __( 'REJECTED (By Us)', 'codihi-smart-cart-order-sync-for-skroutz' ),
                    'canceled'   => __( 'CANCELED (By Customer/Skroutz)', 'codihi-smart-cart-order-sync-for-skroutz' ),
                    'expired'    => __( 'EXPIRED (Not accepted in time)', 'codihi-smart-cart-order-sync-for-skroutz' )
                );

                $default_maps = Codihi_Skroutz_Free_Webhook::default_status_mappings();

                foreach ( $skroutz_states as $s_key => $s_label ) {
                    $option_map = 'codihi_skroutz_free_status_map_' . $s_key;
                    $current_map = get_option( $option_map, '' );
                    // Nothing saved yet: the webhook falls back to the default, so show that one.
                    if ( '' === $current_map ) {
                        $current_map = str_replace( 'wc-', '', $default_maps[ $s_key ] ?? 'none' );
                    }

                    echo '<tr valign="top">';
                    echo '<th scope="row">' . esc_html( $s_label ) . '</th>';
                    echo '<td>';
                    echo '<select name="' . esc_attr( $option_map ) . '">';
                    // 'none' (not an empty value) so that "No Change" is really honoured instead of
                    // falling back to the default mapping.
                    echo '<option value="none" ' . selected( $current_map, 'none', false ) . '>-- ' . esc_html__( 'No Change (Ignore)', 'codihi-smart-cart-order-sync-for-skroutz' ) . ' --</option>';
                    foreach ( $wc_statuses as $wc_key => $wc_label ) {
                        // wc_key has "wc-" prefix usually, e.g. "wc-processing"
                        $clean_wc_key = str_replace('wc-', '', $wc_key);
                        echo '<option value="' . esc_attr( $clean_wc_key ) . '" ' . selected( $current_map, $clean_wc_key, false ) . '>' . esc_html( $wc_label ) . '</option>';
                    }
                    echo '</select>';

                    echo '</td>';
                    echo '</tr>';
                }
                ?>
                </table>

                </div><!-- end of white background wrapper -->

                <?php submit_button(); ?>
                </form>
            <?php elseif ( $active_tab == 'manual' ) :
                // Greek for Greek-speaking admins, English for everyone else; the switch below overrides it.
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only language switch on a capability-gated page.
                $manual_lang = isset( $_GET['manual_lang'] ) ? sanitize_key( wp_unslash( $_GET['manual_lang'] ) ) : '';
                if ( ! in_array( $manual_lang, array( 'el', 'en' ), true ) ) {
                    $manual_lang = ( 0 === strpos( get_user_locale(), 'el' ) ) ? 'el' : 'en';
                }
                $manual_lang_url = function ( $lang ) {
                    return add_query_arg( array( 'page' => 'codihi-skroutz-settings', 'tab' => 'manual', 'manual_lang' => $lang ), admin_url( 'admin.php' ) );
                };
                ?>
                <div style="background: #fff; padding: 40px; border-radius: 8px; box-shadow: 0 4px 6px rgba(0,0,0,0.05); max-width: 900px; line-height: 1.7; font-size: 15px; color:#3c434a;">
                    <p style="margin:0 0 10px; text-align:right; font-size:13px;">
                        <?php if ( 'el' === $manual_lang ) : ?>
                            <strong>Ελληνικά</strong> | <a href="<?php echo esc_url( $manual_lang_url( 'en' ) ); ?>">English</a>
                        <?php else : ?>
                            <a href="<?php echo esc_url( $manual_lang_url( 'el' ) ); ?>">Ελληνικά</a> | <strong>English</strong>
                        <?php endif; ?>
                    </p>
                <?php if ( 'el' === $manual_lang ) : ?>
                    <h1 style="border-bottom: 3px solid #0073aa; padding-bottom: 15px; margin-top: 0; color:#1d2327;">📘 Αναλυτικό Εγχειρίδιο Χρήσης & Λειτουργίας</h1>

                    <p style="font-size: 16px;">Καλώς ήρθατε στο πλήρες εγχειρίδιο λειτουργίας του <strong>Codihi Smart Cart Order Sync for Skroutz</strong>. Το συγκεκριμένο πρόσθετο έχει κατασκευαστεί αποκλειστικά για την αυτοματοποίηση και την άμεση επικοινωνία του WooCommerce καταστήματός σας με την πλατφόρμα του Skroutz Marketplace.</p>

                    <h2 style="margin-top:40px; color:#0073aa; font-size:22px;"><span class="dashicons dashicons-admin-settings"></span> 1. Ρυθμίσεις Σύνδεσης (API & Webhook)</h2>
                    <p>Η επικοινωνία του καταστήματός σας με το Skroutz βασίζεται σε δύο βασικούς πυλώνες: Το <strong>API</strong> και το <strong>Webhook</strong>.</p>
                    <ul style="list-style-type: disc; margin-left:20px;">
                        <li><strong>Skroutz API Token:</strong> Είναι το μυστικό "κλειδί" που επιτρέπει στο κατάστημά σας να λαμβάνει στοιχεία από το Skroutz (π.χ. πλήρη δεδομένα παραγγελίας). Θα το βρείτε μέσα στο Merchant Panel του Skroutz, στην ενότητα API.</li>
                        <li><strong>Webhook URL:</strong> Είναι ο "σταθμός" λήψης νέων παραγγελιών. Το Skroutz μόλις λάβει μια νέα παραγγελία, στέλνει "χτυπήματα" (ειδοποιήσεις) στο δικό σας Webhook URL για να τη μεταφέρει άμεσα στο WooCommerce σας. Αντιγράψτε το από το πεδίο «Webhook URL» της καρτέλας «Σύνδεση» (Connection) και επικολλήστε το στο Skroutz.</li>
                        <li><strong>Webhook Secret:</strong> Για λόγους υψίστης ασφαλείας, ορίζετε έναν τυχαίο κωδικό. Αυτός ο κωδικός εξασφαλίζει ότι οποιαδήποτε παραγγελία έρχεται στο Webhook σας, προέρχεται *αποκλειστικά* από το Skroutz και όχι από κάποιον κακόβουλο χρήστη.</li>
                    </ul>

                    <h2 style="margin-top:40px; color:#0073aa; font-size:22px;"><span class="dashicons dashicons-admin-links"></span> 2. Αντιστοίχιση Προϊόντων</h2>
                    <p>Για να μπορεί το WooCommerce να "καταλάβει" ποια προϊόντα αγοράστηκαν μέσω του Skroutz, ώστε να κατεβάσει το απόθεμα (Stock) τους, χρειάζεται έναν κοινό κωδικό.</p>
                    <ul style="list-style-type: disc; margin-left:20px;">
                        <li><strong>Unique ID (Τρόπος Αναζήτησης):</strong> Συνήθως τα προϊόντα στο Skroutz αντιστοιχίζονται με βάση το <strong>SKU</strong> ή το <strong>Product ID</strong>. Αν επιλέξετε <em>"Έξυπνη Ταυτοποίηση (Smart Match)"</em>, το πρόσθετο θα δοκιμάσει να βρει το προϊόν ελέγχοντας κατά σειρά: το Custom Meta (αν έχει οριστεί), έπειτα το SKU, το Post ID του WordPress, το EAN και τέλος το MPN.</li>
                        <li><strong>Παραλλαγές (ρούχα, παπούτσια κ.λπ.):</strong> Δεν χρειάζεται καμία ξεχωριστή ρύθμιση. Το Skroutz στέλνει σε κάθε γραμμή παραγγελίας το <code>shop_uid</code> (το προϊόν) και, για προϊόντα με μέγεθος, το <code>shop_variation_uid</code> (η παραλλαγή). Όταν υπάρχει <code>shop_variation_uid</code>, το plugin ψάχνει πρώτα την ίδια την παραλλαγή με τον τύπο αναγνωριστικού που έχετε επιλέξει (SKU, ID ή Custom Meta) και ελέγχει ότι ανήκει στο σωστό προϊόν, ώστε το απόθεμα να μειώνεται στο σωστό νούμερο. Αρκεί κάθε παραλλαγή στο WooCommerce να έχει το δικό της μοναδικό SKU (ή Custom Meta) που να ταιριάζει με αυτό που στέλνετε στο feed σας. Αν το <code>shop_uid</code> του feed σας είναι ήδη το SKU της παραλλαγής, λειτουργεί όπως πριν.</li>
                    </ul>

                    <h2 style="margin-top:40px; color:#0073aa; font-size:22px;"><span class="dashicons dashicons-update"></span> 3. Διαχείριση Αποθέματος (Stock)</h2>
                    <p>Η φιλοσοφία του αποθέματος ακολουθεί απόλυτα την εργοστασιακή λογική του WooCommerce για να αποφευχθούν "διπλο-εγγραφές" και σφάλματα. Το πρόσθετο ΔΕΝ στέλνει το απόθεμα του WooCommerce πίσω στο Skroutz· το απόθεμα στο Skroutz το ενημερώνετε όπως ήδη κάνετε (π.χ. μέσω του XML feed):</p>
                    <ul style="list-style-type: disc; margin-left:20px;">
                        <li>Μόλις μπει μια παραγγελία (Κατάσταση: Νέα), το απόθεμα <strong>δεσμεύεται αυτόματα</strong> ακριβώς όπως γίνεται με τις κανονικές παραγγελίες στο E-shop σας.</li>
                        <li>Αν η παραγγελία απορριφθεί ή ακυρωθεί στο Skroutz, το απόθεμα <strong>επιστρέφει αυτόματα</strong> πίσω στο προϊόν σας, όποια κατάσταση κι αν έχετε ορίσει στην καρτέλα «Καταστάσεις» (Status Map) (προεπιλογή: "Ακυρωμένη").</li>
                        <li><strong>ΠΡΟΣΟΧΗ:</strong> Όταν διαγράφετε εντελώς μια παραγγελία (Αποστολή στον Κάδο), το WooCommerce *δεν* επιστρέφει το απόθεμα.</li>
                    </ul>

                    <h2 style="margin-top:40px; color:#0073aa; font-size:22px;"><span class="dashicons dashicons-lock"></span> 4. Τι περιλαμβάνει η Free έκδοση</h2>
                    <p>Η Free έκδοση καλύπτει πλήρως την <strong>εισαγωγή</strong> παραγγελιών Skroutz στο WooCommerce (μέσω Webhook), τη διαχείριση αποθέματος, την αντιστοίχιση προϊόντων, τα email ειδοποιήσεων, και το Auto Complete. Η <strong>ενεργή διαχείριση</strong> της παραγγελίας προς το Skroutz (Αποδοχή, Απόρριψη, Vouchers, Auto Accept, Manual Import, Auto Sync) είναι διαθέσιμη στην <a href="<?php echo esc_url( self::get_pro_upgrade_url() ); ?>" target="_blank" rel="noopener"><strong>Pro έκδοση</strong></a>, που είναι ξεχωριστό πρόσθετο. Το πλαίσιο «Διαθέσιμο στην Pro» (Available in Pro) στην καρτέλα Ρυθμίσεις συνοψίζει τι περιλαμβάνει.<?php if ( $hide_pro_panel ) : ?> Το έχετε κλείσει· <a href="<?php echo esc_url( self::get_pro_panel_toggle_url( 'show' ) ); ?>">εμφάνιση ξανά</a>.<?php endif; ?></p>

                    <hr style="margin-top:40px; margin-bottom:20px; border-top: 1px solid #ccd0d4;">
                    <p style="color: #646970; font-size:14px; text-align:center;"><em>Ανάπτυξη & Υποστήριξη: <strong>Codihi.com</strong> — <a href="<?php echo esc_url( self::get_pro_upgrade_url() ); ?>" target="_blank" rel="noopener">Δείτε την Pro έκδοση</a></em></p>
                <?php else : ?>
                    <h1 style="border-bottom: 3px solid #0073aa; padding-bottom: 15px; margin-top: 0; color:#1d2327;">📘 User Manual</h1>

                    <p style="font-size: 16px;">Welcome to the user manual of <strong>Codihi Smart Cart Order Sync for Skroutz</strong>. This plugin brings the orders you receive through Skroutz Smart Cart into your WooCommerce store automatically.</p>

                    <h2 style="margin-top:40px; color:#0073aa; font-size:22px;"><span class="dashicons dashicons-admin-settings"></span> 1. Connection Settings (API & Webhook)</h2>
                    <p>Your store talks to Skroutz in two ways: the <strong>API</strong> and the <strong>Webhook</strong>.</p>
                    <ul style="list-style-type: disc; margin-left:20px;">
                        <li><strong>Skroutz API Token:</strong> the secret key that lets your store read data from Skroutz (e.g. the full order details). You will find it in the Skroutz Merchants Panel, under API.</li>
                        <li><strong>Webhook URL:</strong> the address where new orders arrive. Whenever a Skroutz order is created or changes state, Skroutz notifies this URL and the order is brought into WooCommerce straight away. Copy it from the "Webhook URL" field on the Connection tab and paste it into the Skroutz Merchants Panel.</li>
                        <li><strong>Webhook Secret:</strong> a random code that makes sure every call to your webhook really comes from Skroutz and not from someone else. One is generated automatically when the plugin is activated.</li>
                    </ul>

                    <h2 style="margin-top:40px; color:#0073aa; font-size:22px;"><span class="dashicons dashicons-admin-links"></span> 2. Product Matching</h2>
                    <p>To know which of your products were bought on Skroutz, and reduce their stock, WooCommerce needs a code that both sides share.</p>
                    <ul style="list-style-type: disc; margin-left:20px;">
                        <li><strong>Unique ID (how products are matched):</strong> products are usually matched by <strong>SKU</strong> or <strong>Product ID</strong>. With <em>Smart Match</em>, the plugin tries, in order: the Custom Meta field (if set), the SKU, the WordPress Post ID, the EAN and finally the MPN.</li>
                        <li><strong>Variations (clothes, shoes, etc.):</strong> no extra setting is needed. For every order line Skroutz sends the <code>shop_uid</code> (the product) and, for items with a size, the <code>shop_variation_uid</code> (the variation). When a <code>shop_variation_uid</code> is present the plugin first looks up the variation itself, using the identifier type you chose (SKU, ID or Custom Meta), and checks that it belongs to the matched product, so the stock of the right size is reduced. Every variation in WooCommerce needs its own unique SKU (or Custom Meta) matching what you send in your feed. If your feed already uses the variation SKU as <code>shop_uid</code>, it works as before.</li>
                    </ul>

                    <h2 style="margin-top:40px; color:#0073aa; font-size:22px;"><span class="dashicons dashicons-update"></span> 3. Stock Handling</h2>
                    <p>Stock follows WooCommerce's own built-in logic, so nothing is counted twice. The plugin does NOT send your WooCommerce stock back to Skroutz; keep your Skroutz stock up to date the way you already do (e.g. through your XML feed).</p>
                    <ul style="list-style-type: disc; margin-left:20px;">
                        <li>As soon as an order arrives (state: New), its stock is <strong>reduced automatically</strong>, exactly as with a normal order in your shop.</li>
                        <li>If the order is rejected or cancelled on Skroutz, the stock is <strong>restored automatically</strong>, whatever status you mapped it to in the Status Map (default: "Cancelled").</li>
                        <li><strong>NOTE:</strong> when you delete an order completely (Move to Trash), WooCommerce does <em>not</em> restore its stock.</li>
                    </ul>

                    <h2 style="margin-top:40px; color:#0073aa; font-size:22px;"><span class="dashicons dashicons-lock"></span> 4. What the Free version includes</h2>
                    <p>The Free version fully covers <strong>importing</strong> Skroutz orders into WooCommerce (through the webhook), stock handling, product matching, the status map, email notifications and Auto Complete. <strong>Managing</strong> the order on Skroutz (Accept, Reject, Vouchers, Auto Accept, Manual Import, Auto Sync) is available in the <a href="<?php echo esc_url( self::get_pro_upgrade_url() ); ?>" target="_blank" rel="noopener"><strong>Pro version</strong></a>, which is a separate plugin. The "Available in Pro" panel on the Settings tab sums up what it includes.<?php if ( $hide_pro_panel ) : ?> You have closed it; <a href="<?php echo esc_url( self::get_pro_panel_toggle_url( 'show' ) ); ?>">show it again</a>.<?php endif; ?></p>

                    <hr style="margin-top:40px; margin-bottom:20px; border-top: 1px solid #ccd0d4;">
                    <p style="color: #646970; font-size:14px; text-align:center;"><em>Development & Support: <strong>Codihi.com</strong> — <a href="<?php echo esc_url( self::get_pro_upgrade_url() ); ?>" target="_blank" rel="noopener">See the Pro version</a></em></p>
                <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
        <?php
    }

}
