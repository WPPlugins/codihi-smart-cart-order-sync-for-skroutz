<?php
/**
 * API Client for Codihi Smart Cart Order Sync for Skroutz
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Codihi_Skroutz_Free_Api {
    private static $api_base = 'https://api.skroutz.gr';

    public static function request( $endpoint, $method = 'GET', $body = null ) {
        $token = get_option( 'codihi_skroutz_free_api_token' );
        if ( empty( $token ) ) {
            return new WP_Error( 'no_token', __( 'No API token configured.', 'codihi-smart-cart-order-sync-for-skroutz' ) );
        }

        $url = self::$api_base . $endpoint;
        $args = array(
            'method  ' => $method,
            'timeout' => 30,
            'user-agent' => 'Codihi-Skroutz-Plugin/1.0.0 (' . home_url() . ')',
            'headers' => array(
                'Accept'        => 'application/vnd.skroutz+json; version=3.0',
                'Authorization' => 'Bearer ' . $token,
                'Content-Type'  => 'application/json; charset=utf-8'
            ),
        );

        if ( $body !== null ) {
            $args['body'] = wp_json_encode( $body );
        }

        // We use wp_remote_request directly, but need to fix the 'method' key typo in args.
        $args['method'] = $method;
        unset($args['method  ']);

        $response = wp_remote_request( $url, $args );

        if ( is_wp_error( $response ) ) {
            Codihi_Skroutz_Free_Logger::log( 'API Error: ' . $response->get_error_message(), 'error' );
            return $response;
        }

        $response_code = wp_remote_retrieve_response_code( $response );
        $response_body = wp_remote_retrieve_body( $response );
        $data = json_decode( $response_body, true );

        Codihi_Skroutz_Free_Logger::log( "API Request {$method} to {$endpoint} returned {$response_code}. Response: " . wp_json_encode($data) );

        return array(
            'code' => $response_code,
            'data' => $data
        );
    }

    /**
     * Whether an API response can be used.
     *
     * request() returns either array( 'code', 'data' ) or a WP_Error (no token configured,
     * timeout, DNS/SSL failure). Reading ['code'] straight off a WP_Error is a PHP fatal
     * error, so every caller must go through here instead of touching ['code'] directly.
     *
     * @param mixed $response      Whatever request() (or a wrapper like get_order()) returned.
     * @param array $success_codes HTTP codes that count as success for this specific call.
     * @return bool
     */
    public static function ok( $response, $success_codes = array( 200 ) ) {
        if ( is_wp_error( $response ) || ! is_array( $response ) || ! isset( $response['code'] ) ) {
            return false;
        }
        return in_array( (int) $response['code'], array_map( 'intval', (array) $success_codes ), true );
    }

    /**
     * Readable reason a call failed, for admin messages and order notes.
     */
    public static function error_message( $response ) {
        if ( is_wp_error( $response ) ) {
            return $response->get_error_message();
        }
        if ( is_array( $response ) && ! empty( $response['data']['message'] ) ) {
            return sanitize_text_field( $response['data']['message'] );
        }
        if ( is_array( $response ) && isset( $response['code'] ) ) {
            /* translators: %s: HTTP status code returned by the Skroutz API */
            return sprintf( __( 'the Skroutz API responded with HTTP %s', 'codihi-smart-cart-order-sync-for-skroutz' ), (int) $response['code'] );
        }
        return __( 'unknown error while communicating with the Skroutz API', 'codihi-smart-cart-order-sync-for-skroutz' );
    }

    public static function get_order( $code ) {
        return self::request( '/merchants/ecommerce/orders/' . $code, 'GET' );
    }

    /**
     * Finds the WooCommerce product (or variation) for one Skroutz line item.
     *
     * Skroutz sends the shop's product id as shop_uid and, for items with a size, the shop's
     * variation id as shop_variation_uid. When the latter is present the exact variation is looked up
     * first (with the same identifier type chosen in Product Matching), so the stock of the right
     * size is reduced instead of the variable parent's. Anything that cannot be matched safely falls
     * back to the product found through shop_uid, exactly as before.
     *
     * @param array $item Skroutz line item.
     * @return int Product / variation ID, or 0.
     */
    public static function resolve_product( $item ) {
        $product_id    = (int) self::resolve_main_product( $item );
        $variation_uid = self::get_variation_uid( $item );

        if ( '' === $variation_uid ) {
            return $product_id;
        }

        $variation_id = self::resolve_variation( $variation_uid );

        if ( ! $variation_id ) {
            if ( $product_id ) {
                $found = wc_get_product( $product_id );
                if ( $found && $found->is_type( 'variable' ) ) {
                    Codihi_Skroutz_Free_Logger::log( "Variation not found for shop_variation_uid {$variation_uid}; matched the variable parent #{$product_id}, so stock is not taken from a specific variation.", 'warning' );
                }
            }
            return $product_id;
        }

        if ( ! $product_id || $product_id === $variation_id ) {
            return $variation_id;
        }

        $variation = wc_get_product( $variation_id );
        if ( $variation && (int) $variation->get_parent_id() === $product_id ) {
            return $variation_id;
        }

        Codihi_Skroutz_Free_Logger::log( "shop_variation_uid {$variation_uid} (variation #{$variation_id}) does not belong to the product matched by shop_uid (#{$product_id}); using the shop_uid match.", 'warning' );
        return $product_id;
    }

    private static function get_variation_uid( $item ) {
        $uid = $item['shop_variation_uid'] ?? ( ( isset( $item['size'] ) && is_array( $item['size'] ) ) ? ( $item['size']['shop_variation_uid'] ?? '' ) : '' );
        return is_scalar( $uid ) ? sanitize_text_field( (string) $uid ) : '';
    }

    /**
     * Looks a shop_variation_uid up among the variations only, using the configured identifier type.
     *
     * @return int Variation ID, or 0.
     */
    private static function resolve_variation( $uid ) {
        $mode       = get_option( 'codihi_skroutz_free_unique_id', 'sku' );
        $use_id     = in_array( $mode, array( 'id', 'smart' ), true );
        $use_meta   = in_array( $mode, array( 'custom_meta', 'smart' ), true );
        $use_sku    = ! in_array( $mode, array( 'id', 'custom_meta' ), true );
        $candidates = array();

        if ( $use_sku ) {
            $candidates[] = (int) wc_get_product_id_by_sku( $uid );
        }

        if ( $use_meta ) {
            $meta_key = get_option( 'codihi_skroutz_free_custom_meta_key', '' );
            if ( $meta_key ) {
                global $wpdb;
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $found = $wpdb->get_var( $wpdb->prepare(
                    "SELECT pm.post_id FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND pm.meta_value = %s AND p.post_type = 'product_variation' LIMIT 1",
                    $meta_key,
                    $uid
                ) );
                $candidates[] = (int) $found;
            }
        }

        if ( $use_id && ctype_digit( $uid ) ) {
            $candidates[] = (int) $uid;
        }

        foreach ( $candidates as $candidate_id ) {
            if ( $candidate_id > 0 ) {
                $candidate = wc_get_product( $candidate_id );
                if ( $candidate && $candidate->is_type( 'variation' ) ) {
                    return $candidate->get_id();
                }
            }
        }

        return 0;
    }

    private static function resolve_main_product( $item ) {
        $sku_or_id = sanitize_text_field( $item['shop_uid'] ?? '' );
        if ( ! $sku_or_id ) return 0;

        $unique_id_type = get_option('codihi_skroutz_free_unique_id', 'sku');

        if ( $unique_id_type === 'id' ) {
            $product = wc_get_product( $sku_or_id );
            if ( $product ) return $product->get_id();
        } elseif ( $unique_id_type === 'custom_meta' ) {
            $meta_key = get_option('codihi_skroutz_free_custom_meta_key', '');
            if ( $meta_key ) {
                global $wpdb;
                Codihi_Skroutz_Free_Logger::log( "Custom Meta Search - Key: {$meta_key}, Value: {$sku_or_id}" );
                
                $found = $wpdb->get_var( $wpdb->prepare(
                    "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s LIMIT 1",
                    $meta_key, $sku_or_id
                ) );
                Codihi_Skroutz_Free_Logger::log( "Custom Meta Search - Result (post_id): " . ( $found ? $found : 'Not Found' ) );
                
                if ( $found ) {
                    $product = wc_get_product( $found );
                    if ( $product ) {
                        Codihi_Skroutz_Free_Logger::log( "Custom Meta Search - Product Object Found: " . $product->get_id() );
                        return $product->get_id();
                    } else {
                        Codihi_Skroutz_Free_Logger::log( "Custom Meta Search - wc_get_product({$found}) returned false!" );
                    }
                }
            } else {
                Codihi_Skroutz_Free_Logger::log( "Custom Meta Search - meta_key is empty in settings!" );
            }
        } elseif ( $unique_id_type === 'smart' ) {
            return self::find_product_by_skroutz_item( $item );
        } else {
            return wc_get_product_id_by_sku( $sku_or_id );
        }

        return 0;
    }

    public static function find_product_by_skroutz_item( $item ) {
        $sku_or_id = sanitize_text_field( $item['shop_uid'] ?? '' );
        if ( ! $sku_or_id ) return 0;

        // 1. Try by Custom Meta Field (Prioritized)
        $meta_key = get_option('codihi_skroutz_free_custom_meta_key', '');
        if ( $meta_key ) {
            global $wpdb;
            $found_by_custom = $wpdb->get_var( $wpdb->prepare(
                "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s LIMIT 1",
                $meta_key, $sku_or_id
            ) );
            if ( $found_by_custom ) {
                $product = wc_get_product( $found_by_custom );
                if ( $product ) return $product->get_id();
            }
        }

        // 2. Try by SKU
        $product_id = wc_get_product_id_by_sku( $sku_or_id );
        if ( $product_id ) return $product_id;

        // 3. Try by Post ID
        if ( is_numeric( $sku_or_id ) ) {
            $product = wc_get_product( $sku_or_id );
            if ( $product ) return $product->get_id();
        }

        // 4. Try by EAN / Barcode
        $ean = sanitize_text_field( $item['ean'] ?? '' );
        if ( $ean ) {
            $product_id = wc_get_product_id_by_sku( $ean );
            if ( $product_id ) return $product_id;

            global $wpdb;
            $found_by_ean = $wpdb->get_var( $wpdb->prepare(
                "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key IN ('_ean', 'ean', '_barcode', 'barcode') AND meta_value = %s LIMIT 1",
                $ean
            ) );
            if ( $found_by_ean ) {
                $product = wc_get_product( $found_by_ean );
                if ( $product ) return $product->get_id();
            }
        }

        // 5. Try by MPN
        $mpn = sanitize_text_field( $item['mpn'] ?? '' );
        if ( $mpn ) {
            $product_id = wc_get_product_id_by_sku( $mpn );
            if ( $product_id ) return $product_id;

            global $wpdb;
            $found_by_mpn = $wpdb->get_var( $wpdb->prepare(
                "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key IN ('_mpn', 'mpn') AND meta_value = %s LIMIT 1",
                $mpn
            ) );
            if ( $found_by_mpn ) {
                $product = wc_get_product( $found_by_mpn );
                if ( $product ) return $product->get_id();
            }
        }

        return 0;
    }
}
