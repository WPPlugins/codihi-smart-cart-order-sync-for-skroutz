<?php
/**
 * Webhook handler for Codihi Smart Cart Order Sync for Skroutz
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Codihi_Skroutz_Free_Webhook {

    public static function init() {
        add_action( 'rest_api_init', array( __CLASS__, 'register_webhook_route' ) );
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

    public static function handle_webhook( WP_REST_Request $request ) {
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

        // Fetch full order details from API since webhook payload might be stripped down
        $api_response = Codihi_Skroutz_Free_Api::get_order( $skroutz_code );
        if ( Codihi_Skroutz_Free_Api::ok( $api_response ) && ! empty( $api_response['data']['order'] ) ) {
            $order_data = $api_response['data']['order'];
            Codihi_Skroutz_Free_Logger::log( "Fetched full order data for {$skroutz_code} from API." );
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
        if ( ! empty( $order_data['express_delivery'] ) && $order_data['express_delivery'] === true ) {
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
                'country'    => 'GR',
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
                'country'    => 'GR',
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
                        $wc_item = $wc_order->get_item( $item_id );
                        $wc_item->set_subtotal( $price * $qty );
                        $wc_item->set_total( $price * $qty );
                        $wc_item->update_meta_data( '_skroutz_line_item_id', sanitize_text_field( $item['id'] ) );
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
                    $wc_order->add_item( $item_obj );
                }
            }
        }

        if ( $commission > 0 ) {
            $fee = new WC_Order_Item_Fee();
            $fee->set_name( __( 'Skroutz Commission', 'codihi-smart-cart-order-sync-for-skroutz' ) );
            $fee->set_amount( -$commission );
            $fee->set_total( -$commission );
            $wc_order->add_item( $fee );
        }

            if ( $fees_total > 0 ) {
                $fee = new WC_Order_Item_Fee();
                $fee->set_name( __( 'Other Skroutz Fees', 'codihi-smart-cart-order-sync-for-skroutz' ) );
                $fee->set_amount( -$fees_total );
                $fee->set_total( -$fees_total );
                $wc_order->add_item( $fee );
            }
        } // End of $is_new block

        $wc_order->calculate_totals();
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

        if ( ! in_array( $state, array( 'new', 'accepted', 'ready', 'dispatched', 'delivered', 'rejected', 'canceled', 'cancelled', 'expired' ) ) ) {
            return;
        }

        if ( $state === 'cancelled' ) {
            $state = 'canceled';
        }

        self::apply_mapped_status_internal( $wc_order, $state, $is_new );

        // Persist the status first so any core hook it triggers runs before we settle the stock,
        // leaving the Skroutz state as the final authority. Harmless when the caller saves again.
        $wc_order->save();
        self::sync_stock_for_state( $wc_order, $state );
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
                if ( in_array( $state, array( 'rejected', 'canceled', 'expired' ) ) ) {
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
