<?php
/**
 * Local regression test: WCFM orders must sync, and Shipday errors must never break checkout.
 * Requires active WooCommerce and Shipday, and WCFM Marketplace files on disk (it may be inactive).
 * Run: wp eval-file tests/wcfm-order-sync.php
 * All HTTP is intercepted; database fixtures are rolled back.
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! class_exists( 'WooCommerce' ) || ! class_exists( 'Shipday_Order_Management' ) ) {
    throw new RuntimeException( 'Run with WP-CLI against a local WooCommerce installation with Shipday active.' );
}

global $wpdb;
$GLOBALS['multi_vendor_webhook_url'] = 'https://integration.shipday.com/woocommerce/plugin/multi-vendor/order';
$GLOBALS['shipday_wcfm_vendors'] = array();
$mode = 'vendor_manage';
$throw = '';
$requests = array();
$failures = 0;

// Minimal WCFM environment around its real store class.
if ( ! class_exists( 'WCFMmp_Store' ) ) {
    require_once WP_PLUGIN_DIR . '/wc-multivendor-marketplace/core/class-wcfmmp-store.php';
}
if ( ! class_exists( 'WCFMmp_Shipping' ) ) {
    class WCFMmp_Shipping { public function get_order_vendor_shipping( $order ) { return array(); } }
}
foreach ( array( 'WCFM_VERSION', 'WCFMmp_VERSION' ) as $constant ) {
    defined( $constant ) || define( $constant, 'test' );
}
if ( ! function_exists( 'wcfm_get_user_meta' ) ) {
    function wcfm_get_user_meta( $id, $key, $single = false ) { return get_user_meta( $id, $key, $single ); }
}
if ( ! function_exists( 'wcfmmp_get_store' ) ) {
    // As in WCFM: an empty ID means the logged-in user.
    function wcfmmp_get_store( $id = null ) { return new WCFMmp_Store( $id ? $id : get_current_user_id() ); }
}
if ( ! function_exists( 'wcfm_get_vendor_id_by_post' ) ) {
    // As in WCFM: a string post_author for vendors, integer 0 for everything else.
    function wcfm_get_vendor_id_by_post( $product_id ) {
        $author = get_post( $product_id )->post_author;
        return in_array( (int) $author, $GLOBALS['shipday_wcfm_vendors'], true ) ? $author : 0;
    }
}

add_filter( 'pre_http_request', function ( $response, $args, $url ) use ( &$requests, &$throw ) {
    if ( 'all' === $throw || ( 'webhook' === $throw && false !== strpos( $url, 'integration.shipday.com' ) ) ) {
        throw new TypeError( 'Simulated PHP error.' );
    }
    $requests[] = array( 'url' => $url, 'auth' => $args['headers']['Authorization'] ?? '', 'payload' => json_decode( $args['body'], true ) );
    return array( 'headers' => array(), 'body' => '{}', 'response' => array( 'code' => 200, 'message' => 'OK' ) );
}, PHP_INT_MAX, 3 );
add_filter( 'pre_wp_mail', '__return_true' );
add_filter( 'option_active_plugins', function () { return array( 'woocommerce/woocommerce.php', 'wc-multivendor-marketplace/wc-multivendor-marketplace.php' ); } );
add_filter( 'pre_option_wc_settings_tab_shipday_order_manage', function () use ( &$mode ) { return $mode; } );
add_filter( 'pre_option_wc_settings_tab_shipday_api_key', function () { return 'admin-key'; } );
add_filter( 'pre_option_woocommerce_store_address', function () { return '100 Main Store'; } );

$check = function ( $condition, $description ) use ( &$failures ) {
    $failures += $condition ? 0 : 1;
    echo ( $condition ? 'PASS: ' : 'FAIL: ' ) . $description . PHP_EOL;
};

$wpdb->query( 'START TRANSACTION' );
try {
    $make_user = function ( $settings ) {
        $id = wp_insert_user( array( 'user_login' => 'wcfm-' . wp_generate_password( 10, false ), 'user_pass' => wp_generate_password( 30 ), 'role' => 'customer' ) );
        if ( null !== $settings ) { update_user_meta( $id, 'wcfmmp_profile_settings', $settings ); }
        return $id;
    };
    $configured = $make_user( array(
        'store_name' => 'Vendor Shop', 'phone' => '+15555550101', 'shipday' => array( 'api_key' => 'vendor-key' ),
        'address'    => array( 'street_1' => 'Vendor Street', 'street_2' => '', 'city' => 'Test City', 'zip' => '90001', 'state' => 'CA', 'country' => 'US' ),
    ) );
    $unconfigured = $make_user( null );
    $buyer = $make_user( array( 'store_name' => 'Buyer Shop', 'address' => array( 'street_1' => 'Buyer Street' ) ) );
    $GLOBALS['shipday_wcfm_vendors'] = array( $configured, $unconfigured );
    wp_set_current_user( $buyer );

    $make_order = function ( $authors ) {
        $order = new WC_Order();
        $order->set_billing_first_name( 'Shipday' );
        $order->set_billing_country( 'US' );
        $order->set_billing_state( 'CA' );
        foreach ( $authors as $author ) {
            $product = new WC_Product_Simple();
            $product->set_name( 'WCFM test' );
            $product->set_regular_price( 10 );
            $product->save();
            wp_update_post( array( 'ID' => $product->get_id(), 'post_author' => $author ) );
            $order->add_product( $product );
        }
        $order->calculate_totals();
        $order->save();
        return $order;
    };
    $send = function ( $order ) use ( &$requests ) {
        $requests = array();
        delete_transient( Shipday_Order_Management::map_to_transient( $order->get_id() ) );
        try {
            Shipday_Order_Management::process_and_send( $order->get_id() );
            return 'ok';
        } catch ( Throwable $error ) {
            return get_class( $error ) . ': ' . $error->getMessage();
        }
    };

    $cases = array(
        'vendor product'             => array( $configured, 'vendor-key', 'Vendor Street' ),
        'admin product'              => array( 0, 'admin-key', '100 Main Store' ),
        'vendor without WCFM settings' => array( $unconfigured, '', '' ),
    );
    foreach ( $cases as $name => list( $author, $key, $street ) ) {
        $result = $send( $make_order( array( $author ) ) );
        $vendor = $requests[0]['payload']['vendors'][0] ?? array();
        $check( 'ok' === $result, $name . ': checkout completes (' . $result . ')' );
        $check( $key === ( $vendor['api_key'] ?? null ), $name . ': api key "' . $key . '"' );
        $check( $street === ( $vendor['address']['street_1'] ?? null ), $name . ': pickup address "' . $street . '"' );
    }

    $mixed = $make_order( array( $configured, 0, $unconfigured ) );
    $send( $mixed );
    $keys = array_column( $requests[0]['payload']['vendors'] ?? array(), 'api_key' );
    $check( array( 'vendor-key', 'admin-key', '' ) === $keys, 'mixed order keeps one entry per store' );

    $mode = 'admin_manage';
    $send( $mixed );
    $keys = array_column( $requests[0]['payload']['vendors'] ?? array(), 'api_key' );
    $check( array( 'admin-key', 'admin-key', 'admin-key' ) === $keys, 'admin manage uses the admin key for every store' );

    $mode = 'vendor_manage';
    $throw = 'webhook';
    $result = $send( $mixed );
    $auth = array_column( $requests, 'auth' );
    $check( 'ok' === $result && array( 'Basic vendor-key', 'Basic admin-key' ) === $auth, 'webhook PHP error falls back to the direct API (' . $result . '; ' . implode( ',', $auth ) . ')' );

    $throw = 'all';
    $check( 'ok' === $send( $mixed ), 'a PHP error on both paths does not break checkout' );
    $check( ! Shipday_Order_Management::is_duplicate( $mixed->get_id() ), 'a failed order can be sent again' );
} finally {
    $throw = '';
    $wpdb->query( 'ROLLBACK' );
    wp_cache_flush();
}
if ( $failures ) {
    WP_CLI::error( $failures . ' checks failed.' );
}
echo 'SUCCESS' . PHP_EOL;
