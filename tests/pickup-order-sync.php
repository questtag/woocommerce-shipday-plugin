<?php
/**
 * Local regression test: choosing Pickup in the Shipday order type field must sync as a pickup order.
 * Requires active WooCommerce and Dokan.
 * Run: wp eval-file tests/pickup-order-sync.php
 * All HTTP and email are intercepted; database fixtures are rolled back.
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! class_exists( 'WooCommerce' ) || ! function_exists( 'dokan' ) ) {
    throw new RuntimeException( 'Run with WP-CLI against a local WooCommerce + Dokan installation.' );
}

global $wpdb;
// WP-CLI loads plugins outside the global scope, so the webhook URL globals are not set.
$GLOBALS['single_vendor_webhook_url'] = 'https://integration.shipday.com/woocommerce/plugin/single-vendor/order';
$mode = 'admin_manage';
$force_fallback = false;
$requests = array();
$failures = 0;
$ids = array();

add_filter( 'pre_http_request', function ( $response, $args, $url ) use ( &$requests, &$force_fallback ) {
    if ( false !== strpos( $url, 'shipday.com' ) ) {
        if ( $force_fallback && false !== strpos( $url, 'integration.shipday.com' ) ) {
            throw new RuntimeException( 'Simulated webhook exception to exercise the direct API fallback.' );
        }
        $requests[] = array( 'url' => $url, 'payload' => json_decode( $args['body'], true ) );
    }
    return array( 'headers' => array(), 'body' => '{}', 'response' => array( 'code' => 200, 'message' => 'OK' ) );
}, PHP_INT_MAX, 3 );
add_filter( 'pre_wp_mail', '__return_true' );
add_filter( 'pre_option_wc_settings_tab_shipday_order_manage', function () use ( &$mode ) { return $mode; } );
add_filter( 'pre_option_wc_settings_tab_shipday_api_key', function () { return 'test-admin-key'; } );
foreach ( array( 'wc_settings_tab_shipday_enable_pickup', 'shipday_enable_datetime_plugin', 'shipday_enable_delivery_option' ) as $option ) {
    add_filter( 'pre_option_' . $option, function () { return 'yes'; } );
}
foreach ( array( 'shipday_enable_delivery_date', 'shipday_enable_delivery_time', 'shipday_enable_pickup_date', 'shipday_enable_pickup_time' ) as $option ) {
    add_filter( 'pre_option_' . $option, function () { return 'no'; } );
}
add_filter( 'woocommerce_is_checkout', '__return_true' );

$check = function ( $condition, $description ) use ( &$failures ) {
    $failures += $condition ? 0 : 1;
    echo ( $condition ? 'PASS: ' : 'FAIL: ' ) . $description . PHP_EOL;
};

// Mirrors WooPluginOrderService.getOrderType() in shipday-integration.
$service_type = function ( $order ) {
    foreach ( $order['meta_data'] as $meta ) {
        if ( in_array( $meta['key'], array( 'delivery_type', '_shipday_order_type', 'order_type' ), true ) ) {
            $value = strtolower( $meta['value'] );
            if ( false !== strpos( $value, 'pickup' ) ) { return 'pickup'; }
            if ( false !== strpos( $value, 'delivery' ) ) { return 'delivery'; }
            break;
        }
    }
    return in_array( 'local_pickup', array_column( $order['shipping_methods'], 'method_id' ), true ) ? 'pickup' : 'delivery';
};

foreach ( $wpdb->get_results( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ) ) as $table ) {
    if ( null !== $table->Engine && 'InnoDB' !== $table->Engine ) {
        throw new RuntimeException( 'Rollback tests require InnoDB: ' . $table->Name );
    }
}

echo 'HPOS: ' . ( \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ? 'on' : 'off' ) . PHP_EOL;
$wpdb->query( 'START TRANSACTION' );
try {
    wc_load_cart();
    $products = array();
    foreach ( array( 'a', 'b' ) as $label ) {
        $vendor = wp_insert_user( array(
            'user_login' => 'shipday-sync-' . $label . wp_generate_password( 8, false ),
            'user_pass'  => wp_generate_password( 30 ),
            'user_email' => 'shipday-sync-' . $label . '@example.invalid',
            'role'       => 'seller',
        ) );
        update_user_meta( $vendor, 'shipday_api_key', 'test-vendor-' . $label );
        update_user_meta( $vendor, 'dokan_profile_settings', array(
            'store_name' => 'Vendor ' . $label, 'phone' => '+15555550101',
            'address'    => array( 'street_1' => 'Street', 'street_2' => '', 'city' => 'Test City', 'zip' => '90001', 'state' => 'CA', 'country' => 'US' ),
        ) );
        $product = new WC_Product_Simple();
        $product->set_name( 'Sync ' . $label );
        $product->set_regular_price( 10 );
        $ids[] = $product->save();
        wp_update_post( array( 'ID' => $product->get_id(), 'post_author' => $vendor ) );
        $products[ $vendor ] = $product;
    }

    $make_order = function ( $checkout, $type, $method ) use ( $products, &$ids ) {
        $order = new WC_Order();
        $order->set_billing_first_name( 'Shipday' );
        $order->set_billing_country( 'US' );
        $order->set_billing_state( 'CA' );
        $order->set_billing_address_1( '200 Test Street' );
        $order->set_payment_method( 'cod' );
        foreach ( $products as $vendor => $product ) {
            $order->add_product( $product );
            $shipping = new WC_Order_Item_Shipping();
            $shipping->set_method_id( $method );
            $shipping->add_meta_data( 'seller_id', $vendor );
            $order->add_item( $shipping );
        }
        $order->calculate_totals();
        $ids[] = $order->save();

        if ( 'block' === $checkout ) {
            WC()->session->set( 'shipday_order_type', $type );
            Shipday_Woo_Delivery_Block_Storage::get_instance()->update_block_order_meta( $order, new WP_REST_Request() );
        } elseif ( 'classic' === $checkout ) {
            $_POST = array(
                'shipday_order_type_field'           => $type,
                'woocommerce-process-checkout-nonce' => wp_create_nonce( 'woocommerce-process_checkout' ),
            );
            Classic_Datetime::classic_save( $order->get_id() );
            $_POST = array();
        }
        dokan()->order->maybe_split_orders( $order->get_id() );
        $children = wc_get_orders( array( 'parent' => $order->get_id(), 'limit' => -1 ) );
        foreach ( $children as $child ) { $ids[] = $child->get_id(); }
        return array( $order, $children );
    };

    $cases = array(
        array( 'block', 'Pickup', 'flat_rate', 'pickup' ),
        array( 'block', 'Pickup', 'pickup_location', 'pickup' ),
        array( 'block', 'Delivery', 'flat_rate', 'delivery' ),
        array( 'block', 'Delivery', 'pickup_location', 'delivery' ),
        array( 'classic', 'Pickup', 'flat_rate', 'pickup' ),
        array( 'classic', 'Delivery', 'local_pickup', 'delivery' ),
        array( 'none', '', 'local_pickup', 'pickup' ),
        array( 'none', '', 'pickup_location', 'pickup' ),
        array( 'none', '', 'flat_rate', 'delivery' ),
    );
    foreach ( $cases as list( $checkout, $type, $method, $expected ) ) {
        list( $parent, $children ) = $make_order( $checkout, $type, $method );
        foreach ( array( 'admin_manage' => array( $parent ), 'vendor_manage' => $children ) as $setting => $orders ) {
            foreach ( array( 'webhook', 'fallback' ) as $path ) {
                $mode = $setting;
                $force_fallback = 'fallback' === $path;
                $requests = array();
                foreach ( $orders as $order ) {
                    delete_transient( Shipday_Order_Management::map_to_transient( $order->get_id() ) );
                    Shipday_Order_Management::process_and_send( $order->get_id() );
                }
                $sent = array_map( function ( $request ) use ( $path, $service_type ) {
                    return 'webhook' === $path
                        ? $service_type( $request['payload']['order'] )
                        : ( get_shipday_pickup_api_url() === $request['url'] ? 'pickup' : 'delivery' );
                }, $requests );
                $check(
                    array_fill( 0, count( $orders ), $expected ) === $sent && $sent,
                    sprintf( '%s %s/%s, %s %s => %s (sent: %s)', $checkout, $type ?: '-', $method, $setting, $path, $expected, implode( ',', $sent ) ?: 'nothing' )
                );
            }
        }
    }
} finally {
    $_POST = array();
    $wpdb->query( 'ROLLBACK' );
    wp_cache_flush();
}
if ( $failures ) {
    WP_CLI::error( $failures . ' checks failed.' );
}
echo 'SUCCESS' . PHP_EOL;
