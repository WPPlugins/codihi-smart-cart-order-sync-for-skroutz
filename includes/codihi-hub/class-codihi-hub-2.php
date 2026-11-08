<?php
/**
 * Codihi Plugins hub v2 — the shared top-level "Codihi Plugins" admin menu, now with the store catalog.
 *
 * Drop-in file: every Codihi plugin ships an identical copy next to class-codihi-hub.php (v1) and
 * requires both. Why a second class instead of editing v1 (see the v1 header for the full rules):
 *
 * - The class name carries the hub version, so several plugins (and several versions) coexist.
 * - Hub v2 hooks admin_menu at priority 3, earlier than v1 (4), so it creates the menu and v1 backs
 *   off ("slug already registered"). Plugins keep adding submenus to Codihi_Hub_1::SLUG — the slug
 *   is the same string — at admin_menu priority >= 10.
 *
 * What v2 adds on top of v1: the Overview also lists every plugin sold on codihi.com (fetched from
 * the shop's public WooCommerce Store API, cached, with a bundled fallback list) and links to the
 * product page so the customer can get it. No data about the site is sent.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! class_exists( 'Codihi_Hub_2' ) ) {

    class Codihi_Hub_2 {

        const SLUG       = 'codihi-plugins';
        const VERSION    = 2;
        const CAPABILITY = 'manage_options';

        const SHOP_URL    = 'https://codihi.com/shop/';
        const CATALOG_URL = 'https://codihi.com/wp-json/wc/store/v1/products?per_page=100';
        const TRANSIENT   = 'codihi_hub_catalog_v2';

        public static function register() {
            // Priority 5 - VERSION: v2 runs at 3 (v1 at 4), so the newest copy creates the menu.
            add_action( 'admin_menu', array( __CLASS__, 'register_menu' ), 5 - self::VERSION );
        }

        public static function register_menu() {
            global $admin_page_hooks;

            if ( ! empty( $admin_page_hooks[ self::SLUG ] ) ) {
                return; // A newer copy already created it.
            }

            add_menu_page(
                self::t( 'Codihi Plugins', 'Codihi Plugins' ),
                self::t( 'Codihi Plugins', 'Codihi Plugins' ),
                self::CAPABILITY,
                self::SLUG,
                array( __CLASS__, 'render_page' ),
                self::menu_icon( '<path fill="black" d="%s"/>' ),
                80.5 // Right under Settings: above that, the menu would be the last item before the Appearance separator and leave an odd gap.
            );

            // Renames the auto-generated first submenu entry from "Codihi Plugins" to "Overview".
            add_submenu_page(
                self::SLUG,
                self::t( 'Codihi Plugins', 'Codihi Plugins' ),
                self::t( 'Overview', 'Επισκόπηση' ),
                self::CAPABILITY,
                self::SLUG,
                array( __CLASS__, 'render_page' )
            );

            // v1 adds its own icon CSS; v2 owns it from here on (admin_head = older v1 copies).
            if ( class_exists( 'Codihi_Hub_1' ) ) {
                remove_action( 'admin_head', array( 'Codihi_Hub_1', 'print_menu_icon_css' ) );
                remove_action( 'admin_enqueue_scripts', array( 'Codihi_Hub_1', 'enqueue_assets' ) );
            }
            add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
        }

        /** Tiny EN/EL switch: the hub is shared by plugins with different text domains. */
        private static function t( $en, $el ) {
            $locale = function_exists( 'get_user_locale' ) ? get_user_locale() : get_locale();
            return 0 === strpos( (string) $locale, 'el' ) ? $el : $en;
        }

        private static function glyph_path() {
            return 'M10 1.5l7.4 4.25v8.5L10 18.5l-7.4-4.25v-8.5L10 1.5zm0 3.2a5.3 5.3 0 1 0 3.9 8.9l-1.5-1.3a3.3 3.3 0 1 1 0-4.6l1.5-1.3A5.3 5.3 0 0 0 10 4.7z';
        }

        /** Data-URI SVG of the hexagon glyph. $path_tpl is an SVG element with %s for the path data. */
        private static function menu_icon( $path_tpl, $defs = '' ) {
            $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20">' . $defs . sprintf( $path_tpl, self::glyph_path() ) . '</svg>';
            return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- required format for an SVG admin menu icon.
        }

        /**
         * Brand-gradient menu icon, always visible. The monochrome glyph registered in register_menu()
         * stays underneath as the fallback (and for admin schemes/plugins that strip this CSS).
         *
         * The gradient is an ::after overlay, not a replacement background-image: WP's svg-painter
         * rewrites every SVG data-URI background it finds into an inline, !important, single-colour one,
         * which would turn a gradient white again. The mono glyph is hidden by shrinking its background
         * (the painter never touches background-size).
         *
         * The Overview page styles are added on that page only.
         *
         * Attached with wp_add_inline_style() rather than echoed as a <style> tag, as WordPress.org requires.
         */
        public static function enqueue_assets( $hook ) {
            $uri = self::menu_icon(
                '<path fill="url(#g)" d="%s"/>',
                '<defs><linearGradient id="g" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#a855f7"/><stop offset="1" stop-color="#38bdf8"/></linearGradient></defs>'
            );
            $li  = '#adminmenu li.toplevel_page_codihi-plugins';
            $css = $li . ' div.wp-menu-image{position:relative;background-size:0 0 !important}'
                . $li . ' div.wp-menu-image::after{content:"";position:absolute;inset:0;background:url("' . $uri . '") center/20px 20px no-repeat;pointer-events:none}';

            if ( 'toplevel_page_' . self::SLUG === $hook ) {
                $css .= self::page_css();
            }

            wp_register_style( 'codihi-hub-menu-icon', false, array(), (string) self::VERSION );
            wp_enqueue_style( 'codihi-hub-menu-icon' );
            wp_add_inline_style( 'codihi-hub-menu-icon', $css );
        }

        /** Overview page styles. */
        private static function page_css() {
            return '.codihi-hub{background:#0b0f19;background-image:radial-gradient(circle at 15% 0%,rgba(168,85,247,.18),transparent 45%),radial-gradient(circle at 85% 10%,rgba(56,189,248,.15),transparent 45%);color:#e2e8f0;margin:20px 20px 0 0;padding:28px 32px 40px;border-radius:14px;font-family:Inter,-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;min-height:70vh}'
                . '.codihi-hub h1{font-size:30px;font-weight:700;margin:0 0 6px;background:linear-gradient(90deg,#a855f7,#38bdf8);-webkit-background-clip:text;background-clip:text;-webkit-text-fill-color:transparent;padding:0}'
                . '.codihi-hub__sub{color:#7dd3fc;margin:0 0 26px}'
                . '.codihi-hub h2.codihi-hub__section{font-size:18px;font-weight:700;color:#fff;margin:34px 0 4px;padding:0}'
                . '.codihi-hub__section-sub{color:#94a3b8;margin:0 0 16px;font-size:13px}'
                . '.codihi-hub__section-sub a{color:#7dd3fc}'
                . '.codihi-hub__grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(min(300px,100%),1fr));gap:18px}'
                . '.codihi-hub__card{background:rgba(30,41,59,.45);backdrop-filter:blur(10px);border:1px solid rgba(148,163,184,.18);border-radius:14px;padding:20px;display:flex;flex-direction:column;gap:10px;min-width:0}'
                . '.codihi-hub__card.is-active{border-color:rgba(56,189,248,.45);box-shadow:0 0 22px rgba(56,189,248,.08)}'
                . '.codihi-hub__head{display:flex;justify-content:space-between;gap:10px;align-items:flex-start}'
                . '.codihi-hub__name{font-size:16px;font-weight:700;color:#fff;margin:0}'
                . '.codihi-hub__badge{font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;padding:3px 9px;border-radius:999px;white-space:nowrap;background:rgba(148,163,184,.15);color:#94a3b8}'
                . '.codihi-hub__card.is-active .codihi-hub__badge,.codihi-hub__badge.is-ok{background:rgba(16,185,129,.15);color:#34d399}'
                . '.codihi-hub__desc{color:#94a3b8;font-size:13px;line-height:1.55;margin:0;flex:1;overflow-wrap:anywhere}'
                . '.codihi-hub__meta{color:#64748b;font-size:12px}'
                . '.codihi-hub__links{display:flex;flex-wrap:wrap;gap:8px;align-items:center}'
                . '.codihi-hub__links a{color:#0b0f19;background:linear-gradient(90deg,#a855f7,#38bdf8);padding:6px 12px;border-radius:8px;font-weight:600;font-size:12px;text-decoration:none}'
                . '.codihi-hub__links a:hover{box-shadow:0 0 14px rgba(168,85,247,.5)}'
                . '.codihi-hub__links a.is-ghost{background:transparent;color:#7dd3fc;border:1px solid rgba(125,211,252,.4)}'
                . '.codihi-hub__price{font-size:15px;font-weight:700;color:#fff}'
                . '.codihi-hub__price s{color:#64748b;font-weight:400;font-size:12px;margin-right:6px}'
                . '.codihi-hub__price.is-free{color:#34d399}'
                // Custom Plugin card: gradient border + glow so it stands apart from the products.
                . '.codihi-hub__card.is-custom{border:1px solid transparent;background:linear-gradient(160deg,rgba(46,22,84,.92),rgba(12,38,62,.92)) padding-box,linear-gradient(135deg,#a855f7,#38bdf8) border-box;box-shadow:0 0 28px rgba(168,85,247,.22),0 0 46px rgba(56,189,248,.1)}'
                . '.codihi-hub__card.is-custom .codihi-hub__name::before{content:"\2726";margin-right:7px;background:linear-gradient(90deg,#a855f7,#38bdf8);-webkit-background-clip:text;background-clip:text;-webkit-text-fill-color:transparent}'
                . '.codihi-hub__card.is-custom .codihi-hub__badge{background:linear-gradient(90deg,#a855f7,#38bdf8);color:#0b0f19}'
                . '.codihi-hub__card.is-custom .codihi-hub__desc{color:#cbd5e1}'
                . '.codihi-hub__card.is-custom .codihi-hub__price{font-size:18px;background:linear-gradient(90deg,#c084fc,#7dd3fc);-webkit-background-clip:text;background-clip:text;-webkit-text-fill-color:transparent;align-self:flex-start}';
        }

        /* ---------------------------------------------------------------------------------
         * Installed plugins
         * ------------------------------------------------------------------------------ */

        /** Installed Codihi plugins (Author contains "Codihi"), keyed by plugin basename. */
        private static function get_codihi_plugins() {
            if ( ! function_exists( 'get_plugins' ) ) {
                require_once ABSPATH . 'wp-admin/includes/plugin.php';
            }

            $found = array();
            foreach ( get_plugins() as $file => $data ) {
                if ( isset( $data['Author'] ) && false !== stripos( wp_strip_all_tags( $data['Author'] ), 'codihi' ) ) {
                    $found[ $file ] = $data;
                }
            }

            uasort(
                $found,
                function ( $a, $b ) {
                    return strcasecmp( $a['Name'], $b['Name'] );
                }
            );

            return $found;
        }

        /** A plugin's own Plugins-screen action links (Settings, Docs …); only meaningful when active. */
        private static function get_action_links( $file, $data ) {
            $links = apply_filters( 'plugin_action_links_' . $file, array(), $file, $data, 'all' );
            $links = apply_filters( 'codihi_hub_plugin_links', (array) $links, $file );

            return array_filter(
                $links,
                function ( $link ) {
                    return is_string( $link ) && false === strpos( $link, 'action=deactivate' ) && false === strpos( $link, 'action=activate' );
                }
            );
        }

        /**
         * Links to the hub submenu pages each plugin registered, keyed by plugin basename.
         *
         * Most Codihi plugins add no Plugins-screen action links, so the page a plugin put under
         * "Codihi Plugins" is found by asking which plugin folder its render callback lives in.
         */
        private static function get_page_links( $plugins ) {
            global $submenu;

            $out = array();
            if ( empty( $submenu[ self::SLUG ] ) ) {
                return $out;
            }

            foreach ( $submenu[ self::SLUG ] as $item ) {
                if ( empty( $item[2] ) || self::SLUG === $item[2] || false !== strpos( $item[2], '.php' ) ) {
                    continue;
                }
                $hook = get_plugin_page_hookname( $item[2], self::SLUG );
                $file = self::callback_file( $hook );
                if ( ! $file ) {
                    continue;
                }
                $file = wp_normalize_path( $file );
                foreach ( $plugins as $basename => $data ) {
                    $dir = wp_normalize_path( WP_PLUGIN_DIR . '/' . dirname( $basename ) . '/' );
                    if ( '.' !== dirname( $basename ) && 0 === strpos( $file, $dir ) ) {
                        $title = trim( wp_strip_all_tags( preg_replace( '#<span.*?</span>#s', '', $item[0] ) ) );
                        $out[ $basename ][] = '<a href="' . esc_url( admin_url( 'admin.php?page=' . $item[2] ) ) . '">' . esc_html( $title ) . '</a>';
                        break;
                    }
                }
            }

            return $out;
        }

        /** Source file of the first callback attached to a hook, or '' when it cannot be determined. */
        private static function callback_file( $hook ) {
            global $wp_filter;

            if ( empty( $wp_filter[ $hook ] ) ) {
                return '';
            }
            foreach ( $wp_filter[ $hook ]->callbacks as $callbacks ) {
                foreach ( $callbacks as $cb ) {
                    try {
                        $fn = $cb['function'];
                        if ( is_array( $fn ) ) {
                            $ref = new ReflectionMethod( $fn[0], $fn[1] );
                        } elseif ( is_string( $fn ) && false !== strpos( $fn, '::' ) ) {
                            $ref = new ReflectionMethod( $fn );
                        } elseif ( $fn instanceof Closure || is_string( $fn ) ) {
                            $ref = new ReflectionFunction( $fn );
                        } else {
                            $ref = new ReflectionMethod( $fn, '__invoke' );
                        }
                        return (string) $ref->getFileName();
                    } catch ( ReflectionException $e ) {
                        continue;
                    }
                }
            }
            return '';
        }

        /* ---------------------------------------------------------------------------------
         * Store catalog
         * ------------------------------------------------------------------------------ */

        /** Plugin folder => product slug on codihi.com, for names that differ between plugin and product. */
        private static function product_map() {
            return (array) apply_filters(
                'codihi_hub_product_map',
                array(
                    'aismartsearch'                  => 'ai-smart-search',
                    'ch-xml-feeds'                   => 'codihi-e-commerce-xml-feeds',
                    'codihi-cookie-consent'          => 'codihi-cookie-consent',
                    'codihi-cookie-consent-lite'     => 'codihi-cookie-consent-lite',
                    'codihi-extra-shipping-cost'     => 'codihi-extra-shipping-cost',
                    'codihi-skroutz-orders-api'      => 'codihi-skroutz-smart-cart-api',
                    'codihi-skroutz-orders-api-free' => 'codihi-smart-cart-order-sync-for-skroutz',
                    // Planned / draft products: the slug the product must have on codihi.com.
                    'codihi-ai-product-importer'     => 'codihi-ai-product-importer',
                    'codihi-quick-edit'              => 'codihi-quick-edit',
                    'codihi-semantic-search'         => 'codihi-semantic-search',
                    'codihi-wc-checkout-invoice'     => 'codihi-woocommerce-checkout-invoice',
                    'codihi-wc-mydata'               => 'codihi-woocommerce-mydata-integration',
                    'woocommerce-barcode-stock-updater' => 'woocommerce-barcode-stock-updater',
                    'codihi-product-presentation'    => 'codihi-product-presentation',
                    'codihi-language-switch'         => 'codihi-language-switch',
                )
            );
        }

        /** Product slugs of installed plugins, plus their lower-cased names for a name-based match. */
        private static function installed_keys( $plugins ) {
            $map   = self::product_map();
            $slugs = array();
            $names = array();
            foreach ( $plugins as $file => $data ) {
                $folder = dirname( $file );
                if ( isset( $map[ $folder ] ) ) {
                    $slugs[ $map[ $folder ] ] = true;
                }
                $slugs[ $folder ]                           = true;
                $names[ strtolower( trim( $data['Name'] ) ) ] = true;
            }
            return array( $slugs, $names );
        }

        /** Used when codihi.com cannot be reached: names and links only, no prices. */
        private static function fallback_catalog() {
            $items = array(
                'AI Smart Search'                     => 'ai-smart-search',
                'Codihi XML Feeds'                    => 'codihi-e-commerce-xml-feeds',
                'Codihi Cookie Consent'               => 'codihi-cookie-consent',
                'Codihi Cookie Consent Lite'          => 'codihi-cookie-consent-lite',
                'Codihi Extra Shipping Cost'          => 'codihi-extra-shipping-cost',
                'Codihi Smart Cart Order Sync for Skroutz Pro' => 'codihi-skroutz-smart-cart-api',
                'Codihi Smart Cart Order Sync for Skroutz'     => 'codihi-smart-cart-order-sync-for-skroutz',
            );
            $out = array();
            foreach ( $items as $name => $slug ) {
                $out[] = array(
                    'name'     => $name,
                    'slug'     => $slug,
                    'url'      => 'https://codihi.com/product/' . $slug . '/',
                    'desc'     => '',
                    'category' => '',
                    'price'    => '',
                    'regular'  => '',
                    'free'     => false,
                );
            }
            return $out;
        }

        private static function format_price( $minor, $prices ) {
            $unit = isset( $prices['currency_minor_unit'] ) ? (int) $prices['currency_minor_unit'] : 2;
            $dec  = isset( $prices['currency_decimal_separator'] ) ? (string) $prices['currency_decimal_separator'] : '.';
            $tho  = isset( $prices['currency_thousand_separator'] ) ? (string) $prices['currency_thousand_separator'] : ',';
            $num  = (float) $minor / pow( 10, $unit );
            // Whole amounts read better without ",00".
            $text = number_format( $num, ( floor( $num ) === $num ) ? 0 : $unit, $dec, $tho );
            $pre  = isset( $prices['currency_prefix'] ) ? $prices['currency_prefix'] : '';
            $suf  = isset( $prices['currency_suffix'] ) ? $prices['currency_suffix'] : '';
            return html_entity_decode( wp_strip_all_tags( $pre . $text . $suf ), ENT_QUOTES, 'UTF-8' );
        }

        /** Fetches the live catalog; returns null on any failure. */
        private static function fetch_catalog() {
            $response = wp_remote_get(
                self::CATALOG_URL,
                array(
                    'timeout'     => 6,
                    'redirection' => 2,
                    'headers'     => array( 'Accept' => 'application/json' ),
                )
            );
            if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
                return null;
            }
            $rows = json_decode( wp_remote_retrieve_body( $response ), true );
            if ( ! is_array( $rows ) || ! $rows ) {
                return null;
            }

            $out = array();
            foreach ( $rows as $row ) {
                if ( ! is_array( $row ) || empty( $row['name'] ) || empty( $row['permalink'] ) ) {
                    continue;
                }
                $host = wp_parse_url( (string) $row['permalink'], PHP_URL_HOST );
                if ( ! $host || ! preg_match( '/(^|\.)codihi\.com$/i', $host ) ) {
                    continue; // Only ever link to codihi.com.
                }

                $prices  = isset( $row['prices'] ) && is_array( $row['prices'] ) ? $row['prices'] : array();
                $price   = isset( $prices['price'] ) ? (int) $prices['price'] : 0;
                $regular = isset( $prices['regular_price'] ) ? (int) $prices['regular_price'] : 0;
                $desc    = trim( preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( isset( $row['short_description'] ) ? $row['short_description'] : '' ), ENT_QUOTES, 'UTF-8' ) ) );
                $cats    = isset( $row['categories'][0]['name'] ) ? $row['categories'][0]['name'] : '';

                $out[] = array(
                    'name'     => html_entity_decode( wp_strip_all_tags( $row['name'] ), ENT_QUOTES, 'UTF-8' ),
                    'slug'     => isset( $row['slug'] ) ? sanitize_title( $row['slug'] ) : '',
                    'url'      => esc_url_raw( $row['permalink'] ),
                    'desc'     => $desc,
                    'category' => html_entity_decode( wp_strip_all_tags( $cats ), ENT_QUOTES, 'UTF-8' ),
                    'price'    => $price > 0 ? self::format_price( $price, $prices ) : '',
                    'regular'  => ( $regular > $price && $price > 0 ) ? self::format_price( $regular, $prices ) : '',
                    'free'     => 0 === $price,
                );
            }

            return $out ? $out : null;
        }

        /** Cached catalog: 12 h when live, 15 min when the fallback list is in use. */
        private static function get_catalog() {
            $cached = get_transient( self::TRANSIENT );
            if ( is_array( $cached ) && $cached ) {
                return $cached;
            }
            $live = self::fetch_catalog();
            if ( $live ) {
                set_transient( self::TRANSIENT, $live, 12 * HOUR_IN_SECONDS );
                return $live;
            }
            $fallback = self::fallback_catalog();
            set_transient( self::TRANSIENT, $fallback, 15 * MINUTE_IN_SECONDS );
            return $fallback;
        }

        private static function shop_link( $url ) {
            return add_query_arg(
                array(
                    'utm_source'   => 'codihi-hub',
                    'utm_medium'   => 'wp-admin',
                    'utm_campaign' => 'overview',
                ),
                $url
            );
        }

        /* ---------------------------------------------------------------------------------
         * Overview page
         * ------------------------------------------------------------------------------ */

        public static function render_page() {
            if ( ! current_user_can( self::CAPABILITY ) ) {
                return;
            }

            // "Refresh" link: drop the cached catalog.
            if ( isset( $_GET['codihi_hub_refresh'] ) && check_admin_referer( 'codihi_hub_refresh' ) ) {
                delete_transient( self::TRANSIENT );
            }

            $plugins    = self::get_codihi_plugins();
            $page_links = self::get_page_links( $plugins );
            $catalog    = self::get_catalog();
            list( $inst_slugs, $inst_names ) = self::installed_keys( $plugins );
            $refresh_url = wp_nonce_url( add_query_arg( array( 'page' => self::SLUG, 'codihi_hub_refresh' => 1 ), admin_url( 'admin.php' ) ), 'codihi_hub_refresh' );
            ?>
            <div class="wrap codihi-hub">
                <h1><?php echo esc_html( self::t( 'Codihi Plugins', 'Codihi Plugins' ) ); ?></h1>
                <p class="codihi-hub__sub"><?php echo esc_html( self::t( 'Every Codihi plugin installed on this site, and everything else you can get from Codihi.', 'Όλα τα Codihi plugins αυτού του site, και ό,τι άλλο μπορείτε να πάρετε από την Codihi.' ) ); ?></p>

                <?php if ( $plugins ) : ?>
                    <h2 class="codihi-hub__section"><?php echo esc_html( self::t( 'Installed on this site', 'Εγκατεστημένα σε αυτό το site' ) ); ?></h2>
                    <p class="codihi-hub__section-sub"><?php echo esc_html( self::t( 'Open a plugin’s settings from here.', 'Ανοίξτε τις ρυθμίσεις κάθε plugin από εδώ.' ) ); ?></p>
                    <div class="codihi-hub__grid">
                        <?php foreach ( $plugins as $file => $data ) : ?>
                            <?php
                            $active = is_plugin_active( $file );
                            $links  = $active ? self::get_action_links( $file, $data ) : array();
                            if ( $active && ! empty( $page_links[ $file ] ) ) {
                                // Skip pages the plugin already exposes through its own action links.
                                $have_hrefs = implode( ' ', $links );
                                foreach ( $page_links[ $file ] as $page_link ) {
                                    preg_match( '/href="([^"]+)"/', $page_link, $m );
                                    if ( empty( $m[1] ) || false === strpos( $have_hrefs, $m[1] ) ) {
                                        array_unshift( $links, $page_link );
                                    }
                                }
                            }
                            ?>
                            <div class="codihi-hub__card<?php echo $active ? ' is-active' : ''; ?>">
                                <div class="codihi-hub__head">
                                    <h3 class="codihi-hub__name"><?php echo esc_html( $data['Name'] ); ?></h3>
                                    <span class="codihi-hub__badge"><?php echo esc_html( $active ? self::t( 'Active', 'Ενεργό' ) : self::t( 'Inactive', 'Ανενεργό' ) ); ?></span>
                                </div>
                                <p class="codihi-hub__desc"><?php echo esc_html( wp_strip_all_tags( $data['Description'] ) ); ?></p>
                                <span class="codihi-hub__meta">v<?php echo esc_html( $data['Version'] ); ?></span>
                                <?php if ( $links ) : ?>
                                    <div class="codihi-hub__links">
                                        <?php foreach ( $links as $link ) : ?>
                                            <?php echo wp_kses( $link, array( 'a' => array( 'href' => true, 'target' => true, 'rel' => true, 'aria-label' => true ) ) ); ?>
                                        <?php endforeach; ?>
                                    </div>
                                <?php elseif ( ! $active && current_user_can( 'activate_plugins' ) ) : ?>
                                    <div class="codihi-hub__links">
                                        <a href="<?php echo esc_url( admin_url( 'plugins.php?s=' . rawurlencode( $data['Name'] ) ) ); ?>"><?php echo esc_html( self::t( 'Open in Plugins', 'Άνοιγμα στα Plugins' ) ); ?></a>
                                    </div>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <h2 class="codihi-hub__section"><?php echo esc_html( self::t( 'Get more from Codihi', 'Δείτε περισσότερα από την Codihi' ) ); ?></h2>
                <p class="codihi-hub__section-sub">
                    <?php echo esc_html( self::t( 'All our plugins, on codihi.com.', 'Όλα τα plugins μας, στο codihi.com.' ) ); ?>
                    <a href="<?php echo esc_url( self::shop_link( self::SHOP_URL ) ); ?>" target="_blank" rel="noopener"><?php echo esc_html( self::t( 'Browse the shop', 'Δείτε το κατάστημα' ) ); ?></a>
                    · <a href="<?php echo esc_url( $refresh_url ); ?>"><?php echo esc_html( self::t( 'Refresh list', 'Ανανέωση λίστας' ) ); ?></a>
                </p>
                <div class="codihi-hub__grid">
                    <?php self::render_custom_card(); ?>
                    <?php foreach ( $catalog as $product ) : ?>
                        <?php
                        $have = ( '' !== $product['slug'] && isset( $inst_slugs[ $product['slug'] ] ) ) || isset( $inst_names[ strtolower( trim( $product['name'] ) ) ] );
                        ?>
                        <div class="codihi-hub__card<?php echo $have ? ' is-active' : ''; ?>">
                            <div class="codihi-hub__head">
                                <h3 class="codihi-hub__name"><?php echo esc_html( $product['name'] ); ?></h3>
                                <?php if ( $have ) : ?>
                                    <span class="codihi-hub__badge is-ok"><?php echo esc_html( self::t( 'Installed', 'Εγκατεστημένο' ) ); ?></span>
                                <?php elseif ( '' !== $product['category'] ) : ?>
                                    <span class="codihi-hub__badge"><?php echo esc_html( $product['category'] ); ?></span>
                                <?php endif; ?>
                            </div>
                            <?php if ( '' !== $product['desc'] ) : ?>
                                <p class="codihi-hub__desc"><?php echo esc_html( $product['desc'] ); ?></p>
                            <?php else : ?>
                                <p class="codihi-hub__desc"></p>
                            <?php endif; ?>
                            <?php if ( $product['free'] ) : ?>
                                <span class="codihi-hub__price is-free"><?php echo esc_html( self::t( 'Free', 'Δωρεάν' ) ); ?></span>
                            <?php elseif ( '' !== $product['price'] ) : ?>
                                <span class="codihi-hub__price"><?php if ( '' !== $product['regular'] ) : ?><s><?php echo esc_html( $product['regular'] ); ?></s><?php endif; ?><?php echo esc_html( $product['price'] ); ?></span>
                            <?php endif; ?>
                            <div class="codihi-hub__links">
                                <a class="<?php echo $have ? 'is-ghost' : ''; ?>" href="<?php echo esc_url( self::shop_link( $product['url'] ) ); ?>" target="_blank" rel="noopener">
                                    <?php echo esc_html( $have ? self::t( 'Details', 'Λεπτομέρειες' ) : self::t( 'Get it on codihi.com', 'Αποκτήστε το στο codihi.com' ) ); ?>
                                </a>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php
        }

        /**
         * "Custom plugin" card first in the catalog: a made-to-order service, not a shop product,
         * so it is built here and always shown, whatever the catalog fetch returned.
         */
        private static function render_custom_card() {
            $el      = 'el' === self::t( 'en', 'el' );
            $base    = $el ? 'https://codihi.com/el/' : 'https://codihi.com/';
            $contact = self::shop_link( $base . 'contact/' );
            $chat    = self::shop_link( $base . '#ai-chat' ); // The theme opens the AI chat on #ai-chat.
            ?>
            <div class="codihi-hub__card is-custom">
                <div class="codihi-hub__head">
                    <h3 class="codihi-hub__name"><?php echo esc_html( self::t( 'Custom Plugin', 'Custom Plugin' ) ); ?></h3>
                    <span class="codihi-hub__badge"><?php echo esc_html( self::t( 'Made to order', 'Κατά παραγγελία' ) ); ?></span>
                </div>
                <p class="codihi-hub__desc"><?php echo esc_html( self::t( 'Need something no plugin does yet? We build a WordPress / WooCommerce plugin for your exact needs, and we can start right away: send us your specifications, or describe what you want to the AI assistant on codihi.com and it will help you put them together.', 'Χρειάζεστε κάτι που δεν το κάνει κανένα plugin; Φτιάχνουμε plugin για WordPress / WooCommerce ακριβώς για τις ανάγκες σας, και ξεκινάμε άμεσα: στείλτε μας τις προδιαγραφές σας, ή περιγράψτε τι θέλετε στον AI βοηθό του codihi.com και θα σας βοηθήσει να τις διαμορφώσετε.' ) ); ?></p>
                <span class="codihi-hub__price"><?php echo esc_html( self::t( 'from €90', 'από 90 €' ) ); ?></span>
                <div class="codihi-hub__links">
                    <a href="<?php echo esc_url( $contact ); ?>" target="_blank" rel="noopener"><?php echo esc_html( self::t( 'Send your specifications', 'Στείλτε προδιαγραφές' ) ); ?></a>
                    <a class="is-ghost" href="<?php echo esc_url( $chat ); ?>" target="_blank" rel="noopener"><?php echo esc_html( self::t( 'Ask the AI assistant', 'Ρωτήστε τον AI βοηθό' ) ); ?></a>
                </div>
            </div>
            <?php
        }
    }

    Codihi_Hub_2::register();
}
