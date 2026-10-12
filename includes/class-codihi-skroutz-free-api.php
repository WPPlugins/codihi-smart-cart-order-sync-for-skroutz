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

    public static function resolve_product( $item ) {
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
