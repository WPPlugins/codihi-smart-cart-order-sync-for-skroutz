<?php
/**
 * Webhook handler for Codihi Smart Cart Order Sync for Skroutz
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Codihi_Skroutz_Free_Webhook {

    /** Seconds after which an abandoned per-order import lock is considered stale. */
    const LOCK_TTL = 120;

    /** Order-line meta of the lines this plugin adds: 'yes' until split_skroutz_gross_lines() ran, then the Skroutz amount (VAT included). */
    const GROSS_META = '_skroutz_price_incl_tax';

    public static function init() {
        add_action( 'rest_api_init', array( __CLASS__, 'register_webhook_route' ) );
        // Skroutz commission / fee lines never carry VAT (keep_skroutz_fee_untaxed()). Positive fees go
        // through the parent hook, negative ones through the fee hook.
        add_action( 'woocommerce_order_item_after_calculate_taxes', array( __CLASS__, 'keep_skroutz_fee_untaxed' ) );
        add_action( 'woocommerce_order_item_fee_after_calculate_taxes', array( __CLASS__, 'keep_skroutz_fee_untaxed' ) );
        // Customer emails never go to the placeholder billing address (drop_placeholder_recipient()).
        add_action( 'woocommerce_email', array( __CLASS__, 'register_email_filters' ) );
    }

    /**
     * Hooks every customer email of WooCommerce (on-hold, processing, completed, cancelled, refunded, note,
     * invoice, and any added by other plugins) to drop_placeholder_recipient(). Store emails are not touched.
     *
     * @param WC_Emails $mailer WooCommerce mailer, with its emails already loaded.
     */
    public static function register_email_filters( $mailer ) {
        foreach ( (array) $mailer->emails as $email ) {
            if ( is_object( $email ) && ! empty( $email->id ) && method_exists( $email, 'is_customer_email' ) && $email->is_customer_email() ) {
                add_filter( 'woocommerce_email_recipient_' . $email->id, array( __CLASS__, 'drop_placeholder_recipient' ), 99 );
            }
        }
    }

    /**
     * Skroutz gives no customer email, so every order gets the made-up "skroutz_<code>@skroutz.gr".
     * WooCommerce sent every customer email there: the mail bounced back to the shop's server and the order
     * details went to a domain that is not the customer's. Those addresses are now removed (no recipient
     * left = WooCommerce sends nothing).
     *
     * @param string $recipient Comma separated recipients.
     * @return string
     */
    public static function drop_placeholder_recipient( $recipient ) {
        if ( ! is_string( $recipient ) || false === stripos( $recipient, '@skroutz.gr' ) ) {
            return $recipient;
        }
        $kept = array_filter(
            array_map( 'trim', explode( ',', $recipient ) ),
            function ( $address ) {
                return ! preg_match( '/^skroutz_[^@]*@skroutz\.gr$/i', $address );
            }
        );
        return implode( ', ', $kept );
    }

    /**
     * The "Skroutz Commission" / "Other Skroutz Fees" lines are not part of what the customer pays and
     * carry no VAT: WooCommerce would otherwise lower the order's VAT by them (it treats a negative fee
     * like a discount). Kept untaxed on every calculation, also after "Recalculate" in wp-admin.
     *
     * @param WC_Order_Item $item Order line whose taxes WooCommerce just calculated.
     */
    public static function keep_skroutz_fee_untaxed( $item ) {
        if ( $item instanceof WC_Order_Item_Fee && 'yes' === $item->get_meta( self::GROSS_META ) ) {
            $item->set_taxes( false );
        }
    }

    public static function register_webhook_route() {
        register_rest_route( 'codihi-skroutz/v1', '/webhook', array(
            'methods'             => 'POST',
            'callback'            => array( __CLASS__, 'handle_webhook' ),
            'permission_callback' => array( __CLASS__, 'check_webhook_security' )
        ) );
    }

    public static function check_webhook_security( WP_REST_Request $request ) {
        $secret = get_option( 'codihi_skroutz_free_webhook_secret' );
        if ( empty( $secret ) ) {
            // Fail closed: with no secret configured, there is no way to verify the caller is
            // really Skroutz, so refuse the request instead of accepting unauthenticated payloads.
            return new WP_Error( 'unauthorized', __( 'Webhook secret is not configured. Please set it in the plugin settings before enabling the webhook.', 'codihi-smart-cart-order-sync-for-skroutz' ), array( 'status' => 401 ) );
        }

        $provided_token = $request->get_param( 'token' );
        if ( ! $provided_token || ! hash_equals( $secret, (string) $provided_token ) ) {
            return new WP_Error( 'unauthorized', __( 'Invalid or missing webhook token.', 'codihi-smart-cart-order-sync-for-skroutz' ), array( 'status' => 401 ) );
        }

        return true;
    }

    /**
     * Webhook entry point. Serialises deliveries per Skroutz order code, then hands over to process_webhook().
     *
     * Skroutz retries any delivery that does not get a 200 (up to 4 times within 20 minutes) and the
     * merchant can re-send an order by hand, so two requests for the same order can overlap. Without a
     * lock both would find "no order yet" and create two WooCommerce orders (and take the stock twice).
     * The second request now gets a non-200 answer and Skroutz simply retries it a little later.
     */
    public static function handle_webhook( WP_REST_Request $request ) {
        $body = $request->get_json_params();
        if ( empty( $body ) ) {
            $body = $request->get_params();
        }

        $lock_code = '';
        if ( is_array( $body ) && ! empty( $body['order']['code'] ) && is_scalar( $body['order']['code'] ) ) {
            $lock_code = sanitize_text_field( (string) $body['order']['code'] );
        }

        // No usable order code: process_webhook() answers with the usual "invalid payload" error.
        if ( '' === $lock_code ) {
            return self::process_webhook( $request );
        }

        if ( ! self::acquire_order_lock( $lock_code ) ) {
            Codihi_Skroutz_Free_Logger::log( "Webhook for order {$lock_code} postponed: another delivery for the same order is still being processed.", 'warning' );
            return new WP_Error( 'order_busy', __( 'This order is being processed right now. Please retry shortly.', 'codihi-smart-cart-order-sync-for-skroutz' ), array( 'status' => 409 ) );
        }

        try {
            return self::process_webhook( $request );
        } finally {
            self::release_order_lock( $lock_code );
        }
    }

    private static function order_lock_key( $code ) {
        return 'codihi_skroutz_free_lock_' . md5( $code );
    }

    /**
     * Atomic per-order lock. A plain INSERT IGNORE on the options table is used on purpose: the unique
     * option_name makes exactly one caller win, whereas add_option() overwrites an existing row when the
     * value differs. The row is never read through get_option(), so object caching cannot hide it.
     *
     * Fails open: if the database refuses the insert for any other reason, the webhook is processed
     * without a lock rather than being rejected for good.
     *
     * @param string $code Skroutz order code.
     * @return bool True when this request now holds the lock.
     */
    private static function acquire_order_lock( $code ) {
        global $wpdb;

        $key = self::order_lock_key( $code );
        $now = time();

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        for ( $attempt = 0; $attempt < 2; $attempt++ ) {
            $inserted = $wpdb->query( $wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
                $key,
                (string) $now
            ) );

            if ( false === $inserted ) {
                Codihi_Skroutz_Free_Logger::log( 'Order lock could not be written (' . $wpdb->last_error . '); continuing without a lock.', 'warning' );
                return true;
            }
            if ( 1 === (int) $inserted ) {
                return true;
            }

            $held = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key ) );
            if ( '' !== $held && (int) $held > $now - self::LOCK_TTL ) {
                return false;
            }

            // Stale (a request that died without releasing): remove exactly that row and try once more.
            $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $key, $held ) );
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        return false;
    }

    private static function release_order_lock( $code ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->delete( $wpdb->options, array( 'option_name' => self::order_lock_key( $code ) ) );
    }

    private static function process_webhook( WP_REST_Request $request ) {
        $body = $request->get_json_params();
        if ( empty( $body ) ) {
            $body = $request->get_params();
        }
        
        Codihi_Skroutz_Free_Logger::log( 'Received Webhook: ' . wp_json_encode( $body ) );

        if ( empty( $body['order'] ) || empty( $body['order']['code'] ) ) {
            return new WP_Error( 'invalid_payload', __( 'Invalid payload received.', 'codihi-smart-cart-order-sync-for-skroutz' ), array( 'status' => 400 ) );
        }

        $order_data = $body['order'];
        $skroutz_code = sanitize_text_field( $order_data['code'] );
        $state = self::normalize_state( $order_data['state'] ?? '', $order_data );

        $is_new = false;
        // Check if order already exists
        $existing_orders = wc_get_orders( array(
            'meta_key'   => '_skroutz_order_code',
            'meta_value' => $skroutz_code,
            'limit'      => 1
        ) );

        if ( ! empty( $existing_orders ) ) {
            $wc_order = $existing_orders[0];
            Codihi_Skroutz_Free_Logger::log( "Order {$skroutz_code} already exists. Updating meta..." );
        } else {
            $is_new = true;
        }

        // Out-of-order guard: Skroutz can deliver a retried (older) event after a newer one. Applying it
        // would roll the order back, and because stock follows the Skroutz state it could even take the
        // stock of a cancelled order a second time. Answer 200 so Skroutz stops retrying it.
        $incoming_ts = ( ! empty( $body['event_time'] ) && is_scalar( $body['event_time'] ) ) ? (int) strtotime( (string) $body['event_time'] ) : 0;
        if ( ! $is_new && $incoming_ts > 0 ) {
            $last_event_ts = (int) $wc_order->get_meta( '_skroutz_last_event_ts' );
            if ( $last_event_ts > 0 && $incoming_ts < $last_event_ts ) {
                Codihi_Skroutz_Free_Logger::log( "Ignored outdated webhook for order {$skroutz_code}: event_time is older than the last applied event.", 'warning' );
                return rest_ensure_response( array( 'success' => true, 'order_id' => $wc_order->get_id(), 'ignored' => 'outdated_event' ) );
            }
        }

        // Fetch full order details from API since webhook payload might be stripped down
        $api_response = Codihi_Skroutz_Free_Api::get_order( $skroutz_code );
        if ( Codihi_Skroutz_Free_Api::ok( $api_response ) && ! empty( $api_response['data']['order'] ) ) {
            $order_data = $api_response['data']['order'];
            Codihi_Skroutz_Free_Logger::log( "Fetched full order data for {$skroutz_code} from API." );
            // 1.1.20: the full data carries the pickup window that the webhook payload may lack.
            if ( 'new' === $state ) {
                $state = self::normalize_state( $order_data['state'] ?? 'open', $order_data );
            }
        } else {
            if ( empty( $order_data['line_items'] ) ) {
                Codihi_Skroutz_Free_Logger::log( "Failed to fetch full order details for {$skroutz_code} from API and webhook payload is missing line items.", 'error' );
                return new WP_Error( 'missing_data', __( 'Missing order details and API fetch failed.', 'codihi-smart-cart-order-sync-for-skroutz' ), array( 'status' => 400 ) );
            }
        }

        if ( $is_new ) {
            // Create new WooCommerce Order
            $wc_order = wc_create_order();
            if ( is_wp_error( $wc_order ) ) {
                Codihi_Skroutz_Free_Logger::log( 'Failed to create WooCommerce order.', 'error' );
                return new WP_Error( 'order_creation_failed', __( 'Failed to create order', 'codihi-smart-cart-order-sync-for-skroutz' ), array( 'status' => 500 ) );
            }

            // Fix: Use Skroutz created_at time instead of WP current time
            if ( ! empty( $order_data['created_at'] ) ) {
                $wc_order->set_date_created( strtotime( $order_data['created_at'] ) );
            } elseif ( ! empty( $body['event_time'] ) ) {
                $wc_order->set_date_created( strtotime( $body['event_time'] ) );
            }
        }

        // Save Skroutz Meta
        $wc_order->update_meta_data( '_skroutz_order_code', $skroutz_code );
        $wc_order->update_meta_data( '_skroutz_order_state', $state );
        $wc_order->update_meta_data( '_skroutz_order_token', $order_data['token'] ?? '' );
        if ( $incoming_ts > (int) $wc_order->get_meta( '_skroutz_last_event_ts' ) ) {
            $wc_order->update_meta_data( '_skroutz_last_event_ts', $incoming_ts );
        }

        // Extract commissions and fees
        $commission = isset($order_data['commission']) ? floatval($order_data['commission']) : 0.0;
        $fees_total = 0.0;
        if ( ! empty($order_data['fees']) && is_array($order_data['fees']) ) {
            foreach ( $order_data['fees'] as $fee_name => $fee_val ) {
                $fees_total += floatval($fee_val);
            }
        }
        $wc_order->update_meta_data( '_skroutz_commission', $commission );
        $wc_order->update_meta_data( '_skroutz_fees_total', $fees_total );

        // Determine event time if available
        $event_time = ! empty( $body['event_time'] ) ? gmdate( 'Y-m-d H:i:s', strtotime( $body['event_time'] ) ) : current_time('mysql');

        // Infer acceptance from pickup_window for Skroutz Last Mile where state might still be 'open'
        if ( ! empty( $order_data['accept_options'] ) && ! empty( $order_data['accept_options']['pickup_window'] ) ) {
            if ( ! $wc_order->get_meta('_skroutz_time_accepted') ) {
                $wc_order->update_meta_data( '_skroutz_time_accepted', $event_time );
            }
        }

        if ( $state === 'accepted' && ! $wc_order->get_meta('_skroutz_time_accepted') ) {
            $wc_order->update_meta_data( '_skroutz_time_accepted', $event_time );
        } elseif ( $state === 'ready' && ! $wc_order->get_meta('_skroutz_time_ready') ) {
            $wc_order->update_meta_data( '_skroutz_time_ready', $event_time );
        }

        if ( ! empty( $order_data['uploaded_invoice_file'] ) ) {
            $wc_order->update_meta_data( '_skroutz_uploaded_invoice_file', esc_url_raw( $order_data['uploaded_invoice_file'] ) );
            if ( ! $wc_order->get_meta('_skroutz_time_invoice_uploaded') ) {
                // Extract timestamp from URL: e.g. 20260713175837_8f17705a.jpeg
                if ( preg_match( '/\/(\d{14})_/', $order_data['uploaded_invoice_file'], $matches ) ) {
                    $dt = DateTime::createFromFormat('YmdHis', $matches[1]);
                    if ( $dt ) {
                        $wc_order->update_meta_data( '_skroutz_time_invoice_uploaded', $dt->format('Y-m-d H:i:s') );
                    } else {
                        $wc_order->update_meta_data( '_skroutz_time_invoice_uploaded', $event_time );
                    }
                } else {
                    $wc_order->update_meta_data( '_skroutz_time_invoice_uploaded', $event_time );
                }
            }
        }
        
        $wc_order->update_meta_data( '_is_skroutz_order', 'yes' );
        
        if ( ! empty( $order_data['store_pickup'] ) && $order_data['store_pickup'] === true ) {
            $wc_order->update_meta_data( '_skroutz_store_pickup', 'yes' );
        }
        if ( ( ! empty( $order_data['express'] ) || ! empty( $order_data['express_delivery'] ) ) ) {
            $wc_order->update_meta_data( '_skroutz_express', 'yes' );
        }
        if ( ! empty( $order_data['fulfilled_by_skroutz'] ) && $order_data['fulfilled_by_skroutz'] === true ) {
            $wc_order->update_meta_data( '_skroutz_fbs', 'yes' );
        }
        if ( ! empty( $order_data['gift_wrap'] ) || ! empty( $order_data['is_gift'] ) ) {
            $wc_order->update_meta_data( '_skroutz_gift', 'yes' );
        }
        
        if ( ! empty( $order_data['accept_options'] ) && ! empty( $order_data['accept_options']['pickup_window'] ) ) {
            $wc_order->update_meta_data( '_skroutz_pickup_window', wp_json_encode( $order_data['accept_options']['pickup_window'] ) );
        }
        if ( ! empty( $order_data['locker'] ) || ( isset($order_data['shipping_address']['is_locker']) && $order_data['shipping_address']['is_locker'] ) ) {
            $wc_order->update_meta_data( '_skroutz_locker', 'yes' );
        }

        if ( ! empty( $order_data['customer'] ) && ! empty( $order_data['customer']['skroutz_plus_user'] ) ) {
            $wc_order->update_meta_data( '_skroutz_plus', 'yes' );
        }
        if ( ! empty( $order_data['customer'] ) && ! empty( $order_data['customer']['address'] ) && ! empty( $order_data['customer']['address']['collection_point_address'] ) ) {
            $wc_order->update_meta_data( '_skroutz_collection_point_address', sanitize_text_field( $order_data['customer']['address']['collection_point_address'] ) );
        } elseif ( ! empty( $order_data['shipping_address'] ) && ! empty( $order_data['shipping_address']['collection_point_address'] ) ) {
            $wc_order->update_meta_data( '_skroutz_collection_point_address', sanitize_text_field( $order_data['shipping_address']['collection_point_address'] ) );
        }
        
        if ( isset( $order_data['invoice'] ) ) {
            $wc_order->update_meta_data( '_skroutz_invoice', $order_data['invoice'] ? 'yes' : 'no' );
        }
        if ( ! empty( $order_data['invoice_document'] ) ) {
            $wc_order->update_meta_data( '_skroutz_invoice_document', sanitize_text_field( $order_data['invoice_document'] ) );
        }

        // Map Billing/Shipping Address (Only for new orders to avoid overriding manual edits)
        if ( $is_new ) {
        if ( ! empty( $order_data['customer'] ) ) {
            $customer = $order_data['customer'];
            $addr = $customer['address'] ?? array();
            
            $first_name = sanitize_text_field( $customer['first_name'] ?? '' );
            $last_name  = sanitize_text_field( $customer['last_name'] ?? '' );
            $region     = sanitize_text_field( $addr['region'] ?? $addr['district'] ?? '' );
            $street     = sanitize_text_field( $addr['street_name'] ?? '' ) . ' ' . sanitize_text_field( $addr['street_number'] ?? '' );
            $city       = sanitize_text_field( $addr['city'] ?? '' );
            $postcode   = sanitize_text_field( $addr['zip'] ?? '' );
            $phone      = sanitize_text_field( $customer['phone'] ?? $addr['phone'] ?? '' );
            
            if ( $region ) {
                $wc_order->update_meta_data( '_skroutz_region', $region );
                /* translators: %s: Region name */
                $wc_order->add_order_note( sprintf( __( 'Region (from Skroutz): %s', 'codihi-smart-cart-order-sync-for-skroutz' ), $region ) );
            }

            $floor = sanitize_text_field( $addr['floor'] ?? '' );
            $comments = sanitize_text_field( $addr['comments'] ?? '' );

            $address_data = array(
                'first_name' => $first_name,
                'last_name'  => $last_name,
                'address_1'  => trim($street),
                'address_2'  => $floor,
                'city'       => $city,
                'postcode'   => $postcode,
                'country'    => self::resolve_country( $addr ),
                'state'      => $region,
                'phone'      => $phone,
                'email'      => 'skroutz_' . $skroutz_code . '@skroutz.gr'
            );

            if ( $comments ) {
                /* translators: %s: Customer comments */
                $wc_order->add_order_note( sprintf( __( 'Customer Comments (Skroutz): %s', 'codihi-smart-cart-order-sync-for-skroutz' ), $comments ) );
            }

            $wc_order->set_address( $address_data, 'billing' );
            $wc_order->set_address( $address_data, 'shipping' );

        } elseif ( ! empty( $order_data['shipping_address'] ) ) {
            $addr = $order_data['shipping_address'];
            
            $name_parts = explode( ' ', sanitize_text_field( $addr['name'] ), 2 );
            $first_name = $name_parts[0] ?? '';
            $last_name  = $name_parts[1] ?? '';
            
            $region = sanitize_text_field( $addr['region'] ?? $addr['district'] ?? '' );
            if ( $region ) {
                $wc_order->update_meta_data( '_skroutz_region', $region );
                // Add order note for region
                /* translators: %s: Region name */
                $wc_order->add_order_note( sprintf( __( 'Region (from Skroutz): %s', 'codihi-smart-cart-order-sync-for-skroutz' ), $region ) );
            }

            $floor = sanitize_text_field( $addr['floor'] ?? '' );
            $comments = sanitize_text_field( $addr['comments'] ?? '' );

            $address_data = array(
                'first_name' => $first_name,
                'last_name'  => $last_name,
                'address_1'  => sanitize_text_field( $addr['address'] ),
                'address_2'  => $floor,
                'city'       => sanitize_text_field( $addr['city'] ),
                'postcode'   => sanitize_text_field( $addr['zip'] ),
                'country'    => self::resolve_country( $addr ),
                'state'      => $region, // Attempt to map to WC state
                'phone'      => sanitize_text_field( $addr['phone'] ),
                'email'      => 'skroutz_' . $skroutz_code . '@skroutz.gr' // Placeholder
            );

            if ( $comments ) {
                /* translators: %s: Customer comments */
                $wc_order->add_order_note( sprintf( __( 'Customer Comments (Skroutz): %s', 'codihi-smart-cart-order-sync-for-skroutz' ), $comments ) );
            }

            $wc_order->set_address( $address_data, 'billing' );
            $wc_order->set_address( $address_data, 'shipping' );
        }

        // Add Line Items
        if ( ! empty( $order_data['line_items'] ) ) {
            foreach ( $order_data['line_items'] as $item ) {
                $sku_or_id = sanitize_text_field( $item['shop_uid'] );
                $qty = (int) $item['quantity'];
                $price = isset($item['unit_price']) ? (float) $item['unit_price'] : (float) ($item['price'] ?? 0);

                $product_id = Codihi_Skroutz_Free_Api::resolve_product( $item );

                if ( $product_id ) {
                    $product = wc_get_product( $product_id );
                    $item_id = $wc_order->add_product( $product, $qty );
                    if ( $item_id ) {
                        // The order's own line (false), not a fresh copy from the database: changes to a copy
                        // never reach the order's totals and VAT (the Skroutz price was lost, VAT added on top).
                        $wc_item = $wc_order->get_item( $item_id, false );
                        $wc_item->set_subtotal( $price * $qty );
                        $wc_item->set_total( $price * $qty );
                        $wc_item->update_meta_data( '_skroutz_line_item_id', sanitize_text_field( $item['id'] ) );
                        $wc_item->update_meta_data( self::GROSS_META, 'yes' );
                        $wc_item->save();
                    }
                } else {
                    Codihi_Skroutz_Free_Logger::log( "Product not found for shop_uid: {$sku_or_id}", 'error' );
                    // Add as a fee or custom line item so it doesn't break
                    $item_obj = new WC_Order_Item_Product();
                    /* translators: %s: Product SKU or ID */
                    $item_obj->set_name( sprintf( __( 'Unknown Product (SKU: %s)', 'codihi-smart-cart-order-sync-for-skroutz' ), $sku_or_id ) );
                    $item_obj->set_quantity( $qty );
                    $item_obj->set_subtotal( $price * $qty );
                    $item_obj->set_total( $price * $qty );
                    $item_obj->update_meta_data( '_skroutz_line_item_id', sanitize_text_field( $item['id'] ) );
                    $item_obj->update_meta_data( self::GROSS_META, 'yes' );
                    $wc_order->add_item( $item_obj );
                }
            }
        }

        if ( $commission > 0 ) {
            $fee = new WC_Order_Item_Fee();
            $fee->set_name( __( 'Skroutz Commission', 'codihi-smart-cart-order-sync-for-skroutz' ) );
            $fee->set_amount( -$commission );
            $fee->set_total( -$commission );
            $fee->update_meta_data( self::GROSS_META, 'yes' );
            $wc_order->add_item( $fee );
        }

            if ( $fees_total > 0 ) {
                $fee = new WC_Order_Item_Fee();
                $fee->set_name( __( 'Other Skroutz Fees', 'codihi-smart-cart-order-sync-for-skroutz' ) );
                $fee->set_amount( -$fees_total );
                $fee->set_total( -$fees_total );
                $fee->update_meta_data( self::GROSS_META, 'yes' );
                $wc_order->add_item( $fee );
            }
        } // End of $is_new block

        self::apply_invoice_details( $wc_order, $order_data, $is_new );
        self::apply_shipment_details( $wc_order, $order_data, $is_new );

        $wc_order->calculate_totals();
        if ( $is_new ) {
            self::split_skroutz_gross_lines( $wc_order );
        }
        self::apply_mapped_status( $wc_order, $state, $is_new );
        $wc_order->save();

        if ( $is_new ) {
            Codihi_Skroutz_Free_Logger::log( "Created WooCommerce Order ID: " . $wc_order->get_id() . " for Skroutz Code: {$skroutz_code}" );

            // Send Email Notification if enabled
            if ( get_option( 'codihi_skroutz_free_email_notify' ) ) {
                $admin_email = get_option( 'codihi_skroutz_free_notify_email_address' );
                if ( empty( $admin_email ) || ! is_email( $admin_email ) ) {
                    $admin_email = get_option('admin_email');
                }
                /* translators: %s: Skroutz order code */
                $subject = sprintf( __( 'New Skroutz Order: %s', 'codihi-smart-cart-order-sync-for-skroutz' ), $skroutz_code );
                // Single source of truth for the HPOS-aware edit URL (see Codihi_Skroutz_Free_Admin).
                $order_edit_url = Codihi_Skroutz_Free_Admin::get_order_edit_url( $wc_order->get_id() );
                /* translators: 1: Skroutz order code, 2: Order edit URL */
                $message = sprintf( __( "Hello,\n\nA new order was just imported from Skroutz (Code: %1\$s) to your store!\n\nYou can view it directly here:\n%2\$s", 'codihi-smart-cart-order-sync-for-skroutz' ), $skroutz_code, $order_edit_url );
                wp_mail( $admin_email, $subject, $message );
                Codihi_Skroutz_Free_Logger::log( "Email notification sent to {$admin_email} for order {$skroutz_code}." );
            }
        } else {
            Codihi_Skroutz_Free_Logger::log( "Updated WooCommerce Order ID: " . $wc_order->get_id() . " for Skroutz Code: {$skroutz_code}" );
        }

        return rest_ensure_response( array( 'success' => true, 'order_id' => $wc_order->get_id() ) );
    }

    /**
     * Saves the invoice request Skroutz sends with an order (invoice, invoice_details, invoice_document).
     *
     * The tax data is stored under the same order meta keys the Codihi Checkout Invoice and Codihi myDATA
     * plugins use (_billing_document_type, _billing_vat, _billing_tax_office, _billing_activity), so an
     * order imported from Skroutz can be invoiced and sent to myDATA like any other B2B order. Existing
     * values are never overwritten. For a NEW order the billing company and the billing address are taken
     * from the invoice details as well (the shipping address stays the customer's delivery address).
     *
     * @param WC_Order $wc_order   Order being imported or refreshed.
     * @param array    $order_data Skroutz order data.
     * @param bool     $is_new     True when the order was just created.
     */
    public static function apply_invoice_details( $wc_order, $order_data, $is_new = false ) {
        $doc     = ( isset( $order_data['invoice_document'] ) && is_scalar( $order_data['invoice_document'] ) ) ? sanitize_key( (string) $order_data['invoice_document'] ) : '';
        $details = ( ! empty( $order_data['invoice_details'] ) && is_array( $order_data['invoice_details'] ) ) ? $order_data['invoice_details'] : array();

        $invoice_requested = ! empty( $order_data['invoice'] ) || ! empty( $details ) || in_array( $doc, array( 'invoice', 'invoice_39a', 'invoice_vies' ), true );
        if ( ! $invoice_requested && '' === $doc ) {
            return;
        }

        $set_if_empty = function ( $key, $value ) use ( $wc_order ) {
            if ( '' !== (string) $value && '' === (string) $wc_order->get_meta( $key ) ) {
                $wc_order->update_meta_data( $key, $value );
            }
        };
        $text = function ( $source, $key ) {
            return ( isset( $source[ $key ] ) && is_scalar( $source[ $key ] ) ) ? sanitize_text_field( (string) $source[ $key ] ) : '';
        };

        $set_if_empty( '_billing_document_type', $invoice_requested ? 'invoice' : 'receipt' );
        if ( ! $invoice_requested ) {
            return;
        }

        $company = $text( $details, 'company' );
        $vat     = preg_replace( '/\s+/', '', $text( $details, 'vat_number' ) );
        $doy     = $text( $details, 'doy' );

        $set_if_empty( '_billing_vat', $vat );
        $set_if_empty( '_billing_tax_office', $doy );
        $set_if_empty( '_billing_activity', $text( $details, 'profession' ) );

        $vat_exclusion = ! empty( $details['vat_exclusion_requested'] );
        if ( $vat_exclusion ) {
            $wc_order->update_meta_data( '_skroutz_vat_exclusion', 'yes' );
            $method = $text( $details, 'vat_exclusion_verification_method' );
            if ( '' !== $method ) {
                $wc_order->update_meta_data( '_skroutz_vat_exclusion_method', $method );
            }
        }

        if ( ! $is_new ) {
            return;
        }

        if ( '' !== $company ) {
            $wc_order->set_billing_company( $company );
        }

        $addr   = ( isset( $details['address'] ) && is_array( $details['address'] ) ) ? $details['address'] : array();
        $street = trim( $text( $addr, 'street_name' ) . ' ' . $text( $addr, 'street_number' ) );
        if ( '' !== $street ) {
            $wc_order->set_billing_address_1( $street );
            $wc_order->set_billing_address_2( '' );
            $wc_order->set_billing_city( $text( $addr, 'city' ) );
            $wc_order->set_billing_postcode( $text( $addr, 'zip' ) );
            $wc_order->set_billing_state( $text( $addr, 'region' ) );
        }

        $wc_order->add_order_note( sprintf(
            /* translators: 1: Skroutz document type, 2: company name, 3: VAT number, 4: tax office */
            __( 'Skroutz invoice request (%1$s): company %2$s, VAT number %3$s, tax office %4$s.', 'codihi-smart-cart-order-sync-for-skroutz' ),
            $doc,
            $company,
            $vat,
            $doy
        ) );
        if ( $vat_exclusion ) {
            $wc_order->add_order_note( __( 'VAT exclusion was requested for this order.', 'codihi-smart-cart-order-sync-for-skroutz' ) );
        }
        if ( 'invoice_vies' === $doc ) {
            $wc_order->add_order_note( __( 'This is an EU cross-border B2B order (VIES). Skroutz does not send a billing country, so the delivery country was used (Greece if none was sent). Please check it before issuing the invoice.', 'codihi-smart-cart-order-sync-for-skroutz' ) );
        }
    }

    /**
     * Saves what Skroutz tells us about the shipment and the payment, and adds the shipping cost.
     *
     * Courier, voucher link, tracking codes, parcels, the dispatch / expiry deadlines and the payment
     * method are stored on every webhook (Skroutz is the source of truth and they change over time).
     * The "Skroutz Marketplace" box on the order shows them.
     *
     * `shipping_cost` is only sent for orders the merchant ships (FBM). On a NEW order it is added as a
     * shipping line, so the order total is what the customer paid for the goods and delivery minus the
     * Skroutz commission and fees. When a shipping line already exists (Pro "Order Defaults" adds an
     * informational one) that line receives the amount instead of a second line being added.
     *
     * @param WC_Order $wc_order   Order being imported or refreshed.
     * @param array    $order_data Skroutz order data.
     * @param bool     $is_new     True when the order was just created.
     */
    public static function apply_shipment_details( $wc_order, $order_data, $is_new = false ) {
        $text = function ( $key ) use ( $order_data ) {
            return ( isset( $order_data[ $key ] ) && is_scalar( $order_data[ $key ] ) ) ? sanitize_text_field( (string) $order_data[ $key ] ) : '';
        };

        $values = array(
            '_skroutz_courier'        => $text( 'courier' ),
            '_skroutz_expires_at'     => $text( 'expires_at' ),
            '_skroutz_dispatch_until' => $text( 'dispatch_until' ),
            '_skroutz_payment_method' => sanitize_key( $text( 'payment_method' ) ),
            '_skroutz_courier_voucher' => ( isset( $order_data['courier_voucher'] ) && is_scalar( $order_data['courier_voucher'] ) ) ? esc_url_raw( (string) $order_data['courier_voucher'] ) : '',
        );

        if ( ! empty( $order_data['courier_tracking_codes'] ) && is_array( $order_data['courier_tracking_codes'] ) ) {
            $codes = array();
            foreach ( $order_data['courier_tracking_codes'] as $code ) {
                if ( is_scalar( $code ) && '' !== trim( (string) $code ) ) {
                    $codes[] = sanitize_text_field( (string) $code );
                }
            }
            $values['_skroutz_tracking_codes'] = implode( ', ', $codes );
        }

        if ( isset( $order_data['number_of_parcels'] ) && is_numeric( $order_data['number_of_parcels'] ) && (int) $order_data['number_of_parcels'] > 0 ) {
            $values['_skroutz_parcels'] = (int) $order_data['number_of_parcels'];
        }

        if ( isset( $order_data['paid_by_user'] ) ) {
            $values['_skroutz_paid_by_user'] = $order_data['paid_by_user'] ? 'yes' : 'no';
        }

        foreach ( $values as $key => $value ) {
            if ( '' !== (string) $value ) {
                $wc_order->update_meta_data( $key, $value );
            }
        }

        if ( ! $is_new || ! isset( $order_data['shipping_cost'] ) || ! is_numeric( $order_data['shipping_cost'] ) || (float) $order_data['shipping_cost'] <= 0 ) {
            return;
        }

        $cost     = round( (float) $order_data['shipping_cost'], 2 );
        $existing = $wc_order->get_items( 'shipping' );
        if ( ! empty( $existing ) ) {
            $shipping_item = reset( $existing );
            $shipping_item->set_total( $cost );
            $shipping_item->update_meta_data( self::GROSS_META, 'yes' );
        } else {
            $shipping_item = new WC_Order_Item_Shipping();
            $shipping_item->set_method_id( 'skroutz_marketplace' );
            $shipping_item->set_method_title( __( 'Skroutz Marketplace shipping', 'codihi-smart-cart-order-sync-for-skroutz' ) );
            $shipping_item->set_total( $cost );
            $shipping_item->update_meta_data( self::GROSS_META, 'yes' );
            $wc_order->add_item( $shipping_item );
        }
        $wc_order->update_meta_data( '_skroutz_shipping_cost', $cost );
    }

    /**
     * The VAT rate (%) WooCommerce applied to a line: the sum of the rates of its taxes, 0 when unknown
     * (split_skroutz_gross_lines() then falls back to the VAT amount).
     *
     * @param WC_Order_Item $item Product or shipping line, after calculate_totals().
     * @return float
     */
    private static function line_tax_rate( $item ) {
        if ( ! is_callable( array( $item, 'get_taxes' ) ) || ! is_callable( array( 'WC_Tax', 'get_rate_percent_value' ) ) ) {
            return 0.0;
        }
        $taxes = $item->get_taxes();
        $rate  = 0.0;
        foreach ( (array) ( $taxes['total'] ?? array() ) as $rate_id => $amount ) {
            if ( is_numeric( $amount ) && (float) $amount > 0 ) {
                $rate += (float) WC_Tax::get_rate_percent_value( $rate_id );
            }
        }
        return $rate;
    }

    /**
     * Skroutz amounts are final prices with VAT included, but WooCommerce keeps an order line
     * without its VAT and always calculates the VAT ON TOP of it (whatever "Prices entered with tax"
     * says), so 88,90 € became 88,90 € + 24 %. Right after the first calculation, each line this plugin
     * added (GROSS_META = 'yes') becomes its net amount at the rate WooCommerce itself just applied
     * (24 %, 13 %, none for a product without tax …), and the totals are calculated again: net + VAT is
     * exactly the Skroutz amount, the VAT has its own line (myDATA, invoices), and "Recalculate" in
     * wp-admin gives the same total. GROSS_META then keeps the Skroutz amount, so a line is split once.
     * Orders imported before 1.1.17 have no marker and stay as they are.
     *
     * @param WC_Order $order Order whose totals (and taxes) were just calculated.
     */
    private static function split_skroutz_gross_lines( $order ) {
        $changed = false;
        foreach ( $order->get_items( array( 'line_item', 'shipping' ) ) as $item ) {
            if ( 'yes' !== $item->get_meta( self::GROSS_META ) ) {
                continue;
            }
            $gross = (float) $item->get_total();
            $tax   = (float) $item->get_total_tax();
            $item->update_meta_data( self::GROSS_META, wc_format_decimal( $gross ) );
            if ( $gross <= 0 || $tax <= 0 ) {
                continue; // No VAT on this line (taxes off, zero rate, not taxable): it stays as it is.
            }
            // From the VAT rate itself, not from the VAT amount WooCommerce rounded to the cent: 0,99 € × 3 at
            // 24 % gave a net a cent short, so 3 × 0,99 + 2,90 came to 5,88 €. Not rounded: net + VAT must add
            // up to the Skroutz amount to the cent.
            $rate   = self::line_tax_rate( $item );
            $factor = $rate > 0 ? 1 + $rate / 100 : 1 + $tax / $gross;
            $item->set_total( $gross / $factor );
            if ( is_callable( array( $item, 'set_subtotal' ) ) ) {
                $item->set_subtotal( (float) $item->get_subtotal() / $factor );
            }
            $changed = true;
        }
        if ( $changed ) {
            $order->calculate_totals();
        }
    }

    /**
     * Country of a Skroutz address: its ISO country_code when it is a country WooCommerce knows, otherwise Greece.
     *
     * @param mixed $addr Skroutz address array (customer.address or shipping_address).
     * @return string Two-letter country code.
     */
    public static function resolve_country( $addr ) {
        $code = ( is_array( $addr ) && isset( $addr['country_code'] ) && is_scalar( $addr['country_code'] ) ) ? strtoupper( sanitize_text_field( (string) $addr['country_code'] ) ) : '';

        if ( ! preg_match( '/^[A-Z]{2}$/', $code ) ) {
            return 'GR';
        }
        if ( function_exists( 'WC' ) && WC() && isset( WC()->countries ) && WC()->countries ) {
            $known = WC()->countries->get_countries();
            if ( is_array( $known ) && ! isset( $known[ $code ] ) ) {
                return 'GR';
            }
        }
        return $code;
    }

    /**
     * Translates the raw Skroutz order state into the internal state this plugin works with.
     *
     * Skroutz never sends a 'new' state: a freshly placed order arrives as 'open' (see
     * https://developer.skroutz.gr/smart_cart/orders_webhook/ — open, accepted, rejected,
     * cancelled, expired, dispatched, delivered, …). Status mapping and stock are keyed on 'new',
     * so without this an incoming order was silently ignored: it stayed "Pending payment" and its
     * stock was not reduced until it was later accepted.
     *
     * @param string $state      Raw state from the webhook payload.
     * @param array  $order_data Order data, used for the Last Mile "ready" flag.
     * @return string
     */
    public static function normalize_state( $state, $order_data = array() ) {
        $state = strtolower( sanitize_text_field( (string) $state ) );

        if ( $state === 'open' ) {
            $state = 'new';
        }

        // 1.1.20: Skroutz Last Mile keeps the state 'open' after the merchant accepts; the acceptance
        // shows only as the chosen pickup window, so such an order stayed "new" in WooCommerce.
        if ( $state === 'new' && ! empty( $order_data['accept_options'] ) && is_array( $order_data['accept_options'] ) && ! empty( $order_data['accept_options']['pickup_window'] ) ) {
            $state = 'accepted';
        }

        // For Skroutz Last Mile, the API state remains 'accepted' even when marked as ready
        if ( $state === 'accepted' && ! empty( $order_data['is_ready_for_dispatch'] ) ) {
            $state = 'ready';
        }

        return $state;
    }

    /**
     * Applies the merchant's status mapping AND then settles the stock.
     *
     * The stock is deliberately settled last and driven by the *Skroutz* state, not by whichever
     * WooCommerce status the merchant happened to map it to. Relying on WooCommerce's own status
     * hooks is not enough: core only restores stock on "cancelled" and "pending", so mapping a
     * rejected/canceled Skroutz order to e.g. "Refunded" or "Failed" — both offered in the
     * dropdown — used to leave the goods counted as sold forever. "No Change" fired nothing at all.
     */
    public static function apply_mapped_status( $wc_order, $state, $is_new = false ) {
        if ( $state === 'open' ) {
            $state = 'new';
        }

        if ( ! in_array( $state, array( 'new', 'accepted', 'ready', 'dispatched', 'delivered', 'rejected', 'canceled', 'cancelled', 'expired' ), true ) ) {
            return;
        }

        if ( $state === 'cancelled' ) {
            $state = 'canceled';
        }

        // Never undo a decision the merchant took by hand (see status_guard()).
        $guard = $is_new ? '' : self::status_guard( $wc_order, $state );
        if ( 'all' === $guard ) {
            Codihi_Skroutz_Free_Logger::log( "Skroutz state '{$state}' not applied to order {$wc_order->get_id()}: it is already '{$wc_order->get_status()}' in WooCommerce." );
            return;
        }
        if ( 'status' !== $guard ) {
            self::apply_mapped_status_internal( $wc_order, $state, $is_new );
        }

        // Persist the status first so any core hook it triggers runs before we settle the stock,
        // leaving the Skroutz state as the final authority. Harmless when the caller saves again.
        $wc_order->save();
        self::sync_stock_for_state( $wc_order, $state );
    }

    /**
     * Protects orders the merchant has already settled in WooCommerce from late or repeated Skroutz updates.
     *
     * - Refunded: never touched, except that a Skroutz cancel / reject / expiry still settles the stock.
     * - Cancelled: only a Skroutz cancel / reject / expiry is applied. Anything else (accepted, dispatched,
     *   delivered…) would otherwise take the stock again for an order the merchant has cancelled.
     * - Completed: not moved back by an earlier-stage state (new, accepted, ready).
     *
     * @return string 'all' = change nothing, 'status' = leave the status alone but still settle stock, '' = apply normally.
     */
    private static function status_guard( $wc_order, $state ) {
        $current  = $wc_order->get_status();
        $negative = in_array( $state, array( 'rejected', 'canceled', 'expired' ), true );

        if ( 'refunded' === $current ) {
            return $negative ? 'status' : 'all';
        }
        if ( 'cancelled' === $current && ! $negative ) {
            return 'all';
        }
        if ( 'completed' === $current && in_array( $state, array( 'new', 'accepted', 'ready' ), true ) ) {
            return 'status';
        }
        return '';
    }

    /**
     * Brings WooCommerce stock in line with the Skroutz state.
     *
     * Both helpers are idempotent: WooCommerce keeps a _order_stock_reduced flag per order and
     * each one no-ops when the stock is already in the requested state, so this is safe to run on
     * every webhook hit.
     *
     * 'expired' (the merchant never accepted the order in time) releases the stock too: it was
     * reserved when the order arrived as 'new', and an expired order will never ship.
     */
    private static function sync_stock_for_state( $wc_order, $state ) {
        if ( in_array( $state, array( 'rejected', 'canceled', 'expired' ), true ) ) {
            wc_maybe_increase_stock_levels( $wc_order->get_id() );
            return;
        }

        if ( in_array( $state, array( 'new', 'accepted', 'ready', 'dispatched', 'delivered' ), true ) ) {
            wc_maybe_reduce_stock_levels( $wc_order->get_id() );
        }
    }

    /**
     * Status applied when the merchant has not saved a mapping for a state ('none' = leave as is).
     * Shared with the Status Map settings so the dropdown shows what will actually happen.
     */
    public static function default_status_mappings() {
        return array(
            'new'        => 'wc-on-hold',
            'accepted'   => 'none',
            'ready'      => 'none',
            'dispatched' => 'wc-completed',
            'delivered'  => 'none',
            'rejected'   => 'wc-cancelled',
            'canceled'   => 'wc-cancelled',
            'expired'    => 'wc-cancelled'
        );
    }

    private static function apply_mapped_status_internal( $wc_order, $state, $is_new = false ) {
        // Auto Complete Override
        if ( $state === 'delivered' && get_option( 'codihi_skroutz_free_auto_complete' ) ) {
            $status_slug = 'completed';
            $note = __( 'Order delivered. Automatic completion based on settings.', 'codihi-smart-cart-order-sync-for-skroutz' );
            if ( ! $wc_order->has_status( $status_slug ) ) {
                if ( $is_new ) {
                    $wc_order->set_status( $status_slug, $note );
                } else {
                    $wc_order->update_status( $status_slug, $note );
                }
                Codihi_Skroutz_Free_Logger::log( "Auto Complete activated: Applied status 'completed' to order {$wc_order->get_id()} for state '{$state}'." );
            }
            return;
        }

        $map_val = get_option( 'codihi_skroutz_free_status_map_' . $state );

        if ( empty( $map_val ) ) {
            $default_mappings = self::default_status_mappings();
            $map_val = $default_mappings[$state] ?? 'none';
        }
        
        if ( $map_val === 'none' ) {
            if ( $is_new ) {
                if ( in_array( $state, array( 'rejected', 'canceled', 'expired' ), true ) ) {
                    $wc_order->set_status( 'cancelled', __( 'Imported from Skroutz API (Default fallback).', 'codihi-smart-cart-order-sync-for-skroutz' ) );
                } else {
                    $wc_order->set_status( 'on-hold', __( 'Imported from Skroutz API (Default fallback).', 'codihi-smart-cart-order-sync-for-skroutz' ) );
                }
            }
            return;
        }

        // Custom order statuses are a PRO feature. If a 'custom' mapping is somehow
        // still stored (e.g. leftover from a downgrade from PRO), fall back to no-op
        // instead of creating a custom status, since Free no longer offers this in the UI.
        if ( $map_val === 'custom' ) {
            return;
        }

        $status_to_apply = $map_val;

        $status_slug = str_replace( 'wc-', '', $status_to_apply );
        
        /* translators: %s: Skroutz order state */
        $note = sprintf( __( 'Automatic state change from Skroutz (State: %s).', 'codihi-smart-cart-order-sync-for-skroutz' ), strtoupper($state) );
        if ( $is_new ) {
            $note = __( 'Imported from Skroutz API.', 'codihi-smart-cart-order-sync-for-skroutz' );
        }
        
        if ( ! $wc_order->has_status( $status_slug ) ) {
            if ( $is_new ) {
                $wc_order->set_status( $status_slug, $note );
            } else {
                $wc_order->update_status( $status_slug, $note );
            }
            Codihi_Skroutz_Free_Logger::log( "Applied mapped status '{$status_to_apply}' to order {$wc_order->get_id()} for state '{$state}'." );
        }
    }
}
