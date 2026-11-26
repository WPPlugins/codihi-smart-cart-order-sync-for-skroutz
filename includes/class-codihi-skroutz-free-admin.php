<?php
/**
 * Admin UI for Codihi Smart Cart Order Sync for Skroutz
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Codihi_Skroutz_Free_Admin {

    public static function init() {
        add_action( 'add_meta_boxes', array( __CLASS__, 'add_skroutz_meta_box' ) );
        add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_scripts' ) );

        // Order List UI (Columns)
        add_filter( 'manage_edit-shop_order_columns', array( __CLASS__, 'add_skroutz_column' ), 20 );
        add_action( 'manage_shop_order_posts_custom_column', array( __CLASS__, 'render_skroutz_column' ), 20, 2 );
        add_filter( 'manage_woocommerce_page_wc-orders_columns', array( __CLASS__, 'add_skroutz_column' ), 20 );
        add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( __CLASS__, 'render_skroutz_column' ), 20, 2 );
        add_filter( 'manage_edit-shop_order_sortable_columns', array( __CLASS__, 'skroutz_sortable_column' ) );
        add_filter( 'manage_woocommerce_page_wc-orders_sortable_columns', array( __CLASS__, 'skroutz_sortable_column' ) );

        // Order List Filter
        add_action( 'restrict_manage_posts', array( __CLASS__, 'add_skroutz_filter' ) );
        add_action( 'woocommerce_order_list_table_restrict_manage_orders', array( __CLASS__, 'add_skroutz_filter' ) );
        add_action( 'pre_get_posts', array( __CLASS__, 'handle_skroutz_filter' ) );
        add_filter( 'woocommerce_order_list_table_prepare_items_query_args', array( __CLASS__, 'handle_hpos_list_table_filter' ) );

        // Order items: the plugin's own bookkeeping meta stays out of sight.
        add_filter( 'woocommerce_hidden_order_itemmeta', array( __CLASS__, 'hide_item_meta' ) );
    }

    /**
     * Internal line meta (Skroutz line id, the Skroutz price with VAT) is not shown under the order items.
     *
     * @param string[] $keys Hidden meta keys.
     * @return string[]
     */
    public static function hide_item_meta( $keys ) {
        return array_merge( (array) $keys, array( '_skroutz_line_item_id', Codihi_Skroutz_Free_Webhook::GROSS_META ) );
    }

    /**
     * Edit-screen URL for an order, correct under both storage modes.
     *
     * get_edit_post_link() returns an empty string when HPOS is enabled, because orders are
     * no longer posts — so the URL has to be built per storage mode.
     */
    public static function get_order_edit_url( $order_id ) {
        $order_id = absint( $order_id );

        if ( function_exists( 'wc_get_container' ) && class_exists( '\Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController' ) ) {
            $controller = wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::class );
            if ( $controller && $controller->custom_orders_table_usage_is_enabled() ) {
                return admin_url( 'admin.php?page=wc-orders&action=edit&id=' . $order_id );
            }
        }

        return admin_url( 'post.php?post=' . $order_id . '&action=edit' );
    }

    public static function enqueue_scripts( $hook ) {
        // Load admin CSS on relevant pages
        global $pagenow, $typenow;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page detection to decide whether to enqueue a stylesheet, no data is processed.
        if ( ( 'edit.php' === $pagenow && 'shop_order' === $typenow ) || ( isset( $_GET['page'] ) && sanitize_text_field( wp_unslash( $_GET['page'] ) ) === 'wc-orders' ) ) {
            wp_enqueue_style( 'codihi-skroutz-admin-css', plugin_dir_url( dirname(__FILE__) ) . 'assets/css/admin.css', array(), filemtime( dirname( dirname( __FILE__ ) ) . '/assets/css/admin.css' ) );
        }
    }

    public static function add_skroutz_meta_box() {
        add_meta_box(
            'codihi_skroutz_free_order_meta',
            'Skroutz Marketplace',
            array( __CLASS__, 'render_skroutz_meta_box' ),
            'shop_order',
            'side',
            'high'
        );
        add_meta_box(
            'codihi_skroutz_free_order_meta',
            'Skroutz Marketplace',
            array( __CLASS__, 'render_skroutz_meta_box' ),
            'woocommerce_page_wc-orders',
            'side',
            'high'
        );
    }

    public static function render_skroutz_meta_box( $post_or_order_object ) {
        $order = ( $post_or_order_object instanceof WP_Post ) ? wc_get_order( $post_or_order_object->ID ) : $post_or_order_object;
        if ( ! $order ) return;

        $is_skroutz = $order->get_meta( '_is_skroutz_order' );
        if ( $is_skroutz !== 'yes' ) {
            echo '<p>' . esc_html__( 'This order did not come from Skroutz.', 'codihi-smart-cart-order-sync-for-skroutz' ) . '</p>';
            return;
        }

        $skroutz_code = $order->get_meta( '_skroutz_order_code' );
        $state        = $order->get_meta( '_skroutz_order_state' );

        $state_colors = self::state_map();
        $state_key = strtolower($state);
        $s_data = isset( $state_colors[$state_key] ) ? $state_colors[$state_key] : array( 'icon' => 'dashicons-info', 'color' => '#777', 'label' => strtoupper($state) );

        /* translators: %s: Skroutz order code */
        echo '<h4>' . wp_kses( sprintf( __( 'Skroutz code: %s', 'codihi-smart-cart-order-sync-for-skroutz' ), '<strong>' . esc_html( $skroutz_code ) . '</strong>' ), array( 'strong' => array() ) ) . '</h4>';
        
        $skroutz_plus = $order->get_meta( '_skroutz_plus' );
        $store_pickup = $order->get_meta( '_skroutz_store_pickup' );
        $express      = $order->get_meta( '_skroutz_express' );
        $fbs          = $order->get_meta( '_skroutz_fbs' );
        $gift_wrap    = $order->get_meta( '_skroutz_gift' );
        
        echo '<div style="margin-top:-10px; margin-bottom: 10px; display:flex; gap:5px; flex-wrap:wrap;">';
        
        if ( $skroutz_plus === 'yes' ) {
            echo '<span style="background: #e3000f; color: #fff; padding: 2px 6px; border-radius: 4px; font-weight: bold; font-size: 11px;">Skroutz Plus</span>';
        }
        if ( $store_pickup === 'yes' ) {
            echo '<span style="background: #607d8b; color: #fff; padding: 2px 6px; border-radius: 4px; font-weight: bold; font-size: 11px;">🏬 ' . esc_html__( 'Store pickup', 'codihi-smart-cart-order-sync-for-skroutz' ) . '</span>';
        }
        if ( $express === 'yes' ) {
            echo '<span style="background: #ffba00; color: #fff; padding: 2px 6px; border-radius: 4px; font-weight: bold; font-size: 11px;">🚀 ' . esc_html__( 'Express delivery', 'codihi-smart-cart-order-sync-for-skroutz' ) . '</span>';
        }
        if ( $fbs === 'yes' ) {
            echo '<span style="background: #00a32a; color: #fff; padding: 2px 6px; border-radius: 4px; font-weight: bold; font-size: 11px;">📦 FBS</span>';
        }
        if ( $gift_wrap === 'yes' ) {
            echo '<span style="background: #e91e63; color: #fff; padding: 2px 6px; border-radius: 4px; font-weight: bold; font-size: 11px;">🎁 ' . esc_html__( 'Gift', 'codihi-smart-cart-order-sync-for-skroutz' ) . '</span>';
        }

        echo '</div>';

        echo '<p style="font-size:14px; margin-bottom: 5px;">' . esc_html__( 'Status:', 'codihi-smart-cart-order-sync-for-skroutz' ) . ' <strong style="color:' . esc_attr($s_data['color']) . ';"><span class="dashicons ' . esc_attr($s_data['icon']) . '" style="margin-top:2px;"></span> ' . esc_html( $s_data['label'] ) . '</strong></p>';

        $invoice_doc = (string) $order->get_meta( '_skroutz_invoice_document' );
        if ( 'yes' === $order->get_meta( '_skroutz_invoice' ) || '' !== $invoice_doc ) {
            $doc_labels = array(
                'receipt'     => __( 'Receipt', 'codihi-smart-cart-order-sync-for-skroutz' ),
                'invoice'     => __( 'Invoice', 'codihi-smart-cart-order-sync-for-skroutz' ),
                'invoice_39a' => __( 'Invoice (VAT exempt, article 39a)', 'codihi-smart-cart-order-sync-for-skroutz' ),
                'invoice_vies' => __( 'Invoice (EU cross-border, VIES)', 'codihi-smart-cart-order-sync-for-skroutz' ),
            );
            $doc_label = isset( $doc_labels[ $invoice_doc ] ) ? $doc_labels[ $invoice_doc ] : ( 'yes' === $order->get_meta( '_skroutz_invoice' ) ? $doc_labels['invoice'] : $doc_labels['receipt'] );
            echo '<p style="font-size:13px; margin: 0 0 5px 0;"><strong>' . esc_html__( 'Document:', 'codihi-smart-cart-order-sync-for-skroutz' ) . '</strong> ' . esc_html( $doc_label ) . '</p>';

            if ( 'invoice' === $order->get_meta( '_billing_document_type' ) && $order->get_meta( '_billing_vat' ) ) {
                echo '<p style="font-size:13px; margin: 0 0 10px 0;">';
                if ( $order->get_billing_company() ) {
                    echo '<strong>' . esc_html__( 'Company:', 'codihi-smart-cart-order-sync-for-skroutz' ) . '</strong> ' . esc_html( $order->get_billing_company() ) . '<br>';
                }
                echo '<strong>' . esc_html__( 'VAT number:', 'codihi-smart-cart-order-sync-for-skroutz' ) . '</strong> ' . esc_html( $order->get_meta( '_billing_vat' ) );
                if ( $order->get_meta( '_billing_tax_office' ) ) {
                    echo '<br><strong>' . esc_html__( 'Tax office:', 'codihi-smart-cart-order-sync-for-skroutz' ) . '</strong> ' . esc_html( $order->get_meta( '_billing_tax_office' ) );
                }
                if ( $order->get_meta( '_billing_activity' ) ) {
                    echo '<br><strong>' . esc_html__( 'Activity:', 'codihi-smart-cart-order-sync-for-skroutz' ) . '</strong> ' . esc_html( $order->get_meta( '_billing_activity' ) );
                }
                echo '</p>';
            }
        }

        $courier   = (string) $order->get_meta( '_skroutz_courier' );
        $voucher   = (string) $order->get_meta( '_skroutz_courier_voucher' );
        $tracking  = (string) $order->get_meta( '_skroutz_tracking_codes' );
        $parcels   = (int) $order->get_meta( '_skroutz_parcels' );
        $dispatch  = (string) $order->get_meta( '_skroutz_dispatch_until' );
        $expires   = (string) $order->get_meta( '_skroutz_expires_at' );
        $pay_slug  = (string) $order->get_meta( '_skroutz_payment_method' );
        $paid      = (string) $order->get_meta( '_skroutz_paid_by_user' );
        $date_fmt  = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );

        if ( $courier || $voucher || $tracking || $parcels || $dispatch || $expires || $pay_slug ) {
            echo '<p style="font-size:13px; margin: 0 0 10px 0; line-height:1.6;">';
            if ( $courier ) {
                echo '<strong>' . esc_html__( 'Courier:', 'codihi-smart-cart-order-sync-for-skroutz' ) . '</strong> ' . esc_html( $courier ) . '<br>';
            }
            if ( $tracking ) {
                echo '<strong>' . esc_html__( 'Tracking:', 'codihi-smart-cart-order-sync-for-skroutz' ) . '</strong> ' . esc_html( $tracking ) . '<br>';
            }
            if ( $parcels ) {
                echo '<strong>' . esc_html__( 'Parcels:', 'codihi-smart-cart-order-sync-for-skroutz' ) . '</strong> ' . esc_html( (string) $parcels ) . '<br>';
            }
            if ( $voucher ) {
                echo '<a href="' . esc_url( $voucher ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Open courier voucher', 'codihi-smart-cart-order-sync-for-skroutz' ) . '</a><br>';
            }
            if ( $dispatch && strtotime( $dispatch ) ) {
                $overdue = strtotime( $dispatch ) < time() && in_array( strtolower( (string) $state ), array( 'new', 'open', 'accepted', 'ready' ), true );
                echo '<strong>' . esc_html__( 'Dispatch until:', 'codihi-smart-cart-order-sync-for-skroutz' ) . '</strong> <span' . ( $overdue ? ' style="color:#d63638; font-weight:600;"' : '' ) . '>' . esc_html( wp_date( $date_fmt, strtotime( $dispatch ) ) ) . '</span><br>';
            }
            if ( $expires && strtotime( $expires ) && in_array( strtolower( (string) $state ), array( 'new', 'open' ), true ) ) {
                echo '<strong>' . esc_html__( 'Accept before:', 'codihi-smart-cart-order-sync-for-skroutz' ) . '</strong> ' . esc_html( wp_date( $date_fmt, strtotime( $expires ) ) ) . '<br>';
            }
            if ( $pay_slug ) {
                $pay_labels = array(
                    'card'             => __( 'Card', 'codihi-smart-cart-order-sync-for-skroutz' ),
                    'cash_on_delivery' => __( 'Cash on delivery', 'codihi-smart-cart-order-sync-for-skroutz' ),
                    'loan'             => __( 'Loan', 'codihi-smart-cart-order-sync-for-skroutz' ),
                    'bank_transfer'    => __( 'Bank transfer', 'codihi-smart-cart-order-sync-for-skroutz' ),
                    'iris'             => 'IRIS',
                    'wallet'           => __( 'Wallet', 'codihi-smart-cart-order-sync-for-skroutz' ),
                    'edenred'          => 'Edenred',
                    'revolut'          => 'Revolut',
                );
                $pay_label = isset( $pay_labels[ $pay_slug ] ) ? $pay_labels[ $pay_slug ] : $pay_slug;
                echo '<strong>' . esc_html__( 'Payment:', 'codihi-smart-cart-order-sync-for-skroutz' ) . '</strong> ' . esc_html( $pay_label );
                if ( 'no' === $paid ) {
                    echo ' <span style="color:#d63638; font-weight:600;">(' . esc_html__( 'not paid yet', 'codihi-smart-cart-order-sync-for-skroutz' ) . ')</span>';
                }
                echo '<br>';
            }
            echo '</p>';
        }

        $collection_point = $order->get_meta( '_skroutz_collection_point_address' );
        if ( $collection_point ) {
            echo '<p style="font-size:13px; margin: 0 0 10px 0;"><span class="dashicons dashicons-location" style="color: #666; margin-right: 4px; vertical-align: middle;"></span><strong>' . esc_html__( 'Pickup point:', 'codihi-smart-cart-order-sync-for-skroutz' ) . '</strong><br><span style="display:inline-block; margin-top:2px;">' . esc_html($collection_point) . '</span></p>';
        }
        
        echo '<p style="font-size:12px; color:#666; margin-top:15px; border-top:1px solid #eee; padding-top:10px;"><em>' . esc_html__( 'In the Free version, the order is managed (accept, reject, vouchers) from the Skroutz Merchants Panel.', 'codihi-smart-cart-order-sync-for-skroutz' ) . '</em></p>';
    }

    /**
     * Icon, colour and translatable label for each Skroutz order state, shared by the order box
     * and the order-list column.
     */
    private static function state_map() {
        $new = _x( 'NEW', 'Skroutz order state', 'codihi-smart-cart-order-sync-for-skroutz' );
        $cancelled = _x( 'CANCELLED', 'Skroutz order state', 'codihi-smart-cart-order-sync-for-skroutz' );
        return array(
            'new'        => array( 'icon' => 'dashicons-cart', 'color' => '#ffba00', 'label' => $new ),
            'placed'     => array( 'icon' => 'dashicons-cart', 'color' => '#ffba00', 'label' => $new ),
            'open'       => array( 'icon' => 'dashicons-cart', 'color' => '#ffba00', 'label' => $new ),
            'accepted'   => array( 'icon' => 'dashicons-yes-alt', 'color' => '#2271b1', 'label' => _x( 'ACCEPTED', 'Skroutz order state', 'codihi-smart-cart-order-sync-for-skroutz' ) ),
            'ready'      => array( 'icon' => 'dashicons-archive', 'color' => '#607d8b', 'label' => _x( 'READY', 'Skroutz order state', 'codihi-smart-cart-order-sync-for-skroutz' ) ),
            'dispatched' => array( 'icon' => 'dashicons-car', 'color' => '#00a32a', 'label' => _x( 'DISPATCHED', 'Skroutz order state', 'codihi-smart-cart-order-sync-for-skroutz' ) ),
            'delivered'  => array( 'icon' => 'dashicons-saved', 'color' => '#017019', 'label' => _x( 'DELIVERED', 'Skroutz order state', 'codihi-smart-cart-order-sync-for-skroutz' ) ),
            'rejected'   => array( 'icon' => 'dashicons-no', 'color' => '#d63638', 'label' => _x( 'REJECTED', 'Skroutz order state', 'codihi-smart-cart-order-sync-for-skroutz' ) ),
            'canceled'   => array( 'icon' => 'dashicons-dismiss', 'color' => '#d63638', 'label' => $cancelled ),
            'cancelled'  => array( 'icon' => 'dashicons-dismiss', 'color' => '#d63638', 'label' => $cancelled ),
            'expired'    => array( 'icon' => 'dashicons-clock', 'color' => '#d63638', 'label' => _x( 'EXPIRED', 'Skroutz order state', 'codihi-smart-cart-order-sync-for-skroutz' ) ),
        );
    }

    public static function add_skroutz_column( $columns ) {
        $columns['codihi_skroutz'] = 'Skroutz';
        return $columns;
    }

    public static function skroutz_sortable_column( $columns ) {
        $columns['codihi_skroutz'] = 'is_skroutz';
        return $columns;
    }

    public static function render_skroutz_column( $column, $order_or_id ) {
        if ( $column === 'codihi_skroutz' ) {
            $order = ( is_numeric( $order_or_id ) ) ? wc_get_order( $order_or_id ) : $order_or_id;
            if ( ! $order ) return;

            if ( $order->get_meta( '_is_skroutz_order' ) === 'yes' ) {
                $state = $order->get_meta( '_skroutz_order_state' );
                $state_colors = self::state_map();
                $state_key = strtolower($state);
                $s_data = isset( $state_colors[$state_key] ) ? $state_colors[$state_key] : array( 'icon' => 'dashicons-cart', 'color' => '#ff6600', 'label' => 'SKROUTZ' );

                /* translators: %s: Skroutz order state, e.g. ACCEPTED */
                echo '<span class="dashicons ' . esc_attr($s_data['icon']) . '" title="' . esc_attr( sprintf( __( 'Skroutz order: %s', 'codihi-smart-cart-order-sync-for-skroutz' ), $s_data['label'] ) ) . '" style="color:' . esc_attr($s_data['color']) . '; font-size: 24px; width: 24px; height: 24px; margin-right:5px;"></span> ';
            }
        }
    }

    public static function add_skroutz_filter() {
        global $typenow;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only order-list filter dropdown (like core's own list-table query vars), no data is written.
        if ( 'shop_order' === $typenow || ( isset( $_GET['page'] ) && sanitize_text_field( wp_unslash( $_GET['page'] ) ) === 'wc-orders' ) ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only order-list filter dropdown (like core's own list-table query vars), no data is written.
            $current_filter = isset( $_GET['codihi_skroutz_free_filter'] ) ? sanitize_text_field( wp_unslash( $_GET['codihi_skroutz_free_filter'] ) ) : '';
            echo '<select name="codihi_skroutz_free_filter">';
            echo '<option value="">' . esc_html__( 'All orders', 'codihi-smart-cart-order-sync-for-skroutz' ) . '</option>';
            echo '<option value="yes" ' . selected( 'yes', $current_filter, false ) . '>' . esc_html__( 'Skroutz orders only', 'codihi-smart-cart-order-sync-for-skroutz' ) . '</option>';
            echo '</select>';
        }
    }

    /**
     * Posts storage orders list: "Only Skroutz" and sorting by the Skroutz column. Only the list's own
     * query: other queries on the page (widgets, other plugins) stay untouched.
     */
    public static function handle_skroutz_filter( $query ) {
        global $pagenow, $typenow;
        if ( ! is_admin() || ! $query->is_main_query() || 'edit.php' !== $pagenow || 'shop_order' !== $typenow ) {
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only order-list filter (like core's own list-table query vars), no data is written.
        if ( isset( $_GET['codihi_skroutz_free_filter'] ) && sanitize_text_field( wp_unslash( $_GET['codihi_skroutz_free_filter'] ) ) === 'yes' ) {
            $meta_query = $query->get( 'meta_query' );
            if ( ! is_array( $meta_query ) ) {
                $meta_query = array();
            }
            $meta_query[] = array(
                'key'   => '_is_skroutz_order',
                'value' => 'yes',
            );
            $query->set( 'meta_query', $meta_query ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- the orders list filter needs it.
        }

        // Sort by the Skroutz meta with a LEFT JOIN (sort_by_skroutz_clauses()): meta_key/orderby meta_value
        // would drop every order without the meta, so the list showed only Skroutz orders.
        if ( $query->get( 'orderby' ) === 'is_skroutz' ) {
            $query->set( 'orderby', 'date' );
            $query->set( 'codihi_skroutz_free_sort', 'ASC' === strtoupper( (string) $query->get( 'order' ) ) ? 'ASC' : 'DESC' );
            add_filter( 'posts_clauses', array( __CLASS__, 'sort_by_skroutz_clauses' ), 10, 2 );
        }
    }

    public static function sort_by_skroutz_clauses( $clauses, $query ) {
        global $wpdb;
        $order = $query->get( 'codihi_skroutz_free_sort' );
        if ( ! in_array( $order, array( 'ASC', 'DESC' ), true ) ) {
            return $clauses;
        }
        $clauses['join']   .= $wpdb->prepare( " LEFT JOIN {$wpdb->postmeta} AS codihi_skroutz_free_sort ON ( codihi_skroutz_free_sort.post_id = {$wpdb->posts}.ID AND codihi_skroutz_free_sort.meta_key = %s )", '_is_skroutz_order' );
        $clauses['orderby'] = "codihi_skroutz_free_sort.meta_value {$order}, {$wpdb->posts}.post_date DESC";
        return $clauses;
    }

    /**
     * HPOS orders screen: "Only Skroutz" (pre_get_posts above only runs for the posts storage).
     */
    public static function handle_hpos_list_table_filter( $args ) {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only order-list filter (like core's own list-table query vars), no data is written.
        if ( is_array( $args ) && isset( $_GET['codihi_skroutz_free_filter'] ) && 'yes' === sanitize_text_field( wp_unslash( $_GET['codihi_skroutz_free_filter'] ) ) ) {
            if ( ! isset( $args['meta_query'] ) || ! is_array( $args['meta_query'] ) ) {
                $args['meta_query'] = array(); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- the orders list filter needs it.
            }
            $args['meta_query'][] = array(
                'key'   => '_is_skroutz_order',
                'value' => 'yes',
            );
        }
        return $args;
    }
}
