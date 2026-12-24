<?php
/**
 * Local regression test: the delivery fee must not apply to pickup orders. Requires active WooCommerce.
 * Run: wp eval-file tests/delivery-fee-pickup.php
 * Shipday HTTP is intercepted; database changes are rolled back.
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! class_exists( 'WooCommerce' ) || ! class_exists( 'Shipday_Delivery_Fee' ) ) {
    throw new RuntimeException( 'Run with WP-CLI against a local WooCommerce installation with Shipday active.' );
}

global $wpdb;
$calls = 0;
add_filter( 'pre_http_request', function () use ( &$calls ) {
    ++$calls;
    return array(
        'headers'  => array(),
        'body'     => '[{"error":true},{"error":false,"fee":6.49}]',
        'response' => array( 'code' => 200, 'message' => 'OK' ),
    );
}, PHP_INT_MAX );
add_filter( 'pre_option_shipday_enable_delivery_fee', function () { return 'yes'; } );
add_filter( 'pre_option_shipday_pickup_address', function () { return '100 Test Warehouse Street'; } );
add_filter( 'pre_option_wc_settings_tab_shipday_api_key', function () { return 'test-key'; } );
add_filter( 'woocommerce_is_checkout', '__return_true' );

$check = function ( $condition, $description ) {
    if ( ! $condition ) {
        throw new RuntimeException( 'FAIL: ' . $description );
    }
    echo 'PASS: ' . $description . PHP_EOL;
};

$wpdb->query( 'START TRANSACTION' );
try {
    wc_load_cart();
    WC()->customer->set_shipping_address_1( uniqid( 'Test Street ' ) );
    WC()->customer->set_shipping_city( 'Los Angeles' );

    $fee = function ( $order_type, $methods, $post = array() ) {
        $_POST = wp_slash( $post );
        WC()->session->set( 'shipday_order_type', $order_type );
        WC()->session->set( 'chosen_shipping_methods', $methods );
        $cart = new WC_Cart();
        Shipday_Delivery_Fee::add_checkout_fee( $cart );
        return array_sum( wp_list_pluck( $cart->fees_api()->get_fees(), 'amount' ) );
    };

    $quote_key = 'shipday_fee_quote_' . md5( (string) WC()->session->get_customer_id() );
    set_transient( $quote_key, 9.99, 60 );
    $check( 0 == $fee( 'Pickup', array( 'flat_rate:1' ) ), 'block: Pickup removes an already quoted fee' );
    $check( false === get_transient( $quote_key ), 'block: Pickup drops the stored quote' );
    $check( 0 === $calls, 'Pickup does not call the API' );
    $check( 6.49 === $fee( 'Delivery', array( 'flat_rate:1' ) ), 'block: switching back to Delivery restores the fee' );
    $check( 1 === $calls, 'Delivery calls the API' );
    set_transient( $quote_key, 9.99, 60 );
    $check( 9.99 === $fee( 'Delivery', array( 'flat_rate:1' ) ), 'Delivery uses the stored quote' );
    delete_transient( $quote_key );

    $check( 0 == $fee( null, array( 'pickup_location:0' ) ), 'block: WooCommerce pickup location has no fee' );
    $check( 0 == $fee( 'Delivery', array( 'pickup_location:0' ) ), 'block: WooCommerce Pickup toggle wins over Delivery' );
    $check( 0 == $fee( null, array( 'local_pickup:3' ) ), 'local_pickup has no fee' );
    $check( 6.49 === $fee( null, array( 'flat_rate:1', 'local_pickup:3' ) ), 'mixed packages keep the fee' );
    $check( 6.49 === $fee( null, array() ), 'no order type and no method keeps the fee' );

    $review = function ( $type ) { return array( 'post_data' => 'billing_first_name=A&shipday_order_type_field=' . $type ); };
    $check( 0 == $fee( null, array( 'flat_rate:1' ), $review( 'Pickup' ) ), 'classic: Pickup in order review has no fee' );
    $check( 6.49 === $fee( null, array( 'flat_rate:1' ), $review( 'Delivery' ) ), 'classic: Delivery in order review has the fee' );
    $check( 6.49 === $fee( 'Pickup', array( 'local_pickup:3' ), $review( 'Delivery' ) ), 'classic: explicit Delivery wins over hidden method' );
    $check( 0 == $fee( null, array( 'flat_rate:1' ), array( 'shipday_order_type_field' => 'Pickup' ) ), 'classic: Pickup on place order has no fee' );
} finally {
    $_POST = array();
    $wpdb->query( 'ROLLBACK' );
    wp_cache_flush();
}
