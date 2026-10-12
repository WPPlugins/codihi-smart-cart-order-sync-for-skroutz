<?php
/**
 * Codihi Plugins hub — the shared top-level "Codihi Plugins" admin menu.
 *
 * Drop-in file: every Codihi plugin can ship an identical copy of this file and require it.
 * The rules that make several copies coexist safely:
 *
 * 1. The class name carries the hub *version* (Codihi_Hub_1). A future, incompatible hub ships as
 *    Codihi_Hub_2 — a plain "Codihi_Hub" name would let whichever plugin loads first win, and
 *    every other plugin would silently run a stranger's (possibly older) copy.
 * 2. Newer hub versions hook admin_menu at an *earlier* priority (see register()), so the newest
 *    copy installed on the site is the one that actually creates the menu.
 * 3. The menu is created only once: a later copy sees the slug in $admin_page_hooks and backs off.
 *
 * A Codihi plugin joins the hub simply by calling add_submenu_page( Codihi_Hub_1::SLUG, ... ) on
 * admin_menu at priority >= 10. It can additionally keep entries in other menus (Settings,
 * WooCommerce, Products …) wherever its audience expects to find it.
 *
 * The Overview page lists every installed plugin whose Author is "Codihi" and harvests each
 * active plugin's own Plugins-screen action links (Settings, Docs …), so even Codihi plugins that
 * were written before the hub existed are reachable from here without touching their code.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! class_exists( 'Codihi_Hub_1' ) ) {

    class Codihi_Hub_1 {

        const SLUG    = 'codihi-plugins';
        const VERSION = 1;

        /** Overview page capability. Submenus declare their own; WP re-points the parent for users who only have those. */
        const CAPABILITY = 'manage_options';

        /** True once this copy has created the menu, so only the owner styles the Overview page. */
        private static $owns_menu = false;

        public static function register() {
            // Priority 5 - VERSION: hub v2 runs at 3, v3 at 2 … so the newest copy creates the menu.
            add_action( 'admin_menu', array( __CLASS__, 'register_menu' ), 5 - self::VERSION );
            add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
        }

        /**
         * Brand-coloured menu icon, plus the Overview page styles when this copy owns the menu.
         *
         * The monochrome glyph registered in register_menu() stays the resting icon (WP recolours it to
         * the admin scheme). On hover and while a Codihi screen is open it switches to the purple→cyan
         * brand gradient. Gated on the slug being registered.
         *
         * Attached with wp_add_inline_style() rather than echoed as a <style> tag, as WordPress.org requires.
         */
        public static function enqueue_assets( $hook ) {
            global $admin_page_hooks;

            if ( empty( $admin_page_hooks[ self::SLUG ] ) ) {
                return;
            }

            $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><defs><linearGradient id="g" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#a855f7"/><stop offset="1" stop-color="#38bdf8"/></linearGradient></defs><path fill="url(#g)" d="M10 1.5l7.4 4.25v8.5L10 18.5l-7.4-4.25v-8.5L10 1.5zm0 3.2a5.3 5.3 0 1 0 3.9 8.9l-1.5-1.3a3.3 3.3 0 1 1 0-4.6l1.5-1.3A5.3 5.3 0 0 0 10 4.7z"/></svg>';
            $uri = 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- required format for an SVG data URI.

            // !important: WP's svg-painter writes the scheme-coloured icon inline.
            $css = '#adminmenu li.toplevel_page_codihi-plugins:hover div.wp-menu-image,'
                . '#adminmenu li.toplevel_page_codihi-plugins.wp-has-current-submenu div.wp-menu-image,'
                . '#adminmenu li.toplevel_page_codihi-plugins.current div.wp-menu-image{'
                . 'background-image:url("' . $uri . '") !important;background-size:20px 20px !important;opacity:1}';

            if ( self::$owns_menu && 'toplevel_page_' . self::SLUG === $hook ) {
                $css .= self::page_css();
            }

            wp_register_style( 'codihi-hub-1', false, array(), (string) self::VERSION );
            wp_enqueue_style( 'codihi-hub-1' );
            wp_add_inline_style( 'codihi-hub-1', $css );
        }

        /** Overview page styles. */
        private static function page_css() {
            return '.codihi-hub{background:#0b0f19;background-image:radial-gradient(circle at 15% 0%,rgba(168,85,247,.18),transparent 45%),radial-gradient(circle at 85% 10%,rgba(56,189,248,.15),transparent 45%);color:#e2e8f0;margin:20px 20px 0 0;padding:28px 32px 40px;border-radius:14px;font-family:Inter,-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;min-height:70vh}'
                . '.codihi-hub h1{font-size:30px;font-weight:700;margin:0 0 6px;background:linear-gradient(90deg,#a855f7,#38bdf8);-webkit-background-clip:text;background-clip:text;-webkit-text-fill-color:transparent;padding:0}'
                . '.codihi-hub__sub{color:#7dd3fc;margin:0 0 26px}'
                . '.codihi-hub__grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(min(300px,100%),1fr));gap:18px}'
                . '.codihi-hub__card{background:rgba(30,41,59,.45);backdrop-filter:blur(10px);border:1px solid rgba(148,163,184,.18);border-radius:14px;padding:20px;display:flex;flex-direction:column;gap:10px;min-width:0}'
                . '.codihi-hub__card.is-active{border-color:rgba(56,189,248,.45);box-shadow:0 0 22px rgba(56,189,248,.08)}'
                . '.codihi-hub__head{display:flex;justify-content:space-between;gap:10px;align-items:flex-start}'
                . '.codihi-hub__name{font-size:16px;font-weight:700;color:#fff;margin:0}'
                . '.codihi-hub__badge{font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;padding:3px 9px;border-radius:999px;white-space:nowrap;background:rgba(148,163,184,.15);color:#94a3b8}'
                . '.codihi-hub__card.is-active .codihi-hub__badge{background:rgba(16,185,129,.15);color:#34d399}'
                . '.codihi-hub__desc{color:#94a3b8;font-size:13px;line-height:1.55;margin:0;flex:1;overflow-wrap:anywhere}'
                . '.codihi-hub__meta{color:#64748b;font-size:12px}'
                . '.codihi-hub__links{display:flex;flex-wrap:wrap;gap:8px}'
                . '.codihi-hub__links a{color:#0b0f19;background:linear-gradient(90deg,#a855f7,#38bdf8);padding:6px 12px;border-radius:8px;font-weight:600;font-size:12px;text-decoration:none}'
                . '.codihi-hub__links a:hover{box-shadow:0 0 14px rgba(168,85,247,.5)}';
        }

        public static function register_menu() {
            global $admin_page_hooks;

            if ( ! empty( $admin_page_hooks[ self::SLUG ] ) ) {
                return; // Another (newer) copy already created it.
            }
            self::$owns_menu = true;

            add_menu_page(
                self::t( 'Codihi Plugins', 'Codihi Plugins' ),
                self::t( 'Codihi Plugins', 'Codihi Plugins' ),
                self::CAPABILITY,
                self::SLUG,
                array( __CLASS__, 'render_page' ),
                self::menu_icon(),
                58.7 // Just below WooCommerce/Products, above Appearance.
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
        }

        /**
         * Tiny EN/EL switch for the hub's handful of strings.
         *
         * The hub is shared by many plugins, each with its own text domain, so it cannot rely on
         * any one plugin's translation files being loaded.
         */
        private static function t( $en, $el ) {
            $locale = function_exists( 'get_user_locale' ) ? get_user_locale() : get_locale();
            return 0 === strpos( (string) $locale, 'el' ) ? $el : $en;
        }

        /** Monochrome hexagon glyph; WP recolours data-URI SVG menu icons to match the admin scheme. */
        private static function menu_icon() {
            $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path fill="black" d="M10 1.5l7.4 4.25v8.5L10 18.5l-7.4-4.25v-8.5L10 1.5zm0 3.2a5.3 5.3 0 1 0 3.9 8.9l-1.5-1.3a3.3 3.3 0 1 1 0-4.6l1.5-1.3A5.3 5.3 0 0 0 10 4.7z"/></svg>';
            return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- required format for an SVG admin menu icon.
        }

        /**
         * Installed Codihi plugins, keyed by plugin basename.
         *
         * @return array
         */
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

        /**
         * A plugin's own action links as the Plugins screen would show them (Settings, Docs …).
         *
         * Only meaningful for active plugins — inactive ones have no filters registered.
         */
        private static function get_action_links( $file, $data ) {
            $links = apply_filters( 'plugin_action_links_' . $file, array(), $file, $data, 'all' );

            /**
             * Lets a Codihi plugin add or override its hub links explicitly.
             *
             * @param array  $links Array of <a> HTML strings.
             * @param string $file  Plugin basename.
             */
            $links = apply_filters( 'codihi_hub_plugin_links', (array) $links, $file );

            // Drop core's generic Deactivate/Activate/Delete links if a plugin re-added them.
            return array_filter(
                $links,
                function ( $link ) {
                    return is_string( $link ) && false === strpos( $link, 'action=deactivate' ) && false === strpos( $link, 'action=activate' );
                }
            );
        }

        public static function render_page() {
            if ( ! current_user_can( self::CAPABILITY ) ) {
                return;
            }

            $plugins = self::get_codihi_plugins();
            ?>
            <div class="wrap codihi-hub">
                <h1><?php echo esc_html( self::t( 'Codihi Plugins', 'Codihi Plugins' ) ); ?></h1>
                <p class="codihi-hub__sub"><?php echo esc_html( self::t( 'Every Codihi plugin installed on this site, in one place.', 'Όλα τα Codihi plugins αυτού του site, σε ένα σημείο.' ) ); ?></p>

                <div class="codihi-hub__grid">
                    <?php foreach ( $plugins as $file => $data ) : ?>
                        <?php
                        $active = is_plugin_active( $file );
                        $links  = $active ? self::get_action_links( $file, $data ) : array();
                        ?>
                        <div class="codihi-hub__card<?php echo $active ? ' is-active' : ''; ?>">
                            <div class="codihi-hub__head">
                                <h2 class="codihi-hub__name"><?php echo esc_html( $data['Name'] ); ?></h2>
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
            </div>
            <?php
        }
    }

    Codihi_Hub_1::register();
}
